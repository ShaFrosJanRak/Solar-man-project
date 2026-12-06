<?php
declare(strict_types=1);

// =========================================================
// SolarMan Admin Dashboard
// PHP 7.2.4 Compatible
// =========================================================

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/notifications.php";

// ---------------------------------------------------------
// Language and helpers
// ---------------------------------------------------------

$adminLang = (isset($lang) && $lang === "bn") ? "bn" : "en";

function solarAdminText(string $english, string $bangla): string
{
    return languageText($english, $bangla);
}

function solarAdminEscape($value): string
{
    return htmlspecialchars(
        (string)($value === null ? "" : $value),
        ENT_QUOTES | ENT_SUBSTITUTE,
        "UTF-8"
    );
}

function solarAdminUrl(string $path, string $language): string
{
    $separator = strpos($path, "?") !== false ? "&" : "?";

    return $path . $separator . "lang=" . rawurlencode($language);
}

function solarAdminCategory(string $category): string
{
    switch ($category) {
        case "Solar Panel":
            return solarAdminText("Solar Panel", "সোলার প্যানেল");

        case "Battery":
            return solarAdminText("Battery", "ব্যাটারি");

        case "Inverter":
            return solarAdminText("Inverter", "ইনভার্টার");

        case "Other":
            return solarAdminText("Other", "অন্যান্য");

        default:
            return $category;
    }
}

// ---------------------------------------------------------
// Admin information
// ---------------------------------------------------------

$adminName = isset($_SESSION["full_name"])
    ? (string)$_SESSION["full_name"]
    : "Admin";

// ---------------------------------------------------------
// Database-backed inventory information
// ---------------------------------------------------------

$totalProducts = 0;
$lowStockCount = 0;
$outOfStockCount = 0;
$stockAlerts = [];
$inventoryError = false;

try {
    $stmt = $pdo->query("
        SELECT COUNT(*)
        FROM products
        WHERE status = 'active'
    ");

    $totalProducts = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("
        SELECT COUNT(*)
        FROM products
        WHERE status = 'active'
          AND stock_quantity > 0
          AND stock_quantity <= low_stock_threshold
    ");

    $lowStockCount = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("
        SELECT COUNT(*)
        FROM products
        WHERE status = 'active'
          AND stock_quantity = 0
    ");

    $outOfStockCount = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("
        SELECT
            id,
            name,
            category,
            stock_quantity,
            low_stock_threshold
        FROM products
        WHERE status = 'active'
          AND stock_quantity <= low_stock_threshold
        ORDER BY stock_quantity ASC, name ASC
    ");

    $stockAlerts = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {
    error_log(
        "[SolarMan Admin Dashboard] " . $exception->getMessage()
    );

    $inventoryError = true;
}

// ---------------------------------------------------------
// Professional colored SVG icons
// ---------------------------------------------------------

function solarAdminIcon(string $name): string
{
    $icons = [
        "users" => '<circle cx="9" cy="8" r="3"/>
            <path d="M3 20v-1a6 6 0 0 1 12 0v1"/>
            <path d="M16 5.5a3 3 0 0 1 0 5.8"/>
            <path d="M18 14a5 5 0 0 1 3 5v1"/>',

        "technician" => '<path d="M14.5 6.5a5 5 0 0 0-6.9 6.9L3 18v3h3l4.6-4.6a5 5 0 0 0 6.9-6.9L14 13l-3-3z"/>',

        "products" => '<path d="m12 3 9 5-9 5-9-5z"/>
            <path d="M3 8v9l9 5 9-5V8"/>
            <path d="M12 13v9"/>',

        "orders" => '<path d="M4 4h16v16H4z"/>
            <path d="M8 9h8M8 13h8M8 17h5"/>',

        "installation" => '<path d="m3 11 9-8 9 8"/>
            <path d="M5 10v10h14V10"/>
            <path d="M9 20v-6h6v6"/>
            <path d="m9 9 2 2 4-4"/>',

        "payments" => '<rect x="3" y="5" width="18" height="14" rx="2"/>
            <path d="M3 10h18"/>
            <path d="M7 15h4"/>',

        "verification" => '<circle cx="12" cy="12" r="9"/>
            <path d="m8 12 2.5 2.5L16 9"/>',

        "reports" => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',

        "reviews" => '<path d="m12 3 2.7 5.5 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z"/>',

        "complaints" => '<path d="M12 3 2.8 20h18.4z"/>
            <path d="M12 9v5M12 17h.01"/>',

        "inventory" => '<path d="M4 7h16v14H4z"/>
            <path d="M8 7V4h8v3M8 12h8"/>',

        "alert" => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
            <path d="M10 21h4"/>'
    ];

    $content = isset($icons[$name])
        ? $icons[$name]
        : $icons["products"];

    return '<svg class="admin-svg" viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="1.8"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true">' . $content . '</svg>';
}

// ---------------------------------------------------------
// Management cards
// ---------------------------------------------------------

$adminCards = [
    [
        "icon" => "users",
        "color" => "green",
        "title" => ["User Management", "ব্যবহারকারী ব্যবস্থাপনা"],
        "description" => [
            "Manage registered users and account status.",
            "নিবন্ধিত ব্যবহারকারী এবং অ্যাকাউন্টের অবস্থা পরিচালনা করুন।"
        ],
        "url" => "/SolarMan/admin/admin_users.php",
        "button" => ["Manage Users", "ব্যবহারকারী পরিচালনা"]
    ],
    [
        "icon" => "technician",
        "color" => "blue",
        "title" => ["Technician Management", "টেকনিশিয়ান ব্যবস্থাপনা"],
        "description" => [
            "Manage technician accounts and permissions.",
            "টেকনিশিয়ানদের অ্যাকাউন্ট এবং অনুমতি পরিচালনা করুন।"
        ],
        "url" => "/SolarMan/admin/manage_technicians.php",
        "button" => ["Manage Technicians", "টেকনিশিয়ান পরিচালনা"]
    ],
    [
        "icon" => "products",
        "color" => "orange",
        "title" => ["Solar Products", "সোলার পণ্য"],
        "description" => [
            "Manage products, product information and stock.",
            "পণ্য, পণ্যের তথ্য এবং স্টক পরিচালনা করুন।"
        ],
        "url" => "/SolarMan/admin/manage_products.php",
        "button" => ["Manage Products", "পণ্য পরিচালনা"]
    ],
    [
        "icon" => "orders",
        "color" => "purple",
        "title" => ["Orders & Requests", "অর্ডার ও অনুরোধ"],
        "description" => [
            "Monitor customer orders and assessment requests.",
            "গ্রাহকের অর্ডার এবং মূল্যায়নের অনুরোধ পর্যবেক্ষণ করুন।"
        ],
        "url" => "/SolarMan/admin/manage_orders.php",
        "button" => ["Manage Orders", "অর্ডার পরিচালনা"],
        "secondary_url" => "/SolarMan/admin/manage_assessments.php",
        "secondary" => ["Assessment Requests", "মূল্যায়নের অনুরোধ"]
    ],
    [
        "icon" => "installation",
        "color" => "teal",
        "title" => ["Installations", "ইনস্টলেশন"],
        "description" => [
            "Manage installation jobs and assign technicians.",
            "ইনস্টলেশনের কাজ পরিচালনা করুন এবং টেকনিশিয়ান নিয়োগ করুন।"
        ],
        "url" => "/SolarMan/admin/manage_installations.php",
        "button" => ["Manage Installations", "ইনস্টলেশন পরিচালনা"]
    ],
    [
        "icon" => "payments",
        "color" => "purple",
        "title" => ["Technician Payments", "টেকনিশিয়ান পেমেন্ট"],
        "description" => [
            "Manage technician commissions, payouts and payment history.",
            "টেকনিশিয়ান কমিশন, পেআউট এবং পেমেন্টের ইতিহাস পরিচালনা করুন।"
        ],
        "url" => "/SolarMan/admin/technician_payments.php",
        "button" => ["Manage Technician Payments", "টেকনিশিয়ান পেমেন্ট পরিচালনা"]
    ],
    [
        "icon" => "payments",
        "color" => "blue",
        "title" => ["Payment Management", "পেমেন্ট ব্যবস্থাপনা"],
        "description" => [
            "Monitor customer payments and manage payment settings.",
            "গ্রাহকের পেমেন্ট এবং পেমেন্ট সেটিংস পরিচালনা করুন।"
        ],
        "url" => "/SolarMan/admin/manage_payments.php",
        "button" => ["Manage Payments", "পেমেন্ট পরিচালনা"],
        "secondary_url" => "/SolarMan/admin/payment_settings.php",
        "secondary" => ["Payment Settings", "পেমেন্ট সেটিংস"]
    ],
    [
        "icon" => "verification",
        "color" => "green",
        "title" => ["Payment Verification", "পেমেন্ট যাচাইকরণ"],
        "description" => [
            "Review submitted bKash, Nagad and Rocket transactions.",
            "জমা দেওয়া বিকাশ, নগদ এবং রকেট লেনদেন যাচাই করুন।"
        ],
        "url" => "/SolarMan/admin/payment_verification.php",
        "button" => ["Verify Payments", "পেমেন্ট যাচাই করুন"]
    ],
    [
        "icon" => "reports",
        "color" => "teal",
        "title" => ["Sales & Reports", "বিক্রয় ও প্রতিবেদন"],
        "description" => [
            "View sales revenue, payment summaries and monthly reports.",
            "বিক্রয় আয়, পেমেন্টের সারসংক্ষেপ এবং মাসিক প্রতিবেদন দেখুন।"
        ],
        "url" => "/SolarMan/admin/admin_reports.php",
        "button" => ["View Reports", "প্রতিবেদন দেখুন"]
    ],
    [
        "icon" => "reviews",
        "color" => "orange",
        "title" => ["Product Reviews", "পণ্যের রিভিউ"],
        "description" => [
            "Review customer ratings and approve or reject reviews.",
            "গ্রাহকের রেটিং পর্যালোচনা এবং রিভিউ অনুমোদন বা বাতিল করুন।"
        ],
        "url" => "/SolarMan/admin/manage_reviews.php",
        "button" => ["Manage Reviews", "রিভিউ পরিচালনা"]
    ],
    [
        "icon" => "complaints",
        "color" => "red",
        "title" => ["Customer Complaints", "গ্রাহকের অভিযোগ"],
        "description" => [
            "Review complaints, update statuses and provide admin responses.",
            "অভিযোগ পর্যালোচনা করুন, অবস্থা আপডেট করুন এবং অ্যাডমিনের উত্তর দিন।"
        ],
        "url" => "/SolarMan/admin/manage_complaints.php",
        "button" => ["Manage Complaints", "অভিযোগ পরিচালনা"]
    ]
];

// ---------------------------------------------------------
// Dashboard statistics
// Every query is isolated, so one failing query never breaks
// the whole dashboard.
// ---------------------------------------------------------

function solarAdminScalar(PDO $pdo, string $sql, array $params = [])
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();

        return ($value === false || $value === null) ? 0 : $value;
    } catch (Throwable $exception) {
        error_log("[SolarMan Admin Dashboard] " . $exception->getMessage());

        return 0;
    }
}

function solarAdminRows(PDO $pdo, string $sql, array $params = []): array
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        error_log("[SolarMan Admin Dashboard] " . $exception->getMessage());

        return [];
    }
}

function solarAdminMoney($amount): string
{
    return "৳" . number_format((float)$amount, 0);
}

function solarAdminShortMoney($amount): string
{
    $amount = (float)$amount;

    if ($amount >= 10000000) {
        return "৳" . round($amount / 10000000, 1) . solarAdminText("Cr", "কোটি");
    }

    if ($amount >= 100000) {
        return "৳" . round($amount / 100000, 1) . solarAdminText("L", "লা");
    }

    if ($amount >= 1000) {
        return "৳" . round($amount / 1000, 1) . "k";
    }

    return "৳" . number_format($amount, 0);
}

function solarAdminStatusLabel(string $status): string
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
        "Cancelled" => "বাতিল",
        "Under Review" => "পর্যালোচনাধীন",
        "Resolved" => "সমাধানকৃত"
    ];

    return isset($map[$status])
        ? solarAdminText($status, $map[$status])
        : $status;
}

function solarAdminBadgeClass(string $status): string
{
    switch ($status) {
        case "Completed":
        case "Paid":
        case "Resolved":
            return "sm-badge-leaf";
        case "Approved":
        case "Assigned":
            return "sm-badge-sky";
        case "Processing":
        case "In Progress":
        case "Under Review":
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

function solarAdminAgo(int $timestamp): string
{
    if ($timestamp <= 0) {
        return "";
    }

    $difference = time() - $timestamp;

    if ($difference < 60) {
        return solarAdminText("Just now", "এইমাত্র");
    }

    if ($difference < 3600) {
        $minutes = (int)floor($difference / 60);

        return $minutes . solarAdminText(" min ago", " মিনিট আগে");
    }

    if ($difference < 86400) {
        $hours = (int)floor($difference / 3600);

        return $hours . solarAdminText(" h ago", " ঘণ্টা আগে");
    }

    return date("d M", $timestamp);
}

// ---- Users --------------------------------------------------------------

$totalCustomers = (int)solarAdminScalar($pdo, "SELECT COUNT(*) FROM users WHERE role = 'user'");
$totalTechnicians = (int)solarAdminScalar($pdo, "SELECT COUNT(*) FROM users WHERE role = 'technician'");
$blockedAccounts = (int)solarAdminScalar($pdo, "SELECT COUNT(*) FROM users WHERE status = 'blocked'");

// ---- Orders and money ----------------------------------------------------

$totalOrders = (int)solarAdminScalar($pdo, "SELECT COUNT(*) FROM orders");

$orderCounts = [
    "Pending" => 0,
    "Approved" => 0,
    "Processing" => 0,
    "Completed" => 0,
    "Rejected" => 0
];

foreach (solarAdminRows($pdo, "SELECT status, COUNT(*) AS total FROM orders GROUP BY status") as $row) {
    if (isset($orderCounts[$row["status"]])) {
        $orderCounts[$row["status"]] = (int)$row["total"];
    }
}

$revenuePaid = (float)solarAdminScalar(
    $pdo,
    "SELECT COALESCE(SUM(total_price), 0) FROM orders
     WHERE status <> 'Rejected' AND payment_status = 'Paid'"
);

$revenuePending = (float)solarAdminScalar(
    $pdo,
    "SELECT COALESCE(SUM(total_price), 0) FROM orders
     WHERE status <> 'Rejected' AND payment_status = 'Pending'"
);

$paymentChecksWaiting = (int)solarAdminScalar(
    $pdo,
    "SELECT COUNT(*) FROM payment_submissions WHERE payment_status = 'Pending'"
);

// ---- Installations -------------------------------------------------------

$installCounts = [
    "Pending" => 0,
    "Assigned" => 0,
    "In Progress" => 0,
    "On Hold" => 0,
    "Completed" => 0,
    "Cancelled" => 0
];

foreach (solarAdminRows($pdo, "SELECT status, COUNT(*) AS total FROM installations GROUP BY status") as $row) {
    if (isset($installCounts[$row["status"]])) {
        $installCounts[$row["status"]] = (int)$row["total"];
    }
}

$installTotal = array_sum($installCounts);
$installActive = $installCounts["Assigned"] + $installCounts["In Progress"];

// ---- Complaints and reviews ---------------------------------------------

$openComplaints = (int)solarAdminScalar(
    $pdo,
    "SELECT COUNT(*) FROM complaints WHERE status IN ('Pending', 'Under Review')"
);

$pendingProductReviews = (int)solarAdminScalar(
    $pdo,
    "SELECT COUNT(*) FROM product_reviews WHERE status = 'Pending'"
);

$pendingTechnicianReviews = (int)solarAdminScalar(
    $pdo,
    "SELECT COUNT(*) FROM technician_reviews WHERE status = 'Pending'"
);

$pendingReviews = $pendingProductReviews + $pendingTechnicianReviews;

$pendingAssessments = (int)solarAdminScalar(
    $pdo,
    "SELECT COUNT(*) FROM assessment_requests WHERE status = 'Pending'"
);

// ---- Technician commission ----------------------------------------------

$commission = [
    "Pending" => 0.0,
    "Approved" => 0.0,
    "Paid" => 0.0
];

$commissionRows = solarAdminRows(
    $pdo,
    "SELECT payment_status,
            COALESCE(SUM(COALESCE(corrected_earning_amount, earning_amount)), 0) AS amount
     FROM technician_payments
     GROUP BY payment_status"
);

foreach ($commissionRows as $row) {
    if (isset($commission[$row["payment_status"]])) {
        $commission[$row["payment_status"]] = (float)$row["amount"];
    }
}

$commissionTotal = array_sum($commission);
$commissionOutstanding = $commission["Pending"] + $commission["Approved"];

// ---- Monthly sales (last 6 months) ---------------------------------------

$monthlyRaw = [];

$monthlyRows = solarAdminRows(
    $pdo,
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS month_key,
            COALESCE(SUM(total_price), 0) AS sales
     FROM orders
     WHERE status <> 'Rejected'
       AND created_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 5 MONTH)
     GROUP BY DATE_FORMAT(created_at, '%Y-%m')"
);

foreach ($monthlyRows as $row) {
    $monthlyRaw[$row["month_key"]] = (float)$row["sales"];
}

$banglaMonths = [
    1 => "জানু", 2 => "ফেব্রু", 3 => "মার্চ", 4 => "এপ্রিল", 5 => "মে", 6 => "জুন",
    7 => "জুলাই", 8 => "আগস্ট", 9 => "সেপ্টে", 10 => "অক্টো", 11 => "নভে", 12 => "ডিসে"
];

$monthlySeries = [];
$monthlyMax = 0.0;

for ($i = 5; $i >= 0; $i--) {
    $stamp = strtotime("first day of -" . $i . " month");
    $key = date("Y-m", $stamp);
    $value = isset($monthlyRaw[$key]) ? $monthlyRaw[$key] : 0.0;

    $monthlySeries[] = [
        "label" => $adminLang === "bn"
            ? $banglaMonths[(int)date("n", $stamp)]
            : date("M", $stamp),
        "value" => $value
    ];

    if ($value > $monthlyMax) {
        $monthlyMax = $value;
    }
}

// ---- Recent orders -------------------------------------------------------

$recentOrders = solarAdminRows(
    $pdo,
    "SELECT id, customer_name, total_price, status, payment_status, created_at
     FROM orders
     ORDER BY created_at DESC, id DESC
     LIMIT 6"
);

// ---- Activity feed -------------------------------------------------------

$activity = [];

foreach (solarAdminRows($pdo, "SELECT id, customer_name, total_price, status, created_at FROM orders ORDER BY created_at DESC LIMIT 5") as $row) {
    $activity[] = [
        "icon" => "orders",
        "tone" => "sky",
        "title" => solarAdminText("Order", "অর্ডার") . " #" . (int)$row["id"],
        "text" => $row["customer_name"] . " · " . solarAdminMoney($row["total_price"]) . " · " . solarAdminStatusLabel((string)$row["status"]),
        "time" => (int)strtotime((string)$row["created_at"])
    ];
}

foreach (solarAdminRows($pdo, "SELECT id, customer_name, status, created_at FROM installations ORDER BY created_at DESC LIMIT 5") as $row) {
    $activity[] = [
        "icon" => "installation",
        "tone" => "leaf",
        "title" => solarAdminText("Installation", "ইনস্টলেশন") . " #" . (int)$row["id"],
        "text" => $row["customer_name"] . " · " . solarAdminStatusLabel((string)$row["status"]),
        "time" => (int)strtotime((string)$row["created_at"])
    ];
}

foreach (solarAdminRows($pdo, "SELECT complaint_id, subject, status, created_at FROM complaints ORDER BY created_at DESC LIMIT 5") as $row) {
    $activity[] = [
        "icon" => "complaints",
        "tone" => "rose",
        "title" => solarAdminText("Complaint", "অভিযোগ") . " #" . (int)$row["complaint_id"],
        "text" => $row["subject"] . " · " . solarAdminStatusLabel((string)$row["status"]),
        "time" => (int)strtotime((string)$row["created_at"])
    ];
}

foreach (solarAdminRows($pdo, "SELECT id, order_id, amount, payment_status, submitted_at FROM payment_submissions ORDER BY submitted_at DESC LIMIT 5") as $row) {
    $activity[] = [
        "icon" => "payments",
        "tone" => "sun",
        "title" => solarAdminText("Payment for order", "অর্ডারের পেমেন্ট") . " #" . (int)$row["order_id"],
        "text" => solarAdminMoney($row["amount"]) . " · " . solarAdminStatusLabel((string)$row["payment_status"]),
        "time" => (int)strtotime((string)$row["submitted_at"])
    ];
}

usort($activity, function ($first, $second) {
    return $second["time"] <=> $first["time"];
});

$activity = array_slice($activity, 0, 8);

// ---- Notifications for this admin ---------------------------------------

$adminNotifications = solarAdminRows(
    $pdo,
    "SELECT title, message, is_read, created_at
     FROM notifications
     WHERE user_id = ?
     ORDER BY created_at DESC
     LIMIT 5",
    [(int)currentUserId()]
);

// ---- Donut helper --------------------------------------------------------

function solarAdminDonut(array $segments, int $total): string
{
    $radius = 54;
    $circumference = 2 * M_PI * $radius;

    $svg = '<svg class="sm-donut" viewBox="0 0 140 140" role="img">';
    $svg .= '<circle cx="70" cy="70" r="' . $radius . '" fill="none" stroke="#edf1f7" stroke-width="18"/>';

    if ($total > 0) {
        $offset = 0.0;

        foreach ($segments as $segment) {
            if ($segment["value"] <= 0) {
                continue;
            }

            $length = ($segment["value"] / $total) * $circumference;

            $svg .= '<circle cx="70" cy="70" r="' . $radius . '" fill="none"'
                . ' stroke="' . $segment["color"] . '" stroke-width="18"'
                . ' stroke-dasharray="' . round($length, 2) . ' ' . round($circumference - $length, 2) . '"'
                . ' stroke-dashoffset="' . round(-$offset, 2) . '"'
                . ' transform="rotate(-90 70 70)"/>';

            $offset += $length;
        }
    }

    $svg .= '<text x="70" y="68" text-anchor="middle" font-size="26" font-weight="800" fill="#12213a">' . (int)$total . '</text>';
    $svg .= '<text x="70" y="86" text-anchor="middle" font-size="11" font-weight="600" fill="#5a6a82">'
        . htmlspecialchars(solarAdminText("total", "মোট"), ENT_QUOTES, "UTF-8") . '</text>';
    $svg .= '</svg>';

    return $svg;
}

$orderSegments = [
    ["label" => solarAdminStatusLabel("Pending"), "value" => $orderCounts["Pending"], "color" => "#f5a300"],
    ["label" => solarAdminStatusLabel("Approved"), "value" => $orderCounts["Approved"], "color" => "#2f6fde"],
    ["label" => solarAdminStatusLabel("Processing"), "value" => $orderCounts["Processing"], "color" => "#6a4fd6"],
    ["label" => solarAdminStatusLabel("Completed"), "value" => $orderCounts["Completed"], "color" => "#1e8e4e"],
    ["label" => solarAdminStatusLabel("Rejected"), "value" => $orderCounts["Rejected"], "color" => "#d6453d"]
];

$installBars = [
    ["Pending", "sm-fill-sun"],
    ["Assigned", "sm-fill-sky"],
    ["In Progress", "sm-fill-violet"],
    ["On Hold", "sm-fill-ink"],
    ["Completed", "sm-fill-leaf"],
    ["Cancelled", "sm-fill-rose"]
];

$commissionPaidShare = $commissionTotal > 0
    ? (int)round(($commission["Paid"] / $commissionTotal) * 100)
    : 0;

$toneMap = [
    "green" => "leaf",
    "blue" => "sky",
    "orange" => "sun",
    "red" => "rose",
    "teal" => "leaf",
    "purple" => "violet"
];

$adminInitialHour = (int)date("G");

if ($adminInitialHour < 12) {
    $greetingText = solarAdminText("Good morning", "শুভ সকাল");
} elseif ($adminInitialHour < 17) {
    $greetingText = solarAdminText("Good afternoon", "শুভ অপরাহ্ন");
} else {
    $greetingText = solarAdminText("Good evening", "শুভ সন্ধ্যা");
}

?>
<!DOCTYPE html>
<html lang="<?php echo solarAdminEscape($adminLang); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="SolarMan Admin Dashboard">

    <title>
        <?php echo solarAdminEscape(
            solarAdminText("Admin Dashboard", "অ্যাডমিন ড্যাশবোর্ড")
        ); ?> | SolarMan
    </title>

    <link rel="icon" href="/SolarMan/assets/images/solarman-logo.png">
    <link rel="stylesheet" href="/SolarMan/assets/css/solarman-ui.css?v=2">

    <style>
        .admin-svg { width: 21px; height: 21px; display: block; }
        .sm-kpi-icon .admin-svg { width: 21px; height: 21px; }
        .sm-quick .admin-svg { width: 21px; height: 21px; }
        .sm-quick-links { display: flex; gap: 12px; margin-top: 8px; flex-wrap: wrap; }
        .sm-quick-links em { font-style: normal; font-size: 12.5px; font-weight: 700; color: var(--sm-sky); }
        .sm-attention { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; padding: 18px 22px 22px; }
        .sm-attention a {
            display: flex; align-items: center; gap: 12px; padding: 13px 14px;
            border-radius: 12px; border: 1px solid var(--sm-line); background: #fafbfd;
            text-decoration: none !important;
        }
        .sm-attention a:hover { border-color: var(--sm-sun); background: #fff; }
        .sm-attention b { font-size: 22px; font-weight: 800; color: var(--sm-ink); min-width: 34px; }
        .sm-attention span { font-size: 13px; font-weight: 600; color: var(--sm-muted); line-height: 1.3; }
        .sm-attention a.is-hot b { color: var(--sm-rose); }
        .sm-commission-total { font-size: 30px; font-weight: 800; color: var(--sm-ink); letter-spacing: -.02em; }
        .sm-commission-sub { font-size: 13px; color: var(--sm-muted); margin-bottom: 16px; }
        .sm-mini-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-top: 18px; }
        .sm-mini { padding: 12px; border-radius: 11px; background: var(--sm-canvas); }
        .sm-mini small { display: block; font-size: 12px; color: var(--sm-muted); font-weight: 600; }
        .sm-mini strong { display: block; margin-top: 3px; font-size: 15px; color: var(--sm-ink); }
        .sm-notice-list { list-style: none; margin: 0; padding: 6px 22px 16px; }
        .sm-notice-list li { padding: 12px 0; border-bottom: 1px solid var(--sm-line); }
        .sm-notice-list li:last-child { border-bottom: 0; }
        .sm-notice-list strong { display: block; font-size: 14px; color: var(--sm-ink); }
        .sm-notice-list span { font-size: 12.5px; color: var(--sm-muted); }
        .sm-notice-list .is-unread strong::before {
            content: ""; display: inline-block; width: 8px; height: 8px; border-radius: 50%;
            background: var(--sm-sun); margin-right: 8px;
        }
        .sm-stock-ok { padding: 22px; text-align: center; color: var(--sm-leaf-deep); font-weight: 600; }
    </style>
</head>

<body class="sm-flush">

<?php require_once __DIR__ . "/../includes/navigation.php"; ?>

<main class="sm-page">

    <!-- Page header -->
    <div class="sm-page-head" style="justify-content:flex-end;margin-bottom:18px">

        <div class="sm-head-actions">
            <a class="sm-btn sm-btn-ghost" href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/admin_reports.php", $adminLang)); ?>">
                <?php echo solarAdminEscape(solarAdminText("View reports", "প্রতিবেদন দেখুন")); ?>
            </a>

            <a class="sm-btn sm-btn-primary" href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/add_product.php", $adminLang)); ?>">
                + <?php echo solarAdminEscape(solarAdminText("Add product", "পণ্য যোগ করুন")); ?>
            </a>
        </div>

    </div>

    <!-- Headline numbers -->
    <section class="sm-kpi-grid" aria-label="<?php echo solarAdminEscape(solarAdminText("Key numbers", "মূল সংখ্যা")); ?>">

        <article class="sm-kpi sm-kpi-hero">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?php echo solarAdminEscape(solarAdminText("Revenue collected", "সংগৃহীত আয়")); ?></span>
                <span class="sm-kpi-icon"><?php echo solarAdminIcon("payments"); ?></span>
            </div>
            <div class="sm-kpi-value"><?php echo solarAdminEscape(solarAdminMoney($revenuePaid)); ?></div>
            <div class="sm-kpi-note">
                <?php echo solarAdminEscape(solarAdminMoney($revenuePending)); ?>
                <?php echo solarAdminEscape(solarAdminText("still waiting for payment", "পেমেন্টের অপেক্ষায়")); ?>
            </div>
        </article>

        <article class="sm-kpi sm-tone-sky">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?php echo solarAdminEscape(solarAdminText("Customers", "গ্রাহক")); ?></span>
                <span class="sm-kpi-icon"><?php echo solarAdminIcon("users"); ?></span>
            </div>
            <div class="sm-kpi-value"><?php echo number_format($totalCustomers); ?></div>
            <div class="sm-kpi-note">
                <?php echo number_format($blockedAccounts); ?>
                <?php echo solarAdminEscape(solarAdminText("blocked accounts", "ব্লক করা অ্যাকাউন্ট")); ?>
            </div>
        </article>

        <article class="sm-kpi sm-tone-violet">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?php echo solarAdminEscape(solarAdminText("Technicians", "টেকনিশিয়ান")); ?></span>
                <span class="sm-kpi-icon"><?php echo solarAdminIcon("technician"); ?></span>
            </div>
            <div class="sm-kpi-value"><?php echo number_format($totalTechnicians); ?></div>
            <div class="sm-kpi-note">
                <?php echo number_format($installActive); ?>
                <?php echo solarAdminEscape(solarAdminText("jobs in the field", "কাজ চলমান")); ?>
            </div>
        </article>

        <article class="sm-kpi sm-tone-sun">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?php echo solarAdminEscape(solarAdminText("Orders", "অর্ডার")); ?></span>
                <span class="sm-kpi-icon"><?php echo solarAdminIcon("orders"); ?></span>
            </div>
            <div class="sm-kpi-value"><?php echo number_format($totalOrders); ?></div>
            <div class="sm-kpi-note">
                <?php echo number_format($orderCounts["Pending"]); ?>
                <?php echo solarAdminEscape(solarAdminText("waiting for review", "পর্যালোচনার অপেক্ষায়")); ?>
            </div>
        </article>

        <article class="sm-kpi sm-tone-leaf">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?php echo solarAdminEscape(solarAdminText("Installations", "ইনস্টলেশন")); ?></span>
                <span class="sm-kpi-icon"><?php echo solarAdminIcon("installation"); ?></span>
            </div>
            <div class="sm-kpi-value"><?php echo number_format($installTotal); ?></div>
            <div class="sm-kpi-note">
                <?php echo number_format($installCounts["Completed"]); ?>
                <?php echo solarAdminEscape(solarAdminText("completed", "সম্পন্ন")); ?>
            </div>
        </article>

        <article class="sm-kpi sm-tone-ink">
            <div class="sm-kpi-top">
                <span class="sm-kpi-label"><?php echo solarAdminEscape(solarAdminText("Active products", "সক্রিয় পণ্য")); ?></span>
                <span class="sm-kpi-icon"><?php echo solarAdminIcon("products"); ?></span>
            </div>
            <div class="sm-kpi-value"><?php echo number_format($totalProducts); ?></div>
            <div class="sm-kpi-note">
                <?php echo number_format($lowStockCount + $outOfStockCount); ?>
                <?php echo solarAdminEscape(solarAdminText("need restocking", "পুনরায় স্টক প্রয়োজন")); ?>
            </div>
        </article>

    </section>

    <!-- Needs attention -->
    <section class="sm-panel">

        <div class="sm-panel-head">
            <div>
                <h2><?php echo solarAdminEscape(solarAdminText("Needs your attention", "আপনার মনোযোগ প্রয়োজন")); ?></h2>
                <p><?php echo solarAdminEscape(solarAdminText("Open items that are waiting for an administrator.", "অ্যাডমিনের জন্য অপেক্ষমাণ কাজ।")); ?></p>
            </div>
        </div>

        <div class="sm-attention">

            <a href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/payment_verification.php", $adminLang)); ?>"
               class="<?php echo $paymentChecksWaiting > 0 ? "is-hot" : ""; ?>">
                <b><?php echo number_format($paymentChecksWaiting); ?></b>
                <span><?php echo solarAdminEscape(solarAdminText("Payments to verify", "যাচাইয়ের অপেক্ষায় পেমেন্ট")); ?></span>
            </a>

            <a href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/manage_orders.php", $adminLang)); ?>">
                <b><?php echo number_format($orderCounts["Pending"]); ?></b>
                <span><?php echo solarAdminEscape(solarAdminText("Orders to review", "পর্যালোচনার অপেক্ষায় অর্ডার")); ?></span>
            </a>

            <a href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/manage_assessments.php", $adminLang)); ?>">
                <b><?php echo number_format($pendingAssessments); ?></b>
                <span><?php echo solarAdminEscape(solarAdminText("Assessment requests", "মূল্যায়নের অনুরোধ")); ?></span>
            </a>

            <a href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/manage_installations.php", $adminLang)); ?>">
                <b><?php echo number_format($installCounts["Pending"]); ?></b>
                <span><?php echo solarAdminEscape(solarAdminText("Installations without a technician", "টেকনিশিয়ান ছাড়া ইনস্টলেশন")); ?></span>
            </a>

            <a href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/manage_complaints.php", $adminLang)); ?>"
               class="<?php echo $openComplaints > 0 ? "is-hot" : ""; ?>">
                <b><?php echo number_format($openComplaints); ?></b>
                <span><?php echo solarAdminEscape(solarAdminText("Open complaints", "খোলা অভিযোগ")); ?></span>
            </a>

            <a href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/manage_reviews.php", $adminLang)); ?>">
                <b><?php echo number_format($pendingReviews); ?></b>
                <span><?php echo solarAdminEscape(solarAdminText("Reviews to approve", "অনুমোদনের অপেক্ষায় রিভিউ")); ?></span>
            </a>

        </div>

    </section>

    <!-- Sales chart + orders split -->
    <div class="sm-grid-2">

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?php echo solarAdminEscape(solarAdminText("Sales, last 6 months", "বিক্রয়, শেষ ৬ মাস")); ?></h2>
                    <p><?php echo solarAdminEscape(solarAdminText("Value of all orders that were not rejected.", "বাতিল নয় এমন সকল অর্ডারের মূল্য।")); ?></p>
                </div>

                <a class="sm-panel-link" href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/admin_reports.php", $adminLang)); ?>">
                    <?php echo solarAdminEscape(solarAdminText("Full report", "পূর্ণ প্রতিবেদন")); ?>
                </a>
            </div>

            <div class="sm-panel-body">
                <div class="sm-bars">
                    <?php foreach ($monthlySeries as $index => $month): ?>
                        <?php
                        $barHeight = $monthlyMax > 0
                            ? max(2, (int)round(($month["value"] / $monthlyMax) * 76))
                            : 2;
                        ?>
                        <div class="sm-bar-col">
                            <div class="sm-bar-val"><?php echo solarAdminEscape(solarAdminShortMoney($month["value"])); ?></div>
                            <div class="sm-bar <?php echo $index === count($monthlySeries) - 1 ? "is-latest" : ""; ?>"
                                 style="height: <?php echo $barHeight; ?>%"></div>
                            <div class="sm-bar-lbl"><?php echo solarAdminEscape($month["label"]); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

        </section>

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?php echo solarAdminEscape(solarAdminText("Orders by status", "অবস্থা অনুযায়ী অর্ডার")); ?></h2>
                    <p><?php echo solarAdminEscape(solarAdminText("Where every order stands right now.", "প্রতিটি অর্ডার এখন কোথায় আছে।")); ?></p>
                </div>
            </div>

            <div class="sm-panel-body">
                <div class="sm-donut-wrap">
                    <?php echo solarAdminDonut($orderSegments, $totalOrders); ?>

                    <ul class="sm-legend">
                        <?php foreach ($orderSegments as $segment): ?>
                            <li>
                                <i style="background: <?php echo solarAdminEscape($segment["color"]); ?>"></i>
                                <?php echo solarAdminEscape($segment["label"]); ?>
                                <b><?php echo number_format((int)$segment["value"]); ?></b>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>

        </section>

    </div>

    <!-- Installation monitoring + commission -->
    <div class="sm-grid-eq">

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?php echo solarAdminEscape(solarAdminText("Installation monitoring", "ইনস্টলেশন পর্যবেক্ষণ")); ?></h2>
                    <p><?php echo solarAdminEscape(solarAdminText("Every installation job by stage.", "ধাপ অনুযায়ী সকল ইনস্টলেশন কাজ।")); ?></p>
                </div>

                <a class="sm-panel-link" href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/manage_installations.php", $adminLang)); ?>">
                    <?php echo solarAdminEscape(solarAdminText("Manage", "পরিচালনা")); ?>
                </a>
            </div>

            <div class="sm-panel-body">
                <div class="sm-split">
                    <?php foreach ($installBars as $bar): ?>
                        <?php
                        $barCount = $installCounts[$bar[0]];
                        $barShare = $installTotal > 0
                            ? (int)round(($barCount / $installTotal) * 100)
                            : 0;
                        ?>
                        <div class="sm-split-row">
                            <div class="sm-split-meta">
                                <span><?php echo solarAdminEscape(solarAdminStatusLabel($bar[0])); ?></span>
                                <span><?php echo number_format($barCount); ?></span>
                            </div>
                            <div class="sm-track"><div class="sm-fill <?php echo solarAdminEscape($bar[1]); ?>" style="width: <?php echo $barShare; ?>%"></div></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

        </section>

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?php echo solarAdminEscape(solarAdminText("Technician commission", "টেকনিশিয়ান কমিশন")); ?></h2>
                    <p><?php echo solarAdminEscape(solarAdminText("Earned by technicians and what is left to pay.", "টেকনিশিয়ানদের অর্জিত কমিশন এবং বাকি পরিমাণ।")); ?></p>
                </div>

                <a class="sm-panel-link" href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/technician_payments.php", $adminLang)); ?>">
                    <?php echo solarAdminEscape(solarAdminText("Payouts", "পেআউট")); ?>
                </a>
            </div>

            <div class="sm-panel-body">
                <div class="sm-commission-total"><?php echo solarAdminEscape(solarAdminMoney($commissionTotal)); ?></div>
                <div class="sm-commission-sub">
                    <?php echo solarAdminEscape(solarAdminText("total commission earned", "মোট অর্জিত কমিশন")); ?>
                </div>

                <div class="sm-split-row">
                    <div class="sm-split-meta">
                        <span><?php echo solarAdminEscape(solarAdminText("Paid out", "পরিশোধিত")); ?></span>
                        <span><?php echo (int)$commissionPaidShare; ?>%</span>
                    </div>
                    <div class="sm-track"><div class="sm-fill sm-fill-leaf" style="width: <?php echo (int)$commissionPaidShare; ?>%"></div></div>
                </div>

                <div class="sm-mini-grid">
                    <div class="sm-mini">
                        <small><?php echo solarAdminEscape(solarAdminText("Paid", "পরিশোধিত")); ?></small>
                        <strong><?php echo solarAdminEscape(solarAdminMoney($commission["Paid"])); ?></strong>
                    </div>
                    <div class="sm-mini">
                        <small><?php echo solarAdminEscape(solarAdminText("Approved", "অনুমোদিত")); ?></small>
                        <strong><?php echo solarAdminEscape(solarAdminMoney($commission["Approved"])); ?></strong>
                    </div>
                    <div class="sm-mini">
                        <small><?php echo solarAdminEscape(solarAdminText("Awaiting approval", "অনুমোদনের অপেক্ষায়")); ?></small>
                        <strong><?php echo solarAdminEscape(solarAdminMoney($commission["Pending"])); ?></strong>
                    </div>
                </div>
            </div>

        </section>

    </div>

    <!-- Recent orders + activity -->
    <div class="sm-grid-2">

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?php echo solarAdminEscape(solarAdminText("Recent orders", "সাম্প্রতিক অর্ডার")); ?></h2>
                </div>

                <a class="sm-panel-link" href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/manage_orders.php", $adminLang)); ?>">
                    <?php echo solarAdminEscape(solarAdminText("View all", "সব দেখুন")); ?>
                </a>
            </div>

            <?php if (!empty($recentOrders)): ?>

                <div class="sm-table-wrap">
                    <table class="sm-table">
                        <thead>
                            <tr>
                                <th><?php echo solarAdminEscape(solarAdminText("Order", "অর্ডার")); ?></th>
                                <th><?php echo solarAdminEscape(solarAdminText("Customer", "গ্রাহক")); ?></th>
                                <th class="sm-num"><?php echo solarAdminEscape(solarAdminText("Total", "মোট")); ?></th>
                                <th><?php echo solarAdminEscape(solarAdminText("Status", "অবস্থা")); ?></th>
                                <th><?php echo solarAdminEscape(solarAdminText("Payment", "পেমেন্ট")); ?></th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($recentOrders as $order): ?>
                                <tr>
                                    <td class="sm-strong">
                                        #<?php echo (int)$order["id"]; ?>
                                        <span class="sm-sub"><?php echo solarAdminEscape(date("d M Y", (int)strtotime((string)$order["created_at"]))); ?></span>
                                    </td>
                                    <td><?php echo solarAdminEscape($order["customer_name"]); ?></td>
                                    <td class="sm-num sm-strong"><?php echo solarAdminEscape(solarAdminMoney($order["total_price"])); ?></td>
                                    <td>
                                        <span class="sm-badge <?php echo solarAdminEscape(solarAdminBadgeClass((string)$order["status"])); ?>">
                                            <?php echo solarAdminEscape(solarAdminStatusLabel((string)$order["status"])); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="sm-badge <?php echo solarAdminEscape(solarAdminBadgeClass((string)$order["payment_status"])); ?>">
                                            <?php echo solarAdminEscape(solarAdminStatusLabel((string)$order["payment_status"])); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php else: ?>

                <div class="sm-empty">
                    <strong><?php echo solarAdminEscape(solarAdminText("No orders yet", "এখনো কোনো অর্ডার নেই")); ?></strong>
                    <?php echo solarAdminEscape(solarAdminText("New customer orders will appear here.", "গ্রাহকের নতুন অর্ডার এখানে দেখা যাবে।")); ?>
                </div>

            <?php endif; ?>

        </section>

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?php echo solarAdminEscape(solarAdminText("Recent activity", "সাম্প্রতিক কার্যক্রম")); ?></h2>
                </div>
            </div>

            <?php if (!empty($activity)): ?>

                <ul class="sm-feed">
                    <?php foreach ($activity as $item): ?>
                        <li>
                            <span class="sm-feed-ico sm-tone-<?php echo solarAdminEscape($item["tone"]); ?>">
                                <?php echo solarAdminIcon($item["icon"]); ?>
                            </span>

                            <div>
                                <div class="sm-feed-title"><?php echo solarAdminEscape($item["title"]); ?></div>
                                <div class="sm-feed-text"><?php echo solarAdminEscape($item["text"]); ?></div>
                            </div>

                            <span class="sm-feed-time"><?php echo solarAdminEscape(solarAdminAgo((int)$item["time"])); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>

            <?php else: ?>

                <div class="sm-empty">
                    <strong><?php echo solarAdminEscape(solarAdminText("Nothing yet", "এখনো কিছু নেই")); ?></strong>
                    <?php echo solarAdminEscape(solarAdminText("Orders, payments and jobs will show up here.", "অর্ডার, পেমেন্ট এবং কাজ এখানে দেখা যাবে।")); ?>
                </div>

            <?php endif; ?>

        </section>

    </div>

    <!-- Inventory -->
    <section class="sm-panel">

        <div class="sm-panel-head">
            <div>
                <h2><?php echo solarAdminEscape(solarAdminText("Stock alerts", "স্টক সতর্কতা")); ?></h2>
                <p>
                    <?php echo number_format($lowStockCount); ?>
                    <?php echo solarAdminEscape(solarAdminText("low on stock and", "কম স্টক এবং")); ?>
                    <?php echo number_format($outOfStockCount); ?>
                    <?php echo solarAdminEscape(solarAdminText("out of stock among active products.", "স্টক শেষ (সক্রিয় পণ্যের মধ্যে)।")); ?>
                </p>
            </div>

            <a class="sm-panel-link" href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/admin/manage_products.php", $adminLang)); ?>">
                <?php echo solarAdminEscape(solarAdminText("Manage products", "পণ্য পরিচালনা")); ?>
            </a>
        </div>

        <?php if ($inventoryError): ?>

            <div class="sm-panel-body">
                <div class="sm-alert sm-alert-err" role="alert">
                    <?php echo solarAdminEscape(
                        solarAdminText(
                            "Unable to load inventory information. Please try again later.",
                            "ইনভেন্টরির তথ্য লোড করা যাচ্ছে না। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
                        )
                    ); ?>
                </div>
            </div>

        <?php elseif (!empty($stockAlerts)): ?>

            <div class="sm-table-wrap">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th><?php echo solarAdminEscape(solarAdminText("Product", "পণ্য")); ?></th>
                            <th><?php echo solarAdminEscape(solarAdminText("Category", "ক্যাটাগরি")); ?></th>
                            <th class="sm-num"><?php echo solarAdminEscape(solarAdminText("In stock", "বর্তমান স্টক")); ?></th>
                            <th class="sm-num"><?php echo solarAdminEscape(solarAdminText("Alert level", "সতর্কতার সীমা")); ?></th>
                            <th><?php echo solarAdminEscape(solarAdminText("Status", "অবস্থা")); ?></th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($stockAlerts as $product): ?>
                            <?php $quantity = (int)$product["stock_quantity"]; ?>
                            <tr>
                                <td class="sm-strong">
                                    <?php echo solarAdminEscape($product["name"]); ?>
                                    <span class="sm-sub">#<?php echo (int)$product["id"]; ?></span>
                                </td>
                                <td><?php echo solarAdminEscape(solarAdminCategory((string)$product["category"])); ?></td>
                                <td class="sm-num sm-strong"><?php echo number_format($quantity); ?></td>
                                <td class="sm-num"><?php echo number_format((int)$product["low_stock_threshold"]); ?></td>
                                <td>
                                    <?php if ($quantity === 0): ?>
                                        <span class="sm-badge sm-badge-rose"><?php echo solarAdminEscape(solarAdminText("Out of Stock", "স্টক শেষ")); ?></span>
                                    <?php else: ?>
                                        <span class="sm-badge sm-badge-sun"><?php echo solarAdminEscape(solarAdminText("Low Stock", "কম স্টক")); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        <?php else: ?>

            <div class="sm-stock-ok">
                <?php echo solarAdminEscape(
                    solarAdminText(
                        "All active products have enough stock.",
                        "সকল সক্রিয় পণ্যের পর্যাপ্ত স্টক রয়েছে।"
                    )
                ); ?>
            </div>

        <?php endif; ?>

    </section>

    <!-- Notifications -->
    <?php if (!empty($adminNotifications)): ?>

        <section class="sm-panel">

            <div class="sm-panel-head">
                <div>
                    <h2><?php echo solarAdminEscape(solarAdminText("Latest notifications", "সর্বশেষ নোটিফিকেশন")); ?></h2>
                </div>

                <a class="sm-panel-link" href="<?php echo solarAdminEscape(solarAdminUrl("/SolarMan/notifications.php", $adminLang)); ?>">
                    <?php echo solarAdminEscape(solarAdminText("Open inbox", "ইনবক্স খুলুন")); ?>
                </a>
            </div>

            <ul class="sm-notice-list">
                <?php foreach ($adminNotifications as $notice): ?>
                    <li class="<?php echo (int)$notice["is_read"] === 0 ? "is-unread" : ""; ?>">
                        <strong><?php echo solarAdminEscape($notice["title"]); ?></strong>
                        <span>
                            <?php echo solarAdminEscape($notice["message"]); ?>
                            · <?php echo solarAdminEscape(solarAdminAgo((int)strtotime((string)$notice["created_at"]))); ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>

        </section>

    <?php endif; ?>

</main>

<footer class="sm-footer">
    <?php echo solarAdminEscape(
        solarAdminText(
            "© 2026 SolarMan. Smart and sustainable solar energy solutions.",
            "© ২০২৬ সোলারম্যান। স্মার্ট এবং টেকসই সৌরশক্তি সমাধান।"
        )
    ); ?>
</footer>

</body>
</html>

