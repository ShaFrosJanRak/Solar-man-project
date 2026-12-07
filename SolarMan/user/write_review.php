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
// Validate logged-in customer
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT
);

if ($userId === false || $userId === null || $userId < 1) {
    http_response_code(403);

    exit(e(reviewText(
        "Unauthorized access.",
        "অননুমোদিত প্রবেশ।"
    )));
}

// ---------------------------------------------------------
// Helper functions
// ---------------------------------------------------------

function reviewTextLength(string $value): int
{
    if (function_exists("mb_strlen")) {
        return mb_strlen($value, "UTF-8");
    }

    $result = preg_match_all('/./us', $value, $matches);

    return $result !== false ? $result : strlen($value);
}

function reviewDate($value): string
{
    if (!is_string($value) || trim($value) === "") {
        return reviewText("Not available", "পাওয়া যায়নি");
    }

    $timestamp = strtotime($value);

    return $timestamp !== false
        ? date("d M Y, h:i A", $timestamp)
        : reviewText("Not available", "পাওয়া যায়নি");
}

function reviewStatusLabel(string $status): string
{
    return match ($status) {
        "Approved" => reviewText("Approved", "অনুমোদিত"),
        "Pending" => reviewText("Pending", "অপেক্ষমাণ"),
        "Rejected" => reviewText("Rejected", "বাতিল"),
        default => $status
    };
}

// ---------------------------------------------------------
// Customer navigation
// ---------------------------------------------------------

$languageQuery = "?lang=" . rawurlencode($lang);

$homeUrl = "/SolarMan/index.php" . $languageQuery;
$dashboardUrl = "/SolarMan/user/user.php" . $languageQuery;
$cartUrl = "/SolarMan/user/cart.php" . $languageQuery;
$profileUrl = "/SolarMan/user/profile.php" . $languageQuery;
$logoutUrl = "/SolarMan/logout.php" . $languageQuery;
$ordersUrl = "/SolarMan/user/my_orders.php" . $languageQuery;
$exploreUrl = "/SolarMan/view_products.php" . $languageQuery;

// ---------------------------------------------------------
// Language switcher URLs
// ---------------------------------------------------------

$banglaUrl = languageUrl("bn");
$englishUrl = languageUrl("en");

// ---------------------------------------------------------
// Cart count
// ---------------------------------------------------------

$cartCount = 0;

if (isset($_SESSION["cart"]) && is_array($_SESSION["cart"])) {
    foreach ($_SESSION["cart"] as $cartItem) {
        $quantity = is_array($cartItem)
            ? ($cartItem["quantity"] ?? 1)
            : $cartItem;

        if (
            is_int($quantity) ||
            (is_string($quantity) && ctype_digit($quantity))
        ) {
            $quantity = (int)$quantity;

            if ($quantity > 0) {
                $cartCount += $quantity;
            }
        }
    }
}

// ---------------------------------------------------------
// Validate request IDs
// ---------------------------------------------------------

$orderIdRaw = $_GET["order_id"] ?? null;
$productIdRaw = $_GET["product_id"] ?? null;

$orderId = filter_var(
    $orderIdRaw,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

$productId = filter_var(
    $productIdRaw,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if (
    $orderId === false ||
    $orderId === null ||
    $productId === false ||
    $productId === null
) {
    http_response_code(400);

    exit(e(reviewText(
        "Invalid order or product information.",
        "অর্ডার অথবা পণ্যের তথ্য সঠিক নয়।"
    )));
}

$orderId = (int)$orderId;
$productId = (int)$productId;

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["review_csrf"]) ||
    !is_string($_SESSION["review_csrf"])
) {
    $_SESSION["review_csrf"] = bin2hex(random_bytes(32));
}

$error = "";
$success = "";

$reviewInputValue = "";
$ratingInputValue = "";

$product = null;
$existingReview = null;

// ---------------------------------------------------------
// Product review eligibility condition
//
// A customer can review a product when:
//
// 1. The order is Completed; OR
// 2. Its installation is Completed and the customer
//    has confirmed the installation.
//
// The order must still belong to the logged-in customer.
// The product must still belong to that order.
// ---------------------------------------------------------

$reviewEligibilitySql = "
    (
        o.status = 'Completed'
        OR EXISTS (
            SELECT 1
            FROM installations i
            WHERE i.order_id = o.id
              AND i.status = 'Completed'
              AND i.customer_confirmed_at IS NOT NULL
              AND i.customer_confirmed_at <> '0000-00-00 00:00:00'
        )
    )
";

// ---------------------------------------------------------
// Fetch product and verify order ownership and eligibility.
// Supports order_items and legacy orders.product_id.
// ---------------------------------------------------------

try {
    $stmt = $pdo->prepare("
        SELECT
            o.id AS order_id,
            o.status AS order_status,
            p.id AS product_id,
            p.name AS product_name
        FROM orders o
        INNER JOIN products p
            ON p.id = ?
        WHERE o.id = ?
          AND o.user_id = ?
          AND $reviewEligibilitySql
          AND (
                EXISTS (
                    SELECT 1
                    FROM order_items oi
                    WHERE oi.order_id = o.id
                      AND oi.product_id = p.id
                )
                OR o.product_id = p.id
          )
        LIMIT 1
    ");

    $stmt->execute([
        $productId,
        $orderId,
        $userId
    ]);

    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        http_response_code(403);

        exit(e(reviewText(
            "Reviews are available only for products from your completed orders or customer-confirmed completed installations.",
            "শুধুমাত্র আপনার সম্পন্ন অর্ডার অথবা গ্রাহক কর্তৃক নিশ্চিত করা সম্পন্ন ইনস্টলেশনের পণ্যের জন্য রিভিউ দেওয়া যাবে।"
        )));
    }

} catch (PDOException $exception) {
    error_log(
        "SolarMan Review Product Query Error: " .
        $exception->getMessage()
    );

    http_response_code(500);

    exit(e(reviewText(
        "Unable to load the product information. Please try again later.",
        "পণ্যের তথ্য লোড করা সম্ভব হয়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
    )));
}

// ---------------------------------------------------------
// Fetch existing review
// ---------------------------------------------------------

try {
    $stmt = $pdo->prepare("
        SELECT
            id,
            rating,
            review,
            status,
            created_at
        FROM product_reviews
        WHERE user_id = ?
          AND product_id = ?
          AND order_id = ?
        LIMIT 1
    ");

    $stmt->execute([
        $userId,
        $productId,
        $orderId
    ]);

    $existingReview = $stmt->fetch(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log(
        "SolarMan Existing Review Query Error: " .
        $exception->getMessage()
    );

    http_response_code(500);

    exit(e(reviewText(
        "Unable to check your existing review. Please try again later.",
        "আপনার পূর্বের রিভিউ যাচাই করা সম্ভব হয়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
    )));
}

// ---------------------------------------------------------
// Handle review submission
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["review_csrf"] ?? null;
    $ratingRaw = $_POST["rating"] ?? null;
    $reviewRaw = $_POST["review"] ?? null;

    $validCsrf = (
        is_string($token) &&
        hash_equals($_SESSION["review_csrf"], $token)
    );

    $ratingInputValue = is_string($ratingRaw)
        ? $ratingRaw
        : "";

    $reviewInputValue = is_string($reviewRaw)
        ? trim($reviewRaw)
        : "";

    if (!$validCsrf) {
        $error = reviewText(
            "Invalid request. Please refresh the page and try again.",
            "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

    } elseif ($existingReview) {
        $error = reviewText(
            "You have already submitted a review for this product.",
            "আপনি ইতোমধ্যে এই পণ্যের জন্য একটি রিভিউ জমা দিয়েছেন।"
        );

    } elseif (
        !is_string($ratingRaw) ||
        !is_string($reviewRaw)
    ) {
        $error = reviewText(
            "Invalid review information.",
            "রিভিউয়ের তথ্য সঠিক নয়।"
        );

    } else {
        $rating = filter_var(
            $ratingInputValue,
            FILTER_VALIDATE_INT
        );

        $reviewLength = reviewTextLength($reviewInputValue);

        if (
            $rating === false ||
            $rating === null ||
            $rating < 1 ||
            $rating > 5
        ) {
            $error = reviewText(
                "Please select a rating between 1 and 5 stars.",
                "অনুগ্রহ করে ১ থেকে ৫ স্টারের মধ্যে একটি রেটিং নির্বাচন করুন।"
            );

        } elseif ($reviewInputValue === "") {
            $error = reviewText(
                "Please write your review.",
                "অনুগ্রহ করে আপনার রিভিউ লিখুন।"
            );

        } elseif ($reviewLength > 2000) {
            $error = reviewText(
                "Your review cannot exceed 2000 characters.",
                "আপনার রিভিউ ২০০০ অক্ষরের বেশি হতে পারবে না।"
            );

        } else {
            try {
                $pdo->beginTransaction();

                // Lock and recheck the order.
                // The same eligibility rule is applied again
                // immediately before inserting the review.

                $verifyOrder = $pdo->prepare("
                    SELECT
                        o.id,
                        o.status
                    FROM orders o
                    WHERE o.id = ?
                      AND o.user_id = ?
                      AND (
                            o.status = 'Completed'
                            OR EXISTS (
                                SELECT 1
                                FROM installations i
                                WHERE i.order_id = o.id
                                  AND i.status = 'Completed'
                                  AND i.customer_confirmed_at IS NOT NULL
                                  AND i.customer_confirmed_at <> '0000-00-00 00:00:00'
                            )
                      )
                      AND (
                            EXISTS (
                                SELECT 1
                                FROM order_items oi
                                WHERE oi.order_id = o.id
                                  AND oi.product_id = ?
                            )
                            OR o.product_id = ?
                      )
                    LIMIT 1
                    FOR UPDATE
                ");

                $verifyOrder->execute([
                    $orderId,
                    $userId,
                    $productId,
                    $productId
                ]);

                $verifiedOrder = $verifyOrder->fetch(PDO::FETCH_ASSOC);

                if (!$verifiedOrder) {
                    throw new RuntimeException(
                        "This order is no longer eligible for a review."
                    );
                }

                // Check for an existing review again.
                $duplicateCheck = $pdo->prepare("
                    SELECT id
                    FROM product_reviews
                    WHERE user_id = ?
                      AND product_id = ?
                      AND order_id = ?
                    LIMIT 1
                ");

                $duplicateCheck->execute([
                    $userId,
                    $productId,
                    $orderId
                ]);

                if ($duplicateCheck->fetch()) {
                    throw new RuntimeException(
                        "A review for this product and order already exists."
                    );
                }

                // Insert review.
                $insert = $pdo->prepare("
                    INSERT INTO product_reviews (
                        user_id,
                        product_id,
                        order_id,
                        rating,
                        review
                    )
                    VALUES (?, ?, ?, ?, ?)
                ");

                $insert->execute([
                    $userId,
                    $productId,
                    $orderId,
                    $rating,
                    $reviewInputValue
                ]);

                $pdo->commit();

                // Rotate CSRF token after successful submission.
                $_SESSION["review_csrf"] = bin2hex(random_bytes(32));

                header(
                    "Location: write_review.php?order_id=" .
                    $orderId .
                    "&product_id=" .
                    $productId .
                    "&submitted=1&lang=" .
                    rawurlencode($lang),
                    true,
                    303
                );

                exit;

            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ((string)$exception->getCode() === "23000") {
                    $error = reviewText(
                        "A review for this product and order already exists.",
                        "এই পণ্য এবং অর্ডারের জন্য একটি রিভিউ ইতোমধ্যে জমা দেওয়া হয়েছে।"
                    );

                } else {
                    error_log(
                        "SolarMan Review Submission Error: " .
                        $exception->getMessage()
                    );

                    $error = reviewText(
                        "Something went wrong while submitting your review. Please try again.",
                        "আপনার রিভিউ জমা দেওয়ার সময় সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
                    );
                }

            } catch (RuntimeException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = match ($exception->getMessage()) {
                    "This order is no longer eligible for a review." =>
                        reviewText(
                            "This order is no longer eligible for a review.",
                            "এই অর্ডারটি আর রিভিউ দেওয়ার উপযুক্ত নয়।"
                        ),

                    "A review for this product and order already exists." =>
                        reviewText(
                            "A review for this product and order already exists.",
                            "এই পণ্য এবং অর্ডারের জন্য একটি রিভিউ ইতোমধ্যে জমা দেওয়া হয়েছে।"
                        ),

                    default => reviewText(
                        "Something went wrong while submitting your review. Please try again.",
                        "আপনার রিভিউ জমা দেওয়ার সময় সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
                    )
                };

            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "SolarMan Unexpected Review Error: " .
                    $exception->getMessage()
                );

                $error = reviewText(
                    "Something went wrong while submitting your review. Please try again.",
                    "আপনার রিভিউ জমা দেওয়ার সময় সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );
            }
        }
    }

    // Rotate token after a valid-CSRF POST attempt,
    // including validation or database errors.
    if ($validCsrf && !headers_sent()) {
        $_SESSION["review_csrf"] = bin2hex(random_bytes(32));
    }
}

// ---------------------------------------------------------
// Load submitted review after redirect
// ---------------------------------------------------------

if (
    isset($_GET["submitted"]) &&
    $_GET["submitted"] === "1"
) {
    $success = reviewText(
        "Your review has been submitted successfully. It is waiting for admin approval.",
        "আপনার রিভিউ সফলভাবে জমা হয়েছে। এটি অ্যাডমিনের অনুমোদনের অপেক্ষায় রয়েছে।"
    );

    try {
        $stmt = $pdo->prepare("
            SELECT
                id,
                rating,
                review,
                status,
                created_at
            FROM product_reviews
            WHERE user_id = ?
              AND product_id = ?
              AND order_id = ?
            LIMIT 1
        ");

        $stmt->execute([
            $userId,
            $productId,
            $orderId
        ]);

        $existingReview = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existingReview) {
            $success = "";

            $error = reviewText(
                "Your review could not be found. Please contact the administrator if you believe it was submitted.",
                "আপনার রিভিউ খুঁজে পাওয়া যায়নি। রিভিউ জমা হয়ে থাকলে অনুগ্রহ করে অ্যাডমিনের সাথে যোগাযোগ করুন।"
            );
        }

    } catch (PDOException $exception) {
        error_log(
            "SolarMan Submitted Review Query Error: " .
            $exception->getMessage()
        );

        $success = "";

        $error = reviewText(
            "Unable to load your submitted review.",
            "আপনার জমা দেওয়া রিভিউ লোড করা সম্ভব হয়নি।"
        );
    }
}

?>

<!DOCTYPE html>
<html lang="<?= e($lang === "en" ? "en" : "bn") ?>">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(reviewText("Write a Review | SolarMan", "রিভিউ লিখুন | SolarMan")) ?>
    </title>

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
            line-height: 1.6;
        }

        .container {
            max-width: 1150px;
            margin: auto;
        }

        /* CUSTOMER HEADER */

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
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
            color: #ffffff;
            font-size: 11px;
            border-radius: 20px;
            text-align: center;
        }

        /* LANGUAGE SWITCHER */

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

        /* EXPLORE PRODUCTS */

        .explore-link {
            display: inline-block;
            margin: 0 0 20px;
            color: #176b43;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .explore-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        /* REVIEW CONTENT */

        .review-container {
            max-width: 750px;
            margin: 20px auto;
        }

        .review-card {
            background: #ffffff;
            padding: 30px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        h1 {
            color: #176b43;
            font-size: 27px;
            margin: 0 0 8px;
        }

        .subtitle {
            color: #687572;
            font-size: 14px;
            margin-bottom: 22px;
        }

        .product-info {
            padding: 17px;
            background: #f3f6f4;
            border-radius: 9px;
            margin-bottom: 25px;
        }

        .product-name {
            font-size: 19px;
            font-weight: bold;
            color: #176b43;
            overflow-wrap: anywhere;
        }

        .product-label {
            color: #687572;
            font-size: 13px;
            margin-top: 4px;
        }

        /* MESSAGES */

        .message {
            padding: 13px 15px;
            border-radius: 7px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
        }

        /* STAR RATING */

        .rating-label {
            display: block;
            font-weight: bold;
            margin-bottom: 8px;
        }

        .stars {
            display: flex;
            flex-direction: row-reverse;
            justify-content: flex-end;
            gap: 5px;
            margin: 10px 0 25px;
            width: fit-content;
        }

        .stars input {
            position: absolute;
            opacity: 0;
            width: 1px;
            height: 1px;
        }

        .stars label {
            font-size: 39px;
            color: #ccc;
            cursor: pointer;
            line-height: 1;
        }

        .stars input:checked ~ label,
        .stars label:hover,
        .stars label:hover ~ label {
            color: #f5b301;
        }

        .stars input:focus-visible + label {
            outline: 2px solid #176b43;
            outline-offset: 3px;
            border-radius: 3px;
        }

        /* REVIEW TEXT */

        textarea {
            width: 100%;
            min-height: 150px;
            padding: 13px;
            border: 1px solid #ccc;
            border-radius: 7px;
            font-family: Arial, sans-serif;
            font-size: 15px;
            resize: vertical;
            margin-top: 9px;
            outline: none;
        }

        textarea:focus {
            border-color: #176b43;
            box-shadow: 0 0 0 2px #176b431a;
        }

        .char-count {
            text-align: right;
            color: #687572;
            font-size: 12px;
            margin-top: 5px;
        }

        /* BUTTON */

        .submit-button {
            background: #176b43;
            color: #ffffff;
            border: none;
            padding: 13px 22px;
            border-radius: 7px;
            cursor: pointer;
            font-size: 15px;
            font-weight: bold;
            margin-top: 17px;
        }

        .submit-button:hover {
            background: #267447;
        }

        /* EXISTING REVIEW */

        .review-status {
            padding: 18px;
            background: #f3f6f4;
            border: 1px solid #e2ebe5;
            border-radius: 9px;
            line-height: 1.8;
        }

        .review-status strong {
            color: #176b43;
        }

        .review-text {
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            margin: 8px 0 15px;
        }

        .review-stars {
            color: #f5b301;
            font-size: 22px;
            letter-spacing: 2px;
        }

        .status-label {
            display: inline-block;
            padding: 4px 10px;
            background: #e0f4e8;
            color: #176b43;
            border-radius: 5px;
            font-size: 13px;
            font-weight: bold;
        }

        /* FOOTER */

        .footer {
            text-align: center;
            color: #687572;
            font-size: 12px;
            margin-top: 22px;
        }

        .footer-link {
            display: inline-block;
            margin-top: 22px;
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
        }

        .footer-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        /* RESPONSIVE */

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

            .review-container {
                margin: 10px auto;
            }

            .review-card {
                padding: 20px;
            }

            h1 {
                font-size: 23px;
            }

            .stars label {
                font-size: 35px;
            }

            textarea {
                font-size: 14px;
            }

            .submit-button {
                width: 100%;
            }
        }

    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <!-- EXPLORE SOLAR PRODUCTS: SEPARATE FROM NAVIGATION -->

    <a href="<?= e($exploreUrl) ?>" class="explore-link">
        <?= e(reviewText(
            "Explore Solar Products →",
            "সোলার পণ্য দেখুন →"
        )) ?>
    </a>

    <main class="review-container">

        <section class="review-card">



            <div class="product-info">

                <div class="product-name">
                    <?= e($product["product_name"]) ?>
                </div>

                <div class="product-label">
                    <?= e(reviewText("Order #", "অর্ডার #")) ?><?= (int)$orderId ?>
                </div>

            </div>

            <?php if ($success !== ""): ?>

                <div class="message success" role="status">
                    <?= e($success) ?>
                </div>

            <?php endif; ?>

            <?php if ($error !== ""): ?>

                <div class="message error" role="alert">
                    <?= e($error) ?>
                </div>

            <?php endif; ?>

            <?php if ($existingReview): ?>

                <h3 style="color:#176b43; margin-bottom:12px;">
                    <?= e(reviewText(
                        "Your Submitted Review",
                        "আপনার জমা দেওয়া রিভিউ"
                    )) ?>
                </h3>

                <div class="review-status">

                    <strong>
                        <?= e(reviewText("Rating:", "রেটিং:")) ?>
                    </strong>

                    <div class="review-stars">
                        <?= str_repeat("★", max(0, min(5, (int)$existingReview["rating"]))) ?>
                        <?= str_repeat("☆", 5 - max(0, min(5, (int)$existingReview["rating"]))) ?>
                    </div>

                    <strong>
                        <?= e(reviewText("Review:", "রিভিউ:")) ?>
                    </strong>

                    <div class="review-text">
                        <?= e($existingReview["review"]) ?>
                    </div>

                    <strong>
                        <?= e(reviewText("Status:", "অবস্থা:")) ?>
                    </strong>

                    <span class="status-label">
                        <?= e(reviewStatusLabel((string)$existingReview["status"])) ?>
                    </span>

                    <p style="margin-top:10px; color:#687572; font-size:13px;">
                        <?= e(reviewText("Submitted:", "জমা দেওয়ার তারিখ:")) ?>
                        <?= e(reviewDate($existingReview["created_at"] ?? null)) ?>
                    </p>

                </div>

            <?php elseif (!$success): ?>

                <form
                    method="POST"
                    action="write_review.php?order_id=<?= (int)$orderId ?>&product_id=<?= (int)$productId ?>&lang=<?= e(rawurlencode($lang)) ?>"
                >

                    <input
                        type="hidden"
                        name="review_csrf"
                        value="<?= e($_SESSION["review_csrf"]) ?>"
                    >

                    <label class="rating-label">
                        <?= e(reviewText("Your Rating", "আপনার রেটিং")) ?>
                    </label>

                    <div class="stars">

                        <?php for ($i = 5; $i >= 1; $i--): ?>

                            <input
                                type="radio"
                                id="star<?= $i ?>"
                                name="rating"
                                value="<?= $i ?>"
                                <?= (
                                    $ratingInputValue !== "" &&
                                    (int)$ratingInputValue === $i
                                ) ? "checked" : "" ?>
                                required
                            >

                            <label
                                for="star<?= $i ?>"
                                title="<?= $i ?> stars"
                            >
                                ★
                            </label>

                        <?php endfor; ?>

                    </div>

                    <label for="review">
                        <strong>
                            <?= e(reviewText(
                                "Write Your Review",
                                "আপনার রিভিউ লিখুন"
                            )) ?>
                        </strong>
                    </label>

                    <textarea
                        id="review"
                        name="review"
                        maxlength="2000"
                        placeholder="<?= e(reviewText(
                            "Share your experience with this product...",
                            "এই পণ্যটি সম্পর্কে আপনার অভিজ্ঞতা শেয়ার করুন..."
                        )) ?>"
                        required
                    ><?= e($reviewInputValue) ?></textarea>

                    <div class="char-count">
                        <?= e(reviewText(
                            "Maximum 2000 characters",
                            "সর্বোচ্চ ২০০০ অক্ষর"
                        )) ?>
                    </div>

                    <button type="submit" class="submit-button">
                        <?= e(reviewText("Submit Review", "রিভিউ জমা দিন")) ?>
                    </button>

                </form>

            <?php endif; ?>

            <a href="<?= e($ordersUrl) ?>" class="footer-link">
                <?= e(reviewText("Back to My Orders", "আমার অর্ডারে ফিরে যান")) ?>
            </a>

        </section>

        <div class="footer">
            &copy; <?= date("Y") ?> SolarMan.
            <?= e(reviewText(
                "Solar Plant Installation and Management System.",
                "সোলার প্ল্যান্ট স্থাপন ও ব্যবস্থাপনা সিস্টেম।"
            )) ?>
        </div>

    </main>

</div>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
