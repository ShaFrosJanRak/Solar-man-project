<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/notifications.php";
$notificationUnreadCount = 0;
try {
    $notificationCountStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $notificationCountStmt->execute([(int)currentUserId()]);
    $notificationUnreadCount = (int)$notificationCountStmt->fetchColumn();
} catch (Throwable $e) {
    error_log("SolarMan notification count: " . $e->getMessage());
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
// Dashboard translations
// ---------------------------------------------------------

function dashboardText(
    string $key,
    string $english,
    string $bangla
): string {
    global $t, $lang;

    if (
        isset($t[$key]) &&
        is_string($t[$key]) &&
        trim($t[$key]) !== ""
    ) {
        return $t[$key];
    }

    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Language-aware URLs
// ---------------------------------------------------------

function dashboardUrl(string $path): string
{
    global $lang;

    return $path . (str_contains($path, "?") ? "&" : "?")
        . "lang=" . urlencode($lang);
}

// ---------------------------------------------------------
// Validate logged-in user
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if ($userId === false || $userId === null) {
    http_response_code(403);

    exit(
        dashboardText(
            "invalid_user_session",
            "Invalid user session. Please log in again.",
            "অবৈধ ইউজার সেশন। অনুগ্রহ করে আবার লগইন করুন।"
        )
    );
}

$userId = (int)$userId;

$name = $_SESSION["full_name"] ?? "User";

if (!is_string($name) || trim($name) === "") {
    $name = "User";
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$homeUrl = dashboardUrl("/SolarMan/index.php");
$dashboardUrl = dashboardUrl("/SolarMan/user/user.php");
$cartUrl = dashboardUrl("/SolarMan/user/cart.php");
$profileUrl = dashboardUrl("/SolarMan/user/profile.php");
$productsUrl = dashboardUrl("/SolarMan/view_products.php");

$complaintsUrl = dashboardUrl("/SolarMan/user/my_complaints.php");
$calculatorUrl = dashboardUrl("/SolarMan/user/calculator.php");
$ordersUrl = dashboardUrl("/SolarMan/user/my_orders.php");
$paymentHistoryUrl = dashboardUrl("/SolarMan/user/payment_history.php");
$assessmentUrl = dashboardUrl("/SolarMan/user/assessment.php");
$reviewsUrl = dashboardUrl("/SolarMan/user/my_reviews.php");

$logoutUrl = dashboardUrl("/SolarMan/logout.php");

// ---------------------------------------------------------
// Language switcher
// ---------------------------------------------------------

$englishUrl = languageUrl("en");
$banglaUrl = languageUrl("bn");

// ---------------------------------------------------------
// Calculate cart quantity
// ---------------------------------------------------------

$cartCount = 0;

$cart = $_SESSION["cart"] ?? [];

if (is_array($cart)) {

    foreach ($cart as $item) {

        if (is_array($item)) {
            $quantity = $item["quantity"] ?? 1;
        } else {
            $quantity = $item;
        }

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
// Default statistics
// ---------------------------------------------------------

$stats = [
    "total_orders" => 0,
    "pending_orders" => 0,
    "processing_orders" => 0,
    "completed_orders" => 0
];

$reviewStats = [
    "total_reviews" => 0,
    "pending_reviews" => 0,
    "approved_reviews" => 0,
    "rejected_reviews" => 0
];

$databaseError = false;

// ---------------------------------------------------------
// Fetch dashboard statistics
// ---------------------------------------------------------

try {

    // Order statistics

    $statsStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_orders,
            COALESCE(
                SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END),
                0
            ) AS pending_orders,
            COALESCE(
                SUM(CASE WHEN status = 'Processing' THEN 1 ELSE 0 END),
                0
            ) AS processing_orders,
            COALESCE(
                SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END),
                0
            ) AS completed_orders
        FROM orders
        WHERE user_id = ?
    ");

    $statsStmt->execute([$userId]);

    $orderResult = $statsStmt->fetch(PDO::FETCH_ASSOC);

    if (is_array($orderResult)) {
        $stats = array_merge($stats, $orderResult);
    }

    // Review statistics

    $reviewStatsStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_reviews,
            COALESCE(
                SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END),
                0
            ) AS pending_reviews,
            COALESCE(
                SUM(CASE WHEN status = 'Approved' THEN 1 ELSE 0 END),
                0
            ) AS approved_reviews,
            COALESCE(
                SUM(CASE WHEN status = 'Rejected' THEN 1 ELSE 0 END),
                0
            ) AS rejected_reviews
        FROM product_reviews
        WHERE user_id = ?
    ");

    $reviewStatsStmt->execute([$userId]);

    $reviewResult = $reviewStatsStmt->fetch(PDO::FETCH_ASSOC);

    if (is_array($reviewResult)) {
        $reviewStats = array_merge($reviewStats, $reviewResult);
    }

} catch (PDOException $exception) {

    error_log(
        "User dashboard database error: " .
        $exception->getMessage()
    );

    $databaseError = true;
}

// ---------------------------------------------------------
// Safely format statistics
// ---------------------------------------------------------

function dashboardNumber($value): int
{
    return max(0, (int)($value ?? 0));
}

// ---------------------------------------------------------
// Extra dashboard data (payments, installations, assessments)
// Each query is isolated so one failure never breaks the page.
// ---------------------------------------------------------

function custDashScalar(PDO $pdo, string $sql, array $params = [])
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();

        return ($value === false || $value === null) ? 0 : $value;
    } catch (Throwable $exception) {
        error_log("[SolarMan Customer Dashboard] " . $exception->getMessage());

        return 0;
    }
}

function custDashRows(PDO $pdo, string $sql, array $params = []): array
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        error_log("[SolarMan Customer Dashboard] " . $exception->getMessage());

        return [];
    }
}

function custDashMoney($amount): string
{
    return "৳" . number_format((float)$amount, 0);
}

function custDashStatusLabel(string $status): string
{
    $map = [
        "Pending" => "মুলতুবি",
        "Approved" => "অনুমোদিত",
        "Processing" => "প্রক্রিয়াধীন",
        "Completed" => "সম্পন্ন",
        "Rejected" => "প্রত্যাখ্যাত",
        "Paid" => "পরিশোধিত",
        "Failed" => "ব্যর্থ",
        "Refunded" => "ফেরত",
        "Assigned" => "বরাদ্দকৃত",
        "In Progress" => "চলমান",
        "On Hold" => "স্থগিত",
        "Cancelled" => "বাতিল"
    ];

    return isset($map[$status])
        ? languageText($status, $map[$status])
        : $status;
}

function custDashBadge(string $status): string
{
    switch ($status) {
        case "Completed":
        case "Paid":
            return "sm-badge-leaf";
        case "Approved":
        case "Assigned":
            return "sm-badge-sky";
        case "Processing":
        case "In Progress":
            return "sm-badge-violet";
        case "Rejected":
        case "Failed":
        case "Cancelled":
            return "sm-badge-rose";
        case "Refunded":
            return "sm-badge-ink";
        default:
            return "sm-badge-sun";
    }
}

function custDashAgo(int $timestamp): string
{
    if ($timestamp <= 0) {
        return "";
    }

    $difference = time() - $timestamp;

    if ($difference < 3600) {
        return languageText("Just now", "এইমাত্র");
    }

    if ($difference < 86400) {
        return ((int)floor($difference / 3600)) . languageText(" h ago", " ঘণ্টা আগে");
    }

    if ($difference < 604800) {
        return ((int)floor($difference / 86400)) . languageText(" d ago", " দিন আগে");
    }

    return date("d M Y", $timestamp);
}

$totalPaid = (float)custDashScalar(
    $pdo,
    "SELECT COALESCE(SUM(total_price), 0) FROM orders
     WHERE user_id = ? AND status <> 'Rejected' AND payment_status = 'Paid'",
    [$userId]
);

$amountDue = (float)custDashScalar(
    $pdo,
    "SELECT COALESCE(SUM(total_price), 0) FROM orders
     WHERE user_id = ? AND status <> 'Rejected' AND payment_status = 'Pending'",
    [$userId]
);

$recentOrders = custDashRows(
    $pdo,
    "SELECT o.id, o.total_price, o.status, o.payment_status, o.created_at, o.quantity,
            (SELECT p.name FROM products p WHERE p.id = o.product_id LIMIT 1) AS product_name
     FROM orders o
     WHERE o.user_id = ?
     ORDER BY o.created_at DESC, o.id DESC
     LIMIT 5",
    [$userId]
);

$myInstallations = custDashRows(
    $pdo,
    "SELECT i.id, i.order_id, i.status, i.preferred_date, i.customer_confirmed_at,
            t.full_name AS technician_name
     FROM installations i
     INNER JOIN orders o ON o.id = i.order_id
     LEFT JOIN users t ON t.id = i.technician_id
     WHERE o.user_id = ?
     ORDER BY i.created_at DESC, i.id DESC
     LIMIT 4",
    [$userId]
);

$installationsTotal = (int)custDashScalar(
    $pdo,
    "SELECT COUNT(*) FROM installations i
     INNER JOIN orders o ON o.id = i.order_id
     WHERE o.user_id = ?",
    [$userId]
);

$installationsDone = (int)custDashScalar(
    $pdo,
    "SELECT COUNT(*) FROM installations i
     INNER JOIN orders o ON o.id = i.order_id
     WHERE o.user_id = ? AND i.status = 'Completed'",
    [$userId]
);

$installationsActive = (int)custDashScalar(
    $pdo,
    "SELECT COUNT(*) FROM installations i
     INNER JOIN orders o ON o.id = i.order_id
     WHERE o.user_id = ? AND i.status IN ('Pending', 'Assigned', 'In Progress', 'On Hold')",
    [$userId]
);

$myAssessments = custDashRows(
    $pdo,
    "SELECT id, status, preferred_date, created_at
     FROM assessment_requests
     WHERE user_id = ?
     ORDER BY created_at DESC
     LIMIT 3",
    [$userId]
);

$assessmentsTotal = (int)custDashScalar(
    $pdo,
    "SELECT COUNT(*) FROM assessment_requests WHERE user_id = ?",
    [$userId]
);

$openComplaints = (int)custDashScalar(
    $pdo,
    "SELECT COUNT(*) FROM complaints WHERE user_id = ? AND status IN ('Pending', 'Under Review')",
    [$userId]
);

$myNotifications = custDashRows(
    $pdo,
    "SELECT title, message, is_read, created_at
     FROM notifications
     WHERE user_id = ?
     ORDER BY created_at DESC
     LIMIT 4",
    [$userId]
);

$totalOrdersNumber = dashboardNumber($stats["total_orders"]);
$inFlightOrders = dashboardNumber($stats["pending_orders"]) + dashboardNumber($stats["processing_orders"]);

// Journey steps: assessment -> order -> payment -> installation -> review
$journeyDone = [
    $assessmentsTotal > 0,
    $totalOrdersNumber > 0,
    $totalPaid > 0,
    $installationsDone > 0,
    dashboardNumber($reviewStats["total_reviews"]) > 0
];

$journeyLabels = [
    [languageText("Site assessment", "সাইট মূল্যায়ন"), languageText("Request a technician visit", "টেকনিশিয়ানের পরিদর্শনের অনুরোধ"), $assessmentUrl],
    [languageText("Place an order", "অর্ডার করুন"), languageText("Choose panels, batteries and inverters", "প্যানেল, ব্যাটারি ও ইনভার্টার বেছে নিন"), $productsUrl],
    [languageText("Pay securely", "নিরাপদে পেমেন্ট করুন"), languageText("bKash, Nagad, Rocket, card or bank", "বিকাশ, নগদ, রকেট, কার্ড বা ব্যাংক"), $paymentHistoryUrl],
    [languageText("Installation", "ইনস্টলেশন"), languageText("Our technician sets up your system", "আমাদের টেকনিশিয়ান সিস্টেম বসাবেন"), $ordersUrl],
    [languageText("Share your review", "রিভিউ দিন"), languageText("Help other customers decide", "অন্য গ্রাহকদের সিদ্ধান্তে সাহায্য করুন"), $reviewsUrl]
];

$journeyCurrent = -1;

foreach ($journeyDone as $stepIndex => $stepDone) {
    if (!$stepDone) {
        $journeyCurrent = $stepIndex;
        break;
    }
}

$custHour = (int)date("G");

if ($custHour < 12) {
    $custGreeting = languageText("Good morning", "শুভ সকাল");
} elseif ($custHour < 17) {
    $custGreeting = languageText("Good afternoon", "শুভ অপরাহ্ন");
} else {
    $custGreeting = languageText("Good evening", "শুভ সন্ধ্যা");
}

?>
<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>
        <?= e(dashboardText(
            "customer_dashboard_title",
            "Customer Dashboard",
            "গ্রাহক ড্যাশবোর্ড"
        )) ?> | SolarMan
    </title>

    <link rel="icon" href="/SolarMan/assets/images/solarman-logo.png">
    <link rel="stylesheet" href="/SolarMan/assets/css/solarman-ui.css?v=2">

    <style>
        .cust-journey { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; padding: 18px 22px 22px; }
        .cust-step {
            position: relative; display: block; padding: 16px 14px 14px; border-radius: 14px;
            border: 1px solid var(--sm-line); background: #fafbfd; text-decoration: none !important;
        }
        .cust-step:hover { border-color: var(--sm-sun); background: #fff; }
        .cust-step .cust-mark {
            width: 30px; height: 30px; border-radius: 50%; margin-bottom: 10px;
            display: inline-flex; align-items: center; justify-content: center;
            background: #e6ebf3; color: var(--sm-muted); font-weight: 800; font-size: 13px;
        }
        .cust-step strong { display: block; font-size: 14px; color: var(--sm-ink); }
        .cust-step span.cust-hint { display: block; margin-top: 3px; font-size: 12.5px; color: var(--sm-muted); line-height: 1.4; }
        .cust-step.is-done { background: var(--sm-leaf-soft); border-color: #b5e2c6; }
        .cust-step.is-done .cust-mark { background: var(--sm-leaf); color: #fff; }
        .cust-step.is-current { background: var(--sm-sun-soft); border-color: #f1d48a; box-shadow: 0 0 0 3px rgba(245, 163, 0, .15); }
        .cust-step.is-current .cust-mark { background: var(--sm-sun); color: #2b1f00; }
        @media (max-width: 1100px) { .cust-journey { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 520px) { .cust-journey { grid-template-columns: 1fr; } }

        .cust-job { display: flex; align-items: center; gap: 14px; padding: 14px 0; border-bottom: 1px solid var(--sm-line); }
        .cust-job:last-child { border-bottom: 0; }
        .cust-job-list { list-style: none; margin: 0; padding: 4px 22px 14px; }
        .cust-job strong { display: block; font-size: 14px; color: var(--sm-ink); }
        .cust-job small { display: block; font-size: 12.5px; color: var(--sm-muted); }
        .cust-job .sm-badge { margin-left: auto; }
        .cust-callout {
            display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px;
            padding: 22px 24px; border-radius: var(--sm-radius-l); margin-bottom: 22px;
            background: linear-gradient(120deg, var(--sm-ink) 0%, var(--sm-ink-3) 100%); color: #fff;
        }
        .cust-callout h2 { margin: 0 0 4px; font-size: 19px; font-weight: 800; }
        .cust-callout p { margin: 0; color: #b9c6dc; font-size: 14px; max-width: 560px; }
        .cust-money-note { font-size: 12.5px; color: var(--sm-faint); margin-top: 6px; }
        .sm-notice-list { list-style: none; margin: 0; padding: 6px 22px 16px; }
        .sm-notice-list li { padding: 12px 0; border-bottom: 1px solid var(--sm-line); }
        .sm-notice-list li:last-child { border-bottom: 0; }
        .sm-notice-list strong { display: block; font-size: 14px; color: var(--sm-ink); }
        .sm-notice-list span { font-size: 12.5px; color: var(--sm-muted); }
        .sm-notice-list .is-unread strong::before {
            content: ""; display: inline-block; width: 8px; height: 8px; border-radius: 50%;
            background: var(--sm-sun); margin-right: 8px;
        }
    </style>
</head>

<body class="sm-flush">

<?php require_once __DIR__ . "/../includes/navigation.php"; ?>

<main class="sm-page">

    <div class="sm-page-head" style="justify-content:flex-end;margin-bottom:18px">

        <div class="sm-head-actions">
            <a class="sm-btn sm-btn-ghost" href="<?= e($calculatorUrl) ?>">
                <?= e(languageText("Solar calculator", "সোলার ক্যালকুলেটর")) ?>
            </a>
            <a class="sm-btn sm-btn-primary" href="<?= e($productsUrl) ?>">
                <?= e(languageText("Shop solar products", "সোলার পণ্য কিনুন")) ?>
            </a>
        </div>

    </div>

    <?php if ($databaseError): ?>
        <div class="sm-alert sm-alert-err" role="alert">
            <?= e(dashboardText(
                "dashboard_database_error",
                "Some dashboard statistics are temporarily unavailable. Please try again later.",
                "ড্যাশবোর্ডের কিছু পরিসংখ্যান সাময়িকভাবে পাওয়া যাচ্ছে না। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
            )) ?>
        </div>
    <?php endif; ?>

    <?php if ($cartCount > 0): ?>
        <section class="cust-callout">
            <div>
                <h2>
                    <?= e(languageText("You have items waiting in your cart", "আপনার কার্টে পণ্য অপেক্ষা করছে")) ?>
                    (<?= (int)$cartCount ?>)
                </h2>
                <p><?= e(languageText("Review your cart and check out when you are ready.", "কার্ট দেখে নিন এবং প্রস্তুত হলে চেকআউট করুন।")) ?></p>
            </div>
            <a class="sm-btn sm-btn-primary" href="<?= e($cartUrl) ?>">
                <?= e(languageText("Go to cart", "কার্টে যান")) ?>
            </a>
        </section>
    <?php endif; ?>

    <!-- Headline numbers -->
    <section class="sm-kpi-grid">

        <article class="sm-kpi sm-kpi-hero">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?= e(languageText("Total paid", "মোট পরিশোধিত")) ?></span>
                <span class="sm-kpi-icon"><?= solarmanNavIcon("payments") ?></span>
            </div>
            <div class="sm-kpi-value"><?= e(custDashMoney($totalPaid)) ?></div>
            <div class="sm-kpi-note">
                <?= e(custDashMoney($amountDue)) ?> <?= e(languageText("still due", "বকেয়া")) ?>
            </div>
        </article>

        <article class="sm-kpi sm-tone-sun">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?= e(dashboardText("total_orders", "Total Orders", "মোট অর্ডার")) ?></span>
                <span class="sm-kpi-icon"><?= solarmanNavIcon("orders") ?></span>
            </div>
            <div class="sm-kpi-value"><?= (int)$totalOrdersNumber ?></div>
            <div class="sm-kpi-note"><?= (int)$inFlightOrders ?> <?= e(languageText("in progress", "চলমান")) ?></div>
        </article>

        <article class="sm-kpi sm-tone-leaf">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?= e(dashboardText("completed_orders", "Completed Orders", "সম্পন্ন অর্ডার")) ?></span>
                <span class="sm-kpi-icon"><?= solarmanNavIcon("verify") ?></span>
            </div>
            <div class="sm-kpi-value"><?= dashboardNumber($stats["completed_orders"]) ?></div>
            <div class="sm-kpi-note"><?= dashboardNumber($stats["pending_orders"]) ?> <?= e(languageText("pending review", "পর্যালোচনাধীন")) ?></div>
        </article>

        <article class="sm-kpi sm-tone-violet">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?= e(languageText("Installations", "ইনস্টলেশন")) ?></span>
                <span class="sm-kpi-icon"><?= solarmanNavIcon("install") ?></span>
            </div>
            <div class="sm-kpi-value"><?= (int)$installationsTotal ?></div>
            <div class="sm-kpi-note">
                <?= (int)$installationsActive ?> <?= e(languageText("active", "চলমান")) ?> ·
                <?= (int)$installationsDone ?> <?= e(languageText("completed", "সম্পন্ন")) ?>
            </div>
        </article>

        <article class="sm-kpi sm-tone-sky">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?= e(languageText("Assessments", "মূল্যায়ন")) ?></span>
                <span class="sm-kpi-icon"><?= solarmanNavIcon("assess") ?></span>
            </div>
            <div class="sm-kpi-value"><?= (int)$assessmentsTotal ?></div>
            <div class="sm-kpi-note"><?= e(languageText("site visit requests", "সাইট পরিদর্শনের অনুরোধ")) ?></div>
        </article>

        <article class="sm-kpi sm-tone-rose">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?= e(languageText("Open complaints", "খোলা অভিযোগ")) ?></span>
                <span class="sm-kpi-icon"><?= solarmanNavIcon("alert") ?></span>
            </div>
            <div class="sm-kpi-value"><?= (int)$openComplaints ?></div>
            <div class="sm-kpi-note">
                <?= dashboardNumber($reviewStats["total_reviews"]) ?> <?= e(languageText("reviews written", "রিভিউ লেখা হয়েছে")) ?>
            </div>
        </article>

    </section>

    <!-- Journey -->
    <section class="sm-panel">

        <div class="sm-panel-head">
            <div>
                <h2><?= e(languageText("Your solar journey", "আপনার সোলার যাত্রা")) ?></h2>
                <p><?= e(languageText("From the first site visit to a finished installation.", "প্রথম সাইট পরিদর্শন থেকে ইনস্টলেশন সম্পন্ন পর্যন্ত।")) ?></p>
            </div>
        </div>

        <div class="cust-journey">
            <?php foreach ($journeyLabels as $stepIndex => $step): ?>
                <?php
                $stepClass = $journeyDone[$stepIndex]
                    ? "is-done"
                    : ($stepIndex === $journeyCurrent ? "is-current" : "");
                ?>
                <a class="cust-step <?= e($stepClass) ?>" href="<?= e($step[2]) ?>">
                    <span class="cust-mark"><?= $journeyDone[$stepIndex] ? "✓" : (int)($stepIndex + 1) ?></span>
                    <strong><?= e($step[0]) ?></strong>
                    <span class="cust-hint"><?= e($step[1]) ?></span>
                </a>
            <?php endforeach; ?>
        </div>

    </section>

    <!-- Orders + installation tracking -->
    <div class="sm-grid-2">

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?= e(languageText("Recent orders", "সাম্প্রতিক অর্ডার")) ?></h2>
                </div>

                <a class="sm-panel-link" href="<?= e($ordersUrl) ?>">
                    <?= e(languageText("View all", "সব দেখুন")) ?>
                </a>
            </div>

            <?php if (!empty($recentOrders)): ?>

                <div class="sm-table-wrap">
                    <table class="sm-table">
                        <thead>
                            <tr>
                                <th><?= e(languageText("Order", "অর্ডার")) ?></th>
                                <th><?= e(languageText("Product", "পণ্য")) ?></th>
                                <th class="sm-num"><?= e(languageText("Total", "মোট")) ?></th>
                                <th><?= e(languageText("Status", "অবস্থা")) ?></th>
                                <th><?= e(languageText("Payment", "পেমেন্ট")) ?></th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($recentOrders as $order): ?>
                                <tr>
                                    <td class="sm-strong">
                                        #<?= (int)$order["id"] ?>
                                        <span class="sm-sub"><?= e(date("d M Y", (int)strtotime((string)$order["created_at"]))) ?></span>
                                    </td>
                                    <td>
                                        <?= e($order["product_name"] !== null ? $order["product_name"] : languageText("Solar product", "সোলার পণ্য")) ?>
                                        <span class="sm-sub">× <?= (int)$order["quantity"] ?></span>
                                    </td>
                                    <td class="sm-num sm-strong"><?= e(custDashMoney($order["total_price"])) ?></td>
                                    <td>
                                        <span class="sm-badge <?= e(custDashBadge((string)$order["status"])) ?>">
                                            <?= e(custDashStatusLabel((string)$order["status"])) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="sm-badge <?= e(custDashBadge((string)$order["payment_status"])) ?>">
                                            <?= e(custDashStatusLabel((string)$order["payment_status"])) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php else: ?>

                <div class="sm-empty">
                    <strong><?= e(languageText("No orders yet", "এখনো কোনো অর্ডার নেই")) ?></strong>
                    <?= e(languageText("Browse solar panels, batteries and inverters to place your first order.", "সোলার প্যানেল, ব্যাটারি ও ইনভার্টার দেখে প্রথম অর্ডার করুন।")) ?>
                    <div style="margin-top:14px">
                        <a class="sm-btn sm-btn-primary sm-btn-sm" href="<?= e($productsUrl) ?>">
                            <?= e(languageText("Browse products", "পণ্য দেখুন")) ?>
                        </a>
                    </div>
                </div>

            <?php endif; ?>

        </section>

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?= e(languageText("Installation tracking", "ইনস্টলেশন ট্র্যাকিং")) ?></h2>
                </div>

                <a class="sm-panel-link" href="<?= e($ordersUrl) ?>">
                    <?= e(languageText("Open orders", "অর্ডার খুলুন")) ?>
                </a>
            </div>

            <?php if (!empty($myInstallations)): ?>

                <ul class="cust-job-list">
                    <?php foreach ($myInstallations as $job): ?>
                        <li class="cust-job">
                            <span class="sm-feed-ico sm-tone-leaf"><?= solarmanNavIcon("install") ?></span>
                            <div>
                                <strong><?= e(languageText("Order", "অর্ডার")) ?> #<?= (int)$job["order_id"] ?></strong>
                                <small>
                                    <?= !empty($job["technician_name"])
                                        ? e(languageText("Technician", "টেকনিশিয়ান")) . ": " . e($job["technician_name"])
                                        : e(languageText("Technician not assigned yet", "টেকনিশিয়ান এখনো নির্ধারিত হয়নি")) ?>
                                </small>
                            </div>
                            <span class="sm-badge <?= e(custDashBadge((string)$job["status"])) ?>">
                                <?= e(custDashStatusLabel((string)$job["status"])) ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>

            <?php else: ?>

                <div class="sm-empty">
                    <strong><?= e(languageText("No installations yet", "এখনো কোনো ইনস্টলেশন নেই")) ?></strong>
                    <?= e(languageText("Once an order is approved, your installation progress shows up here.", "অর্ডার অনুমোদিত হলে ইনস্টলেশনের অগ্রগতি এখানে দেখা যাবে।")) ?>
                </div>

            <?php endif; ?>

        </section>

    </div>

    <!-- Assessments + notifications -->
    <div class="sm-grid-eq">

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?= e(languageText("Site assessments", "সাইট মূল্যায়ন")) ?></h2>
                </div>

                <a class="sm-panel-link" href="<?= e($assessmentUrl) ?>">
                    <?= e(languageText("Request one", "অনুরোধ করুন")) ?>
                </a>
            </div>

            <?php if (!empty($myAssessments)): ?>

                <ul class="cust-job-list">
                    <?php foreach ($myAssessments as $assessment): ?>
                        <li class="cust-job">
                            <span class="sm-feed-ico sm-tone-sky"><?= solarmanNavIcon("assess") ?></span>
                            <div>
                                <strong><?= e(languageText("Request", "অনুরোধ")) ?> #<?= (int)$assessment["id"] ?></strong>
                                <small>
                                    <?= !empty($assessment["preferred_date"])
                                        ? e(languageText("Preferred date", "পছন্দের তারিখ")) . ": " . e(date("d M Y", (int)strtotime((string)$assessment["preferred_date"])))
                                        : e(custDashAgo((int)strtotime((string)$assessment["created_at"]))) ?>
                                </small>
                            </div>
                            <span class="sm-badge <?= e(custDashBadge((string)$assessment["status"])) ?>">
                                <?= e(custDashStatusLabel((string)$assessment["status"])) ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>

            <?php else: ?>

                <div class="sm-empty">
                    <strong><?= e(languageText("No assessment requests", "কোনো মূল্যায়নের অনুরোধ নেই")) ?></strong>
                    <?= e(dashboardText(
                        "assessment_description",
                        "Request a residential site inspection from a SolarMan technician.",
                        "SolarMan টেকনিশিয়ানের মাধ্যমে আপনার বাড়ির সাইট পরিদর্শনের অনুরোধ করুন।"
                    )) ?>
                </div>

            <?php endif; ?>

        </section>

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?= e(languageText("Latest notifications", "সর্বশেষ নোটিফিকেশন")) ?></h2>
                </div>

                <a class="sm-panel-link" href="<?= e(dashboardUrl("/SolarMan/notifications.php")) ?>">
                    <?= e(languageText("Open inbox", "ইনবক্স খুলুন")) ?>
                </a>
            </div>

            <?php if (!empty($myNotifications)): ?>

                <ul class="sm-notice-list">
                    <?php foreach ($myNotifications as $notice): ?>
                        <li class="<?= (int)$notice["is_read"] === 0 ? "is-unread" : "" ?>">
                            <strong><?= e($notice["title"]) ?></strong>
                            <span>
                                <?= e($notice["message"]) ?>
                                · <?= e(custDashAgo((int)strtotime((string)$notice["created_at"]))) ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>

            <?php else: ?>

                <div class="sm-empty">
                    <strong><?= e(languageText("You are all caught up", "আপনি সব দেখে ফেলেছেন")) ?></strong>
                    <?= e(languageText("Order, payment and installation updates will appear here.", "অর্ডার, পেমেন্ট ও ইনস্টলেশনের আপডেট এখানে দেখা যাবে।")) ?>
                </div>

            <?php endif; ?>

        </section>

    </div>

</main>

<footer class="sm-footer">
    © <?= date("Y") ?> SolarMan.
    <?= e(languageText("All Rights Reserved.", "সর্বস্বত্ব সংরক্ষিত।")) ?>
</footer>

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>

