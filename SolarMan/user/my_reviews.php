<?php
declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function reviewText(string $english, string $bangla): string
{
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Validate logged-in customer
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT
);

if ($userId === false || $userId === null || $userId < 1) {
    http_response_code(403);
    exit(reviewText("Unauthorized access.", "অননুমোদিত প্রবেশ।"));
}

// ---------------------------------------------------------
// Secure output
// ---------------------------------------------------------

if (!function_exists("e")) {
    function e($value): string
    {
        return htmlspecialchars(
            (string)($value ?? ""),
            ENT_QUOTES,
            "UTF-8"
        );
    }
}

// ---------------------------------------------------------
// Product image path helper
// ---------------------------------------------------------

function reviewProductImageUrl($image): string
{
    $image = trim((string)($image ?? ""));

    if ($image === "") {
        return "";
    }

    if (preg_match('~^https?://~i', $image)) {
        return filter_var($image, FILTER_VALIDATE_URL)
            ? $image
            : "";
    }

    $image = str_replace("\\", "/", $image);

    if (
        preg_match('/^[a-z][a-z0-9+.-]*:/i', $image) ||
        preg_match('~(^|/)\.\.(/|$)~', $image) ||
        strpos($image, "//") === 0
    ) {
        return "";
    }

    if (strpos($image, "/") === 0) {
        if (
            strpos($image, "/SolarMan/uploads/") === 0 ||
            strpos($image, "/SolarMan/assets/") === 0
        ) {
            return $image;
        }

        return "";
    }

    if (strpos($image, "/") === false) {
        return "/SolarMan/uploads/products/" . rawurlencode($image);
    }

    if (
        strpos($image, "uploads/") === 0 ||
        strpos($image, "assets/") === 0
    ) {
        return "/SolarMan/" . $image;
    }

    return "";
}

// ---------------------------------------------------------
// Review status styling
// ---------------------------------------------------------

function reviewStatusClass($status): string
{
    $status = strtolower(trim((string)($status ?? "pending")));

    if ($status === "approved") {
        return "approved";
    }

    if ($status === "rejected") {
        return "rejected";
    }

    return "pending";
}

// ---------------------------------------------------------
// Translate review status for display
// ---------------------------------------------------------

function reviewStatusLabel($status): string
{
    $status = strtolower(trim((string)($status ?? "pending")));

    if ($status === "approved") {
        return reviewText("Approved", "অনুমোদিত");
    }

    if ($status === "rejected") {
        return reviewText("Rejected", "বাতিল");
    }

    return reviewText("Pending", "অপেক্ষমাণ");
}

// ---------------------------------------------------------
// Format date safely
// ---------------------------------------------------------

function formatReviewDate($date): string
{
    if (!is_string($date) || trim($date) === "") {
        return reviewText("N/A", "পাওয়া যায়নি");
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return reviewText("N/A", "পাওয়া যায়নি");
    }

    global $lang;

    if ($lang === "en") {
        return date("d M Y, h:i A", $timestamp);
    }

    $months = [
        1 => "জানুয়ারি",
        2 => "ফেব্রুয়ারি",
        3 => "মার্চ",
        4 => "এপ্রিল",
        5 => "মে",
        6 => "জুন",
        7 => "জুলাই",
        8 => "আগস্ট",
        9 => "সেপ্টেম্বর",
        10 => "অক্টোবর",
        11 => "নভেম্বর",
        12 => "ডিসেম্বর"
    ];

    $day = date("d", $timestamp);
    $month = $months[(int)date("n", $timestamp)];
    $year = date("Y", $timestamp);
    $hour = date("h", $timestamp);
    $minute = date("i", $timestamp);

    $period = date("A", $timestamp) === "AM"
        ? "পূর্বাহ্ণ"
        : "অপরাহ্ণ";

    $formatted = $day . " " .
        $month . " " .
        $year . ", " .
        $hour . ":" .
        $minute . " " .
        $period;

    return strtr($formatted, [
        "0" => "০",
        "1" => "১",
        "2" => "২",
        "3" => "৩",
        "4" => "৪",
        "5" => "৫",
        "6" => "৬",
        "7" => "৭",
        "8" => "৮",
        "9" => "৯"
    ]);
}

// ---------------------------------------------------------
// Generate rating stars
// ---------------------------------------------------------

function displayStars($rating): string
{
    $rating = max(0, min(5, (int)$rating));

    $html = "";

    for ($i = 1; $i <= 5; $i++) {
        if ($i <= $rating) {
            $html .= '<span class="star filled" aria-hidden="true">★</span>';
        } else {
            $html .= '<span class="star" aria-hidden="true">★</span>';
        }
    }

    return $html;
}

// ---------------------------------------------------------
// Initialize review statistics
// ---------------------------------------------------------

$totalReviews = 0;
$approvedReviews = 0;
$pendingReviews = 0;
$rejectedReviews = 0;

$reviews = [];
$errorMessage = "";

// ---------------------------------------------------------
// Fetch customer's reviews
// ---------------------------------------------------------

try {
    $stmt = $pdo->prepare("
        SELECT
            pr.id,
            pr.product_id,
            pr.order_id,
            pr.rating,
            pr.review,
            pr.status,
            pr.created_at,
            p.name AS product_name,
            p.image AS product_image
        FROM product_reviews pr
        LEFT JOIN products p
            ON p.id = pr.product_id
        WHERE pr.user_id = ?
        ORDER BY
            pr.created_at DESC,
            pr.id DESC
    ");

    $stmt->execute([$userId]);

    $reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($reviews as $review) {
        $totalReviews++;

        $status = strtolower(
            trim((string)($review["status"] ?? "pending"))
        );

        if ($status === "approved") {
            $approvedReviews++;
        } elseif ($status === "rejected") {
            $rejectedReviews++;
        } else {
            $pendingReviews++;
        }
    }
} catch (Throwable $exception) {
    error_log(
        "SolarMan My Reviews Error: " .
        $exception->getMessage()
    );

    $errorMessage = reviewText(
        "Unable to load your reviews right now. Please try again later.",
        "এই মুহূর্তে আপনার রিভিউগুলো লোড করা যাচ্ছে না। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
    );
}

// ---------------------------------------------------------
// Customer navigation
// ---------------------------------------------------------

$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$dashboardUrl = "/SolarMan/user/user.php?lang=" . rawurlencode($lang);
$cartUrl = "/SolarMan/user/cart.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/user/profile.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);
$productsUrl = "/SolarMan/view_products.php?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// Dynamic cart count
// ---------------------------------------------------------

$cartCount = 0;
$cart = $_SESSION["cart"] ?? [];

if (is_array($cart)) {
    foreach ($cart as $item) {
        if (is_array($item)) {
            $quantity = filter_var(
                $item["quantity"] ?? 1,
                FILTER_VALIDATE_INT
            );

            $cartCount += ($quantity !== false && $quantity > 0)
                ? $quantity
                : 0;
        } else {
            $quantity = filter_var($item, FILTER_VALIDATE_INT);

            $cartCount += ($quantity !== false && $quantity > 0)
                ? $quantity
                : 0;
        }
    }
}

?>

<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e(reviewText("My Reviews", "আমার রিভিউ")) ?> | SolarMan</title>

    <link
        rel="icon"
        href="/SolarMan/assets/images/solarman-logo.png"
    >

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 25px;
            font-family: Arial, sans-serif;
            background: #f3f6f4;
            color: #24352c;
        }

        .container {
            max-width: 1150px;
            margin: auto;
            min-height: 70vh;
        }

        /* -------------------------------------------------
           Standard customer header
        ------------------------------------------------- */

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 15px;
            padding-bottom: 15px;
            border-bottom: 1px solid #dce6df;
        }

        .logo {
            display: inline-flex;
            align-items: center;
            flex-shrink: 0;
        }

        .logo img {
            width: 230px;
            height: 65px;
            object-fit: contain;
            display: block;
        }

        .header-right {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 18px;
        }

        .header-right a {
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
            font-size: 14px;
            white-space: nowrap;
        }

        .header-right a:hover {
            color: #267447;
            text-decoration: underline;
        }

        .header-right .logout {
            color: #b42318;
        }

        .cart-count {
            display: inline-block;
            min-width: 19px;
            padding: 2px 5px;
            margin-left: 3px;
            background: #176b43;
            color: white;
            font-size: 11px;
            border-radius: 20px;
            text-align: center;
        }

        /* -------------------------------------------------
           Standard sliding language switcher
        ------------------------------------------------- */

        .language-switcher {
            position: relative;
            display: inline-flex;
            align-items: center;
            width: 150px;
            height: 40px;
            padding: 4px;
            border-radius: 30px;
            background: #e4ece6;
            border: 1px solid #cbd9ce;
            overflow: hidden;
            flex-shrink: 0;
            margin: 0;
        }

        .language-switcher a {
            position: relative;
            z-index: 2;
            display: flex;
            justify-content: center;
            align-items: center;
            width: 50%;
            height: 32px;
            border-radius: 25px;
            color: #176b43;
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
            white-space: nowrap;
            transition: color 0.25s ease;
        }

        .language-switcher a:hover {
            text-decoration: none;
        }

        .language-switcher a.active {
            color: #ffffff;
        }

        .language-switcher::before {
            content: "";
            position: absolute;
            z-index: 1;
            top: 4px;
            left: 4px;
            width: calc(50% - 4px);
            height: 30px;
            border-radius: 25px;
            background: #176b43;
            box-shadow: 0 2px 5px #176b4330;
            transition: transform 0.25s ease;
        }

        .language-switcher.english::before {
            transform: translateX(100%);
        }

        /* -------------------------------------------------
           Explore products link
        ------------------------------------------------- */

        .explore-link-wrapper {
            margin: 0 0 20px;
        }

        .explore-link {
            display: inline-block;
            color: #176b43;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .explore-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        /* -------------------------------------------------
           Page heading
        ------------------------------------------------- */

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            color: #176b43;
            font-size: 27px;
            margin: 0;
        }

        .page-heading p {
            color: #68776d;
            font-size: 14px;
            margin-top: 6px;
            line-height: 1.6;
        }

        /* -------------------------------------------------
           Review statistics
        ------------------------------------------------- */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fff;
            padding: 18px;
            border-radius: 10px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .stat-card h3 {
            color: #718076;
            font-size: 13px;
            font-weight: normal;
            margin: 0 0 8px;
        }

        .stat-card .number {
            font-size: 27px;
            font-weight: bold;
            color: #176b43;
        }

        /* -------------------------------------------------
           Reviews section
        ------------------------------------------------- */

        .reviews-section {
            background: #fff;
            padding: 24px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 22px;
        }

        .section-heading h2 {
            color: #176b43;
            font-size: 20px;
            margin: 0;
        }

        .review-count {
            background: #e5f3e9;
            color: #176b43;
            padding: 6px 13px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: bold;
        }

        .review-card {
            border: 1px solid #e4ebe5;
            border-radius: 10px;
            padding: 20px;
            margin-bottom: 17px;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .review-card:last-child {
            margin-bottom: 0;
        }

        .review-card:hover {
            border-color: #a8d5b5;
            box-shadow: 0 3px 12px #0000000a;
        }

        .review-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            margin-bottom: 14px;
        }

        .product-info {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
        }

        .product-image,
        .product-placeholder {
            width: 65px;
            height: 65px;
            border-radius: 9px;
            flex-shrink: 0;
        }

        .product-image {
            object-fit: contain;
            background: #f3f6f4;
            border: 1px solid #e7eee8;
            padding: 5px;
        }

        .product-placeholder {
            background: #e5f3e9;
            color: #176b43;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 25px;
        }

        .product-info h3 {
            color: #26352b;
            font-size: 16px;
            margin: 0 0 4px;
            overflow-wrap: anywhere;
        }

        .order-reference {
            font-size: 12px;
            color: #78857b;
            overflow-wrap: anywhere;
        }

        /* -------------------------------------------------
           Status badges
        ------------------------------------------------- */

        .status {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status.approved {
            background: #dff5e5;
            color: #16803b;
        }

        .status.pending {
            background: #fff3d6;
            color: #8a5b00;
        }

        .status.rejected {
            background: #ffe5e5;
            color: #b42318;
        }

        /* -------------------------------------------------
           Rating and review content
        ------------------------------------------------- */

        .rating {
            margin: 12px 0;
            font-size: 20px;
            letter-spacing: 2px;
        }

        .star {
            color: #d5d5d5;
        }

        .star.filled {
            color: #f4b400;
        }

        .rating-text {
            color: #68776d;
            font-size: 13px;
            margin-left: 5px;
            letter-spacing: 0;
        }

        .review-text {
            background: #f7f9f7;
            border-radius: 8px;
            padding: 15px;
            color: #46554a;
            font-size: 14px;
            line-height: 1.7;
            overflow-wrap: anywhere;
            white-space: pre-wrap;
        }

        .review-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 15px;
            color: #7a887e;
            font-size: 12px;
        }

        .product-link {
            color: #176b43;
            text-decoration: none;
            font-weight: bold;
        }

        .product-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        /* -------------------------------------------------
           Empty and error states
        ------------------------------------------------- */

        .empty-state {
            text-align: center;
            padding: 45px 20px;
        }

        .empty-icon {
            font-size: 48px;
            margin-bottom: 15px;
        }

        .empty-state h3 {
            color: #176b43;
            margin: 0 0 8px;
            font-size: 20px;
        }

        .empty-state p {
            color: #718076;
            margin-bottom: 20px;
            line-height: 1.6;
        }

        .browse-btn {
            display: inline-block;
            background: #176b43;
            color: #fff;
            padding: 11px 20px;
            border-radius: 7px;
            text-decoration: none;
            font-weight: bold;
        }

        .browse-btn:hover {
            background: #267447;
        }

        .error-message {
            background: #fff0f0;
            color: #b42318;
            border: 1px solid #f1c1c1;
            border-radius: 8px;
            padding: 14px 18px;
            margin-bottom: 20px;
            line-height: 1.6;
        }

        footer {
            text-align: center;
            padding: 25px 10px;
            margin-top: 25px;
            color: #718076;
            font-size: 13px;
        }

        /* -------------------------------------------------
           Responsive design
        ------------------------------------------------- */

        @media (max-width: 850px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 700px) {
            body {
                padding: 15px;
            }

            .topbar {
                justify-content: center;
                text-align: center;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            .header-right {
                justify-content: center;
                gap: 14px;
            }

            .header-right a {
                font-size: 13px;
            }

            .language-switcher {
                width: 150px;
                margin: 0;
            }

            .explore-link-wrapper {
                text-align: center;
            }

            .page-heading h1 {
                font-size: 23px;
            }

            .stats-grid {
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-card .number {
                font-size: 23px;
            }

            .reviews-section {
                padding: 15px;
            }

            .review-card {
                padding: 14px;
            }

            .review-top {
                flex-direction: column;
            }

            .review-top .status {
                align-self: flex-start;
            }

            .product-info h3 {
                font-size: 15px;
            }
        }
    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <main>



        <?php if ($errorMessage !== ""): ?>

            <div class="error-message" role="alert">
                <?= e($errorMessage) ?>
            </div>

        <?php else: ?>

            <section class="stats-grid">

                <div class="stat-card">
                    <h3>
                        <?= e(reviewText("Total Reviews", "মোট রিভিউ")) ?>
                    </h3>
                    <div class="number">
                        <?= (int)$totalReviews ?>
                    </div>
                </div>

                <div class="stat-card">
                    <h3>
                        <?= e(reviewText("Approved Reviews", "অনুমোদিত রিভিউ")) ?>
                    </h3>
                    <div class="number">
                        <?= (int)$approvedReviews ?>
                    </div>
                </div>

                <div class="stat-card">
                    <h3>
                        <?= e(reviewText("Pending Reviews", "অপেক্ষমাণ রিভিউ")) ?>
                    </h3>
                    <div class="number">
                        <?= (int)$pendingReviews ?>
                    </div>
                </div>

                <div class="stat-card">
                    <h3>
                        <?= e(reviewText("Rejected Reviews", "বাতিল রিভিউ")) ?>
                    </h3>
                    <div class="number">
                        <?= (int)$rejectedReviews ?>
                    </div>
                </div>

            </section>

            <section class="reviews-section">

                <div class="section-heading">

                    <h2>
                        <?= e(reviewText(
                            "Your Submitted Reviews",
                            "আপনার জমা দেওয়া রিভিউসমূহ"
                        )) ?>
                    </h2>

                    <span class="review-count">
                        <?= (int)$totalReviews ?>

                        <?php if ($totalReviews === 1): ?>
                            <?= e(reviewText("Review", "টি রিভিউ")) ?>
                        <?php else: ?>
                            <?= e(reviewText("Reviews", "টি রিভিউ")) ?>
                        <?php endif; ?>

                    </span>

                </div>

                <?php if (empty($reviews)): ?>

                    <div class="empty-state">

                        <div class="empty-icon" aria-hidden="true">
                            ⭐
                        </div>

                        <h3>
                            <?= e(reviewText(
                                "You haven't submitted any reviews yet",
                                "আপনি এখনো কোনো রিভিউ জমা দেননি"
                            )) ?>
                        </h3>

                        <p>
                            <?= e(reviewText(
                                "Share your experience by reviewing products you have purchased.",
                                "আপনার কেনা পণ্যগুলোর রিভিউ দিয়ে নিজের অভিজ্ঞতা শেয়ার করুন।"
                            )) ?>
                        </p>

                        <a
                            href="<?= e($productsUrl) ?>"
                            class="browse-btn"
                        >
                            <?= e(reviewText(
                                "Explore Solar Products →",
                                "সোলার পণ্য দেখুন →"
                            )) ?>
                        </a>

                    </div>

                <?php else: ?>

                    <?php foreach ($reviews as $review): ?>

                        <?php

                            $status = $review["status"] ?? "Pending";

                            $productName = !empty($review["product_name"])
                                ? $review["product_name"]
                                : "Product #" . (int)$review["product_id"];

                            $imagePath = reviewProductImageUrl(
                                $review["product_image"] ?? ""
                            );

                            $rating = max(
                                0,
                                min(5, (int)($review["rating"] ?? 0))
                            );

                            $productId = (int)($review["product_id"] ?? 0);
                            $orderId = (int)($review["order_id"] ?? 0);

                        ?>

                        <article class="review-card">

                            <div class="review-top">

                                <div class="product-info">

                                    <?php if ($imagePath !== ""): ?>

                                        <img
                                            src="<?= e($imagePath) ?>"
                                            alt="<?= e($productName) ?>"
                                            class="product-image"
                                            loading="lazy"
                                            onerror="this.hidden=true; this.nextElementSibling.hidden=false;"
                                        >

                                        <div
                                            class="product-placeholder"
                                            hidden
                                            aria-label="<?= e(reviewText(
                                                "Product image unavailable",
                                                "পণ্যের ছবি পাওয়া যায়নি"
                                            )) ?>"
                                        >
                                            📦
                                        </div>

                                    <?php else: ?>

                                        <div
                                            class="product-placeholder"
                                            aria-label="<?= e(reviewText(
                                                "Product image unavailable",
                                                "পণ্যের ছবি পাওয়া যায়নি"
                                            )) ?>"
                                        >
                                            📦
                                        </div>

                                    <?php endif; ?>

                                    <div>

                                        <h3>
                                            <?= e($productName) ?>
                                        </h3>

                                        <div class="order-reference">

                                            <?= e(reviewText("Review ID:", "রিভিউ আইডি:")) ?>
                                            #<?= (int)$review["id"] ?>

                                            <?php if ($orderId > 0): ?>

                                                &nbsp; | &nbsp;

                                                <?= e(reviewText("Order ID:", "অর্ডার আইডি:")) ?>
                                                #<?= $orderId ?>

                                            <?php endif; ?>

                                        </div>

                                    </div>

                                </div>

                                <span class="status <?= e(reviewStatusClass($status)) ?>">
                                    <?= e(reviewStatusLabel($status)) ?>
                                </span>

                            </div>

                            <div
                                class="rating"
                                aria-label="<?= $rating ?> <?= e(reviewText(
                                    "out of 5 stars",
                                    "এর মধ্যে ৫টি স্টার"
                                )) ?>"
                            >

                                <?= displayStars($rating) ?>

                                <span class="rating-text">
                                    <?= $rating ?>/5
                                </span>

                            </div>

                            <div class="review-text"><?= e(
                                $review["review"]
                            ) ?></div>

                            <div class="review-footer">

                                <span>
                                    <?= e(reviewText("Submitted:", "জমা দেওয়ার তারিখ:")) ?>
                                    <?= e(formatReviewDate($review["created_at"] ?? null)) ?>
                                </span>

                                <?php if ($productId > 0): ?>

                                    <a
                                        href="/SolarMan/product_details.php?id=<?= $productId ?>&amp;lang=<?= e(rawurlencode($lang)) ?>"
                                        class="product-link"
                                    >
                                        <?= e(reviewText(
                                            "View Product →",
                                            "পণ্য দেখুন →"
                                        )) ?>
                                    </a>

                                <?php endif; ?>

                            </div>

                        </article>

                    <?php endforeach; ?>

                <?php endif; ?>

            </section>

        <?php endif; ?>

    </main>

</div>

<footer>
    &copy; <?= date("Y") ?> SolarMan.
    <?= e(reviewText("All Rights Reserved.", "সর্বস্বত্ব সংরক্ষিত।")) ?>
</footer>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
