<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Language helper
// ---------------------------------------------------------

function manageReviewsText(
    string $english,
    string $bangla
): string {
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$adminDashboard = "/SolarMan/admin/admin.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/admin/admin_profile.php?lang=" . rawurlencode($lang);
$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// Helpers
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

function formatReviewDate($date): string
{
    if (!is_string($date) || trim($date) === "") {
        return manageReviewsText(
            "Not available",
            "পাওয়া যায়নি"
        );
    }

    $timestamp = strtotime($date);

    return $timestamp !== false
        ? date("d M Y, h:i A", $timestamp)
        : manageReviewsText(
            "Not available",
            "পাওয়া যায়নি"
        );
}

function reviewStatusLabel(string $status): string
{
    $labels = [
        "Pending" => "অপেক্ষমাণ",
        "Approved" => "অনুমোদিত",
        "Rejected" => "প্রত্যাখ্যাত"
    ];

    return manageReviewsText(
        $status,
        $labels[$status] ?? $status
    );
}

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["review_admin_csrf"]) ||
    !is_string($_SESSION["review_admin_csrf"])
) {
    $_SESSION["review_admin_csrf"] = bin2hex(random_bytes(32));
}

$error = "";
$success = "";

// ---------------------------------------------------------
// Handle admin actions
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["review_admin_csrf"], $token)
    ) {
        $error = manageReviewsText(
            "Invalid request. Please refresh the page.",
            "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পৃষ্ঠাটি রিফ্রেশ করুন।"
        );
    } else {
        $reviewIdRaw = $_POST["review_id"] ?? "";
        $action = $_POST["action"] ?? "";

        $reviewId = (
            is_string($reviewIdRaw) &&
            ctype_digit($reviewIdRaw)
        ) ? (int)$reviewIdRaw : 0;

        if ($reviewId <= 0) {
            $error = manageReviewsText(
                "Invalid review ID.",
                "রিভিউ আইডি সঠিক নয়।"
            );
        } elseif (
            !is_string($action) ||
            !in_array($action, ["approve", "reject", "delete"], true)
        ) {
            $error = manageReviewsText(
                "Invalid action.",
                "নির্বাচিত কার্যক্রমটি সঠিক নয়।"
            );
        } else {
            try {
                $pdo->beginTransaction();

                // Lock the review while processing the action.
                $lockStmt = $pdo->prepare("
                    SELECT id, status
                    FROM product_reviews
                    WHERE id = ?
                    FOR UPDATE
                ");

                $lockStmt->execute([$reviewId]);
                $reviewRecord = $lockStmt->fetch(PDO::FETCH_ASSOC);

                if (!$reviewRecord) {
                    $pdo->rollBack();

                    $error = manageReviewsText(
                        "Review not found.",
                        "রিভিউটি খুঁজে পাওয়া যায়নি।"
                    );
                } elseif ($action === "delete") {
                    $deleteStmt = $pdo->prepare("
                        DELETE FROM product_reviews
                        WHERE id = ?
                    ");

                    $deleteStmt->execute([$reviewId]);

                    $pdo->commit();

                    $success = manageReviewsText(
                        "Review deleted successfully.",
                        "রিভিউটি সফলভাবে মুছে ফেলা হয়েছে।"
                    );
                } else {
                    $newStatus = ($action === "approve")
                        ? "Approved"
                        : "Rejected";

                    if ($reviewRecord["status"] === $newStatus) {
                        $pdo->commit();

                        $success = manageReviewsText(
                            "Review status is already " . $newStatus . ".",
                            "রিভিউটির স্ট্যাটাস ইতোমধ্যে " .
                            reviewStatusLabel($newStatus) . " রয়েছে।"
                        );
                    } else {
                        $updateStmt = $pdo->prepare("
                            UPDATE product_reviews
                            SET status = ?
                            WHERE id = ?
                        ");

                        $updateStmt->execute([
                            $newStatus,
                            $reviewId
                        ]);

                        $pdo->commit();

                        $success = manageReviewsText(
                            "Review status updated to " . $newStatus . ".",
                            "রিভিউটির স্ট্যাটাস সফলভাবে " .
                            reviewStatusLabel($newStatus) .
                            " করা হয়েছে।"
                        );
                    }
                }

                // Rotate CSRF token after a valid POST.
                $_SESSION["review_admin_csrf"] = bin2hex(random_bytes(32));

            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Review management database error: " .
                    $exception->getMessage()
                );

                $error = manageReviewsText(
                    "A database error occurred. Please try again.",
                    "ডেটাবেজে সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Review management error: " .
                    $exception->getMessage()
                );

                $error = manageReviewsText(
                    "Unable to process the review action. Please try again.",
                    "রিভিউয়ের কার্যক্রম সম্পন্ন করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );
            }
        }
    }
}

// ---------------------------------------------------------
// Review status filter
// ---------------------------------------------------------

$allowedFilters = [
    "All",
    "Pending",
    "Approved",
    "Rejected"
];

$filter = $_GET["status"] ?? "All";

if (
    !is_string($filter) ||
    !in_array($filter, $allowedFilters, true)
) {
    $filter = "All";
}

// ---------------------------------------------------------
// Summary counts
// ---------------------------------------------------------

$summary = [
    "total_reviews" => 0,
    "pending_reviews" => 0,
    "approved_reviews" => 0,
    "rejected_reviews" => 0
];

try {
    $summaryStmt = $pdo->query("
        SELECT
            COUNT(*) AS total_reviews,
            COALESCE(SUM(status = 'Pending'), 0) AS pending_reviews,
            COALESCE(SUM(status = 'Approved'), 0) AS approved_reviews,
            COALESCE(SUM(status = 'Rejected'), 0) AS rejected_reviews
        FROM product_reviews
    ");

    $summaryResult = $summaryStmt->fetch(PDO::FETCH_ASSOC);

    if ($summaryResult) {
        $summary = array_merge($summary, $summaryResult);
    }

} catch (PDOException $exception) {
    error_log(
        "Review summary database error: " .
        $exception->getMessage()
    );

    $error = $error ?: manageReviewsText(
        "Unable to load review statistics.",
        "রিভিউয়ের পরিসংখ্যান লোড করা সম্ভব হয়নি।"
    );
}

// ---------------------------------------------------------
// Fetch reviews
// ---------------------------------------------------------

$reviews = [];

try {
    $sql = "
        SELECT
            pr.id,
            pr.user_id,
            pr.product_id,
            pr.order_id,
            pr.rating,
            pr.review,
            pr.status,
            pr.created_at,
            u.full_name AS customer_name,
            p.name AS product_name
        FROM product_reviews pr
        LEFT JOIN users u
            ON pr.user_id = u.id
        LEFT JOIN products p
            ON pr.product_id = p.id
    ";

    $params = [];

    if ($filter !== "All") {
        $sql .= " WHERE pr.status = ?";
        $params[] = $filter;
    }

    $sql .= " ORDER BY pr.created_at DESC, pr.id DESC";

    $reviewsStmt = $pdo->prepare($sql);
    $reviewsStmt->execute($params);

    $reviews = $reviewsStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log(
        "Review listing database error: " .
        $exception->getMessage()
    );

    $error = $error ?: manageReviewsText(
        "Unable to load customer reviews.",
        "গ্রাহকদের রিভিউ লোড করা সম্ভব হয়নি।"
    );
}

// ---------------------------------------------------------
// Language switcher URLs
// ---------------------------------------------------------

$banglaUrl = languageUrl("bn");
$englishUrl = languageUrl("en");

?>
<!DOCTYPE html>
<html lang="<?= e($lang === "en" ? "en" : "bn") ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta
        name="description"
        content="<?= e(manageReviewsText(
            "SolarMan Admin Customer Review Management",
            "SolarMan অ্যাডমিন গ্রাহক রিভিউ ব্যবস্থাপনা"
        )) ?>"
    >

    <title>
        <?= e(manageReviewsText(
            "Manage Reviews | SolarMan Admin",
            "রিভিউ ব্যবস্থাপনা | SolarMan অ্যাডমিন"
        )) ?>
    </title>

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
            line-height: 1.6;
        }

        .container {
            max-width: 1150px;
            margin: auto;
        }

        /* Standard Admin Header */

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
        }

        .logo img {
            width: 230px;
            height: 65px;
            object-fit: contain;
            display: block;
        }

        .topbar-links {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 18px;
        }

        .topbar-links a {
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
            font-size: 14px;
        }

        .topbar-links a:hover {
            color: #267447;
            text-decoration: underline;
        }

        .logout-link {
            color: #b42318 !important;
        }

        /* Sliding Language Switcher */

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

        h1,
        h2 {
            color: #176b43;
        }

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            margin-bottom: 5px;
        }

        .page-heading p {
            color: #66756a;
            margin-top: 5px;
        }

        /* Messages */

        .message {
            padding: 12px 15px;
            border-radius: 8px;
            margin-bottom: 20px;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
        }

        /* Summary Cards */

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 28px;
        }

        .summary-card {
            background: white;
            padding: 22px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .summary-card h3 {
            font-size: 14px;
            color: #66756a;
            margin: 0 0 8px;
        }

        .summary-card p {
            font-size: 28px;
            font-weight: bold;
            color: #176b43;
            margin: 0;
        }

        /* Filters */

        .filter-section {
            background: white;
            padding: 18px;
            border-radius: 10px;
            margin-bottom: 22px;
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .filter-section strong {
            margin-right: 8px;
        }

        .filter-btn {
            display: inline-block;
            padding: 9px 15px;
            border-radius: 7px;
            background: #edf3ef;
            color: #176b43;
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
            transition: background 0.2s ease;
        }

        .filter-btn:hover,
        .filter-btn.active {
            background: #176b43;
            color: white;
        }

        /* Review Cards */

        .review-card {
            background: white;
            padding: 23px;
            margin-bottom: 18px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .review-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 15px;
            border-bottom: 1px solid #edf0ee;
            padding-bottom: 15px;
            margin-bottom: 15px;
        }

        .review-top h2 {
            color: #176b43;
            font-size: 18px;
            margin: 0;
            overflow-wrap: anywhere;
        }

        .review-meta {
            color: #687572;
            font-size: 13px;
            margin-top: 5px;
        }

        .rating {
            color: #f5b301;
            font-size: 22px;
            letter-spacing: 2px;
        }

        .review-text {
            color: #46544c;
            background: #f8faf9;
            padding: 16px;
            border-radius: 8px;
            margin: 15px 0;
            overflow-wrap: anywhere;
            white-space: pre-wrap;
        }

        /* Status */

        .status {
            display: inline-block;
            padding: 6px 13px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .Pending {
            background: #fff3cd;
            color: #856404;
        }

        .Approved {
            background: #e0f4e8;
            color: #176b43;
        }

        .Rejected {
            background: #ffe8e8;
            color: #a40000;
        }

        /* Action Buttons */

        .review-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 18px;
        }

        .review-actions form {
            margin: 0;
        }

        .action-btn {
            border: none;
            padding: 11px 16px;
            border-radius: 7px;
            color: white;
            cursor: pointer;
            font-size: 13px;
            font-weight: bold;
            transition: background 0.2s ease;
        }

        .approve-btn {
            background: #176b43;
        }

        .approve-btn:hover {
            background: #267447;
        }

        .reject-btn {
            background: #b47a00;
        }

        .reject-btn:hover {
            background: #956500;
        }

        .delete-btn {
            background: #a40000;
        }

        .delete-btn:hover {
            background: #850000;
        }

        /* Empty State */

        .empty {
            background: white;
            padding: 45px 20px;
            text-align: center;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
            color: #687572;
        }

        .empty h2 {
            color: #176b43;
            margin-bottom: 8px;
        }

        /* Responsive */

        @media (max-width: 900px) {
            .summary-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 600px) {
            body {
                padding: 15px;
            }

            .topbar {
                justify-content: center;
                text-align: center;
            }

            .topbar-links {
                justify-content: center;
                gap: 14px;
            }

            .language-switcher {
                width: 150px;
                margin: 0 auto;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            .summary-grid {
                grid-template-columns: 1fr;
            }

            .review-card {
                padding: 17px;
            }

            .page-heading h1 {
                font-size: 24px;
            }

            .review-actions {
                flex-direction: column;
            }

            .review-actions form {
                width: 100%;
            }

            .action-btn {
                width: 100%;
            }
        }
    </style>

</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>


    <!-- Page Heading -->



    <!-- Notifications -->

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

    <!-- Summary Cards -->

    <div class="summary-grid">

        <div class="summary-card">
            <h3>
                <?= e(manageReviewsText("Total Reviews", "মোট রিভিউ")) ?>
            </h3>
            <p><?= (int)($summary["total_reviews"] ?? 0) ?></p>
        </div>

        <div class="summary-card">
            <h3>
                <?= e(manageReviewsText("Pending Reviews", "অপেক্ষমাণ রিভিউ")) ?>
            </h3>
            <p><?= (int)($summary["pending_reviews"] ?? 0) ?></p>
        </div>

        <div class="summary-card">
            <h3>
                <?= e(manageReviewsText("Approved Reviews", "অনুমোদিত রিভিউ")) ?>
            </h3>
            <p><?= (int)($summary["approved_reviews"] ?? 0) ?></p>
        </div>

        <div class="summary-card">
            <h3>
                <?= e(manageReviewsText("Rejected Reviews", "প্রত্যাখ্যাত রিভিউ")) ?>
            </h3>
            <p><?= (int)($summary["rejected_reviews"] ?? 0) ?></p>
        </div>

    </div>

    <!-- Review Filters -->

    <div class="filter-section">

        <strong>
            <?= e(manageReviewsText("Filter Reviews:", "রিভিউ ফিল্টার করুন:")) ?>
        </strong>

        <?php
        $filterLabels = [
            "All" => "সব",
            "Pending" => "অপেক্ষমাণ",
            "Approved" => "অনুমোদিত",
            "Rejected" => "প্রত্যাখ্যাত"
        ];
        ?>

        <?php foreach ($allowedFilters as $filterOption): ?>

            <?php
            $filterUrl = "/SolarMan/admin/manage_reviews.php?" .
                http_build_query([
                    "status" => $filterOption,
                    "lang" => $lang
                ]);
            ?>

            <a
                href="<?= e($filterUrl) ?>"
                class="filter-btn <?= $filter === $filterOption ? "active" : "" ?>"
                <?= $filter === $filterOption ? 'aria-current="page"' : "" ?>
            >
                <?= e(manageReviewsText(
                    $filterOption,
                    $filterLabels[$filterOption]
                )) ?>
            </a>

        <?php endforeach; ?>

    </div>

    <!-- Review List -->

    <?php if (!empty($reviews)): ?>

        <?php foreach ($reviews as $review): ?>

            <?php
            $reviewStatus = (string)($review["status"] ?? "");
            $rating = max(0, min(5, (int)($review["rating"] ?? 0)));
            $currentReviewId = (int)$review["id"];

            $productName = $review["product_name"] ?? null;
            $customerName = $review["customer_name"] ?? null;

            if (!is_string($productName) || trim($productName) === "") {
                $productName = manageReviewsText(
                    "Product unavailable",
                    "পণ্য পাওয়া যায়নি"
                );
            }

            if (!is_string($customerName) || trim($customerName) === "") {
                $customerName = manageReviewsText(
                    "Customer unavailable",
                    "গ্রাহকের তথ্য পাওয়া যায়নি"
                );
            }

            // Only known database statuses receive status CSS classes.
            $statusClass = in_array(
                $reviewStatus,
                ["Pending", "Approved", "Rejected"],
                true
            ) ? $reviewStatus : "";
            ?>

            <section class="review-card">

                <div class="review-top">

                    <div>

                        <h2>
                            <?= e($productName) ?>
                        </h2>

                        <p class="review-meta">
                            <?= e(manageReviewsText("Customer:", "গ্রাহক:")) ?>
                            <?= e($customerName) ?>
                        </p>

                        <p class="review-meta">
                            <?= e(manageReviewsText("Order", "অর্ডার")) ?>
                            #<?= (int)($review["order_id"] ?? 0) ?>

                            |

                            <?= e(manageReviewsText("Review ID", "রিভিউ আইডি")) ?>
                            #<?= $currentReviewId ?>
                        </p>

                        <p class="review-meta">
                            <?= e(manageReviewsText("Submitted:", "জমা দেওয়ার তারিখ:")) ?>
                            <?= e(formatReviewDate($review["created_at"] ?? null)) ?>
                        </p>

                    </div>

                    <div>

                        <span class="status <?= e($statusClass) ?>">
                            <?= e(reviewStatusLabel($reviewStatus)) ?>
                        </span>

                    </div>

                </div>

                <!-- Rating -->

                <div class="rating">

                    <?= str_repeat("★", $rating) ?><?= str_repeat("☆", 5 - $rating) ?>

                    <span style="color:#687572;font-size:13px;">
                        (<?= $rating ?>/5)
                    </span>

                </div>

                <!-- Review Text -->

                <div class="review-text"><?= e($review["review"] ?? "") ?></div>

                <!-- Admin Actions -->

                <div class="review-actions">

                    <?php if ($reviewStatus !== "Approved"): ?>

                        <form method="POST">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e($_SESSION["review_admin_csrf"]) ?>"
                            >

                            <input
                                type="hidden"
                                name="review_id"
                                value="<?= $currentReviewId ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="approve"
                            >

                            <button
                                type="submit"
                                class="action-btn approve-btn"
                            >
                                ✓ <?= e(manageReviewsText(
                                    "Approve Review",
                                    "রিভিউ অনুমোদন করুন"
                                )) ?>
                            </button>

                        </form>

                    <?php endif; ?>

                    <?php if ($reviewStatus !== "Rejected"): ?>

                        <form method="POST">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e($_SESSION["review_admin_csrf"]) ?>"
                            >

                            <input
                                type="hidden"
                                name="review_id"
                                value="<?= $currentReviewId ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="reject"
                            >

                            <button
                                type="submit"
                                class="action-btn reject-btn"
                            >
                                ✕ <?= e(manageReviewsText(
                                    "Reject Review",
                                    "রিভিউ প্রত্যাখ্যান করুন"
                                )) ?>
                            </button>

                        </form>

                    <?php endif; ?>

                    <form
                        method="POST"
                        onsubmit="return confirmReviewDelete();"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($_SESSION["review_admin_csrf"]) ?>"
                        >

                        <input
                            type="hidden"
                            name="review_id"
                            value="<?= $currentReviewId ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="delete"
                        >

                        <button
                            type="submit"
                            class="action-btn delete-btn"
                        >
                            <?= e(manageReviewsText(
                                "Delete Review",
                                "রিভিউ মুছে ফেলুন"
                            )) ?>
                        </button>

                    </form>

                </div>

            </section>

        <?php endforeach; ?>

    <?php else: ?>

        <div class="empty">

            <h2>
                <?= e(manageReviewsText("No Reviews Found", "কোনো রিভিউ পাওয়া যায়নি")) ?>
            </h2>

            <p>
                <?= e(manageReviewsText(
                    "There are currently no reviews in this category.",
                    "এই ক্যাটাগরিতে বর্তমানে কোনো রিভিউ নেই।"
                )) ?>
            </p>

        </div>

    <?php endif; ?>

</div>

<script>

function confirmReviewDelete() {

    const currentLanguage = <?= json_encode(
        $lang,
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ) ?>;

    const englishMessage =
        "Are you sure you want to permanently delete this review?";

    const banglaMessage =
        "আপনি কি নিশ্চিত যে এই রিভিউটি স্থায়ীভাবে মুছে ফেলতে চান?";

    if (currentLanguage === "bn") {
        return confirm(banglaMessage);
    }

    return confirm(englishMessage);
}

</script>

</body>
</html>
