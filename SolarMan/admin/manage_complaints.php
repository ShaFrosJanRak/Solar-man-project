<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Helper functions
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

if (!function_exists("complaintStatusClass")) {
    function complaintStatusClass($status): string
    {
        switch ($status) {
            case "Pending":
                return "pending";

            case "Under Review":
                return "under-review";

            case "Resolved":
                return "resolved";

            case "Rejected":
                return "rejected";

            default:
                return "pending";
        }
    }
}

if (!function_exists("complaintStatusLabel")) {
    function complaintStatusLabel(string $status): string
    {
        switch ($status) {
            case "Pending":
                return languageText("Pending", "অপেক্ষমাণ");

            case "Under Review":
                return languageText("Under Review", "পর্যালোচনাধীন");

            case "Resolved":
                return languageText("Resolved", "সমাধান করা হয়েছে");

            case "Rejected":
                return languageText("Rejected", "বাতিল");

            default:
                return $status;
        }
    }
}

if (!function_exists("complaintDate")) {
    function complaintDate($date): string
    {
        if (empty($date)) {
            return languageText("N/A", "প্রযোজ্য নয়");
        }

        $timestamp = strtotime((string)$date);

        if ($timestamp === false) {
            return languageText("N/A", "প্রযোজ্য নয়");
        }

        return date("d M Y, h:i A", $timestamp);
    }
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$adminDashboard = "/SolarMan/admin/admin.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/admin/admin_profile.php?lang=" . rawurlencode($lang);
$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);

$complaintsUrl = "/SolarMan/admin/manage_complaints.php";

$complaintsPageUrl = $complaintsUrl . "?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// Allowed complaint statuses
// ---------------------------------------------------------

$allowedStatuses = [
    "Pending",
    "Under Review",
    "Resolved",
    "Rejected"
];

$message = "";
$error = "";

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["complaint_admin_csrf"]) ||
    !is_string($_SESSION["complaint_admin_csrf"])
) {
    $_SESSION["complaint_admin_csrf"] = bin2hex(random_bytes(32));
}

// ---------------------------------------------------------
// Handle complaint update
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["complaint_admin_csrf"] ?? "";
    $complaintId = $_POST["complaint_id"] ?? "";
    $newStatus = $_POST["status"] ?? "";
    $adminResponse = $_POST["admin_response"] ?? "";
    $redirectStatus = $_POST["return_status"] ?? "All";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["complaint_admin_csrf"], $token)
    ) {
        $error = languageText(
            "Invalid request. Please refresh the page and try again.",
            "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

    } elseif (
        !is_string($complaintId) ||
        !ctype_digit($complaintId) ||
        (int)$complaintId <= 0
    ) {
        $error = languageText(
            "Invalid complaint ID.",
            "অভিযোগের আইডি সঠিক নয়।"
        );

    } elseif (
        !is_string($newStatus) ||
        !in_array($newStatus, $allowedStatuses, true)
    ) {
        $error = languageText(
            "Please select a valid complaint status.",
            "অনুগ্রহ করে একটি সঠিক অভিযোগের স্ট্যাটাস নির্বাচন করুন।"
        );

    } elseif (!is_string($adminResponse)) {
        $error = languageText(
            "Invalid admin response.",
            "অ্যাডমিনের উত্তর সঠিক নয়।"
        );

    } else {

        $complaintId = (int)$complaintId;
        $adminResponse = trim($adminResponse);

        $responseLength = function_exists("mb_strlen")
            ? mb_strlen($adminResponse, "UTF-8")
            : strlen($adminResponse);

        if ($responseLength > 10000) {

            $error = languageText(
                "Admin response cannot exceed 10,000 characters.",
                "অ্যাডমিনের উত্তর ১০,০০০ অক্ষরের বেশি হতে পারবে না।"
            );

        } else {

            if (
                !is_string($redirectStatus) ||
                (
                    $redirectStatus !== "All" &&
                    !in_array($redirectStatus, $allowedStatuses, true)
                )
            ) {
                $redirectStatus = "All";
            }

            try {

                $pdo->beginTransaction();

                // Lock the complaint while updating it.
                $checkStmt = $pdo->prepare("
                    SELECT complaint_id
                    FROM complaints
                    WHERE complaint_id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $checkStmt->execute([$complaintId]);

                $existingComplaint = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$existingComplaint) {

                    $pdo->rollBack();

                    $error = languageText(
                        "Complaint not found.",
                        "অভিযোগটি খুঁজে পাওয়া যায়নি।"
                    );

                } else {

                    $updateStmt = $pdo->prepare("
                        UPDATE complaints
                        SET
                            status = ?,
                            admin_response = ?,
                            updated_at = NOW()
                        WHERE complaint_id = ?
                    ");

                    $updateStmt->execute([
                        $newStatus,
                        $adminResponse !== "" ? $adminResponse : null,
                        $complaintId
                    ]);

                    $pdo->commit();

                    // Rotate CSRF token after successful update.
                    $_SESSION["complaint_admin_csrf"] =
                        bin2hex(random_bytes(32));

                    header(
                        "Location: " . $complaintsUrl . "?" .
                        http_build_query([
                            "updated" => 1,
                            "status" => $redirectStatus,
                            "lang" => $lang
                        ])
                    );

                    exit;
                }

            } catch (PDOException $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Admin Complaint Update Error: " .
                    $exception->getMessage()
                );

                $error = languageText(
                    "Unable to update the complaint. Please try again.",
                    "অভিযোগটি আপডেট করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Admin Complaint Processing Error: " .
                    $exception->getMessage()
                );

                $error = languageText(
                    "An unexpected error occurred. Please try again.",
                    "একটি অপ্রত্যাশিত সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );
            }
        }
    }
}

// ---------------------------------------------------------
// Success message after redirect
// ---------------------------------------------------------

if (
    isset($_GET["updated"]) &&
    $_GET["updated"] === "1"
) {
    $message = languageText(
        "Complaint updated successfully.",
        "অভিযোগটি সফলভাবে আপডেট করা হয়েছে।"
    );
}

// ---------------------------------------------------------
// Status filter
// ---------------------------------------------------------

$filterStatus = $_GET["status"] ?? "All";

if (
    !is_string($filterStatus) ||
    (
        $filterStatus !== "All" &&
        !in_array($filterStatus, $allowedStatuses, true)
    )
) {
    $filterStatus = "All";
}

// ---------------------------------------------------------
// Complaint statistics
// ---------------------------------------------------------

$totalComplaints = 0;
$pendingCount = 0;
$underReviewCount = 0;
$resolvedCount = 0;
$rejectedCount = 0;

$complaints = [];

try {

    $statsStmt = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(status = 'Pending') AS pending,
            SUM(status = 'Under Review') AS under_review,
            SUM(status = 'Resolved') AS resolved,
            SUM(status = 'Rejected') AS rejected
        FROM complaints
    ");

    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

    if ($stats) {

        $totalComplaints = (int)($stats["total"] ?? 0);
        $pendingCount = (int)($stats["pending"] ?? 0);
        $underReviewCount = (int)($stats["under_review"] ?? 0);
        $resolvedCount = (int)($stats["resolved"] ?? 0);
        $rejectedCount = (int)($stats["rejected"] ?? 0);
    }

    // -----------------------------------------------------
    // Fetch complaints
    // -----------------------------------------------------

    $sql = "
        SELECT
            c.complaint_id,
            c.user_id,
            c.technician_id,
            c.installation_id,
            c.subject,
            c.complaint_message,
            c.status,
            c.admin_response,
            c.created_at,
            c.updated_at,

            customer.full_name AS customer_name,
            technician.full_name AS technician_name

        FROM complaints c

        LEFT JOIN users customer
            ON customer.id = c.user_id

        LEFT JOIN users technician
            ON technician.id = c.technician_id

        WHERE 1 = 1
    ";

    $params = [];

    if ($filterStatus !== "All") {
        $sql .= " AND c.status = ?";
        $params[] = $filterStatus;
    }

    $sql .= "
        ORDER BY
            CASE
                WHEN c.status = 'Pending' THEN 1
                WHEN c.status = 'Under Review' THEN 2
                WHEN c.status = 'Resolved' THEN 3
                WHEN c.status = 'Rejected' THEN 4
                ELSE 5
            END,
            c.created_at DESC,
            c.complaint_id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $complaints = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {

    error_log(
        "Admin Manage Complaints Error: " .
        $exception->getMessage()
    );

    $error = $error ?: languageText(
        "Unable to load complaints. Please check that the complaints table and its columns exist.",
        "অভিযোগগুলো লোড করা যাচ্ছে না। অনুগ্রহ করে complaints টেবিল এবং এর কলামগুলো সঠিক আছে কি না পরীক্ষা করুন।"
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
        content="<?= e(languageText(
            "Manage and review customer complaints in SolarMan.",
            "SolarMan-এ গ্রাহকদের অভিযোগ পরিচালনা ও পর্যালোচনা করুন।"
        )) ?>"
    >

    <title>
        <?= e(languageText(
            "Manage Complaints | SolarMan Admin",
            "অভিযোগ পরিচালনা | SolarMan অ্যাডমিন"
        )) ?>
    </title>

    <link rel="icon" href="/SolarMan/assets/images/solarman-logo.png">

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
            min-height: 70vh;
        }

        /* -------------------------------------------------
           Standard Admin Header
        ------------------------------------------------- */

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
            text-decoration: none;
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

        .topbar-links .logout-link {
            color: #b42318 !important;
        }

        /* Two-option Sliding Language Toggle */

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

        /* -------------------------------------------------
           Page Heading
        ------------------------------------------------- */

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            color: #176b43;
            font-size: 28px;
            margin: 0 0 5px;
        }

        .page-heading p {
            color: #718078;
            font-size: 14px;
            margin: 0;
        }

        /* -------------------------------------------------
           Messages
        ------------------------------------------------- */

        .message {
            padding: 13px 16px;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        .success-message {
            background: #e0f4e8;
            color: #176b43;
            border: 1px solid #b9e3c7;
        }

        .error-message {
            background: #ffe8e8;
            color: #a40000;
            border: 1px solid #f3c5c5;
        }

        /* -------------------------------------------------
           Statistics
        ------------------------------------------------- */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #ffffff;
            padding: 20px;
            border-radius: 10px;
            border-left: 4px solid #218c4a;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .stat-card h3 {
            color: #718078;
            font-size: 13px;
            margin: 0 0 7px;
        }

        .stat-card .number {
            font-size: 27px;
            font-weight: bold;
            color: #176b43;
        }

        /* -------------------------------------------------
           Filter Section
        ------------------------------------------------- */

        .filter-section {
            background: #ffffff;
            padding: 18px 20px;
            border-radius: 10px;
            margin-bottom: 22px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .filter-form {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .filter-form label {
            font-weight: bold;
            color: #405247;
            font-size: 14px;
        }

        .filter-form select {
            min-width: 180px;
            padding: 10px;
            border: 1px solid #ccd8cf;
            border-radius: 7px;
            background: #ffffff;
            font-size: 14px;
        }

        .filter-form button {
            background: #176b43;
            color: #ffffff;
            border: none;
            border-radius: 7px;
            padding: 10px 18px;
            cursor: pointer;
            font-weight: bold;
            font-size: 14px;
        }

        .filter-form button:hover {
            background: #267447;
        }

        .filter-form a {
            color: #176b43;
            text-decoration: none;
            font-weight: bold;
            font-size: 14px;
        }

        .filter-form a:hover {
            color: #267447;
            text-decoration: underline;
        }

        /* -------------------------------------------------
           Complaint List
        ------------------------------------------------- */

        .complaint-list {
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        .complaint-card {
            background: #ffffff;
            border-radius: 11px;
            padding: 23px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.05);
            border: 1px solid #e7eee8;
        }

        .complaint-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 17px;
        }

        .complaint-header h2 {
            color: #176b43;
            font-size: 19px;
            margin: 0 0 4px;
            overflow-wrap: anywhere;
        }

        .complaint-id {
            color: #78857b;
            font-size: 12px;
        }

        /* -------------------------------------------------
           Status Badges
        ------------------------------------------------- */

        .status {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status.pending {
            background: #fff3cd;
            color: #946c00;
        }

        .status.under-review {
            background: #dcecff;
            color: #175b9c;
        }

        .status.resolved {
            background: #dff5e5;
            color: #16803b;
        }

        .status.rejected {
            background: #fde2e2;
            color: #c0392b;
        }

        /* -------------------------------------------------
           Complaint Details
        ------------------------------------------------- */

        .details-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 13px;
            margin-bottom: 18px;
        }

        .detail-box {
            background: #f6f9f6;
            padding: 12px;
            border-radius: 7px;
        }

        .detail-box small {
            display: block;
            color: #78857b;
            font-size: 12px;
            margin-bottom: 3px;
        }

        .detail-box strong {
            color: #35483b;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .complaint-content {
            margin-bottom: 20px;
        }

        .complaint-content h3 {
            font-size: 14px;
            color: #176b43;
            margin: 0 0 7px;
        }

        .complaint-message {
            background: #f7faf7;
            border: 1px solid #e6eee7;
            border-radius: 8px;
            padding: 15px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            font-size: 14px;
        }

        /* -------------------------------------------------
           Admin Response Form
        ------------------------------------------------- */

        .admin-response-section {
            background: #f5f8f5;
            border-radius: 9px;
            padding: 17px;
            margin-top: 18px;
        }

        .admin-response-section h3 {
            color: #176b43;
            font-size: 16px;
            margin: 0 0 12px;
        }

        .form-group {
            margin-bottom: 13px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: bold;
            margin-bottom: 6px;
            color: #405247;
        }

        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccd8cf;
            border-radius: 7px;
            font-family: Arial, sans-serif;
            font-size: 14px;
            background: #ffffff;
            color: #24352c;
        }

        .form-group textarea {
            min-height: 105px;
            resize: vertical;
        }

        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: #218c4a;
        }

        .save-btn {
            background: #176b43;
            color: #ffffff;
            border: none;
            padding: 11px 20px;
            border-radius: 7px;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
        }

        .save-btn:hover {
            background: #267447;
        }

        /* -------------------------------------------------
           Timestamps
        ------------------------------------------------- */

        .timestamps {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 14px;
            color: #78857b;
            font-size: 12px;
        }

        /* -------------------------------------------------
           Empty State
        ------------------------------------------------- */

        .empty-state {
            background: #ffffff;
            text-align: center;
            padding: 55px 20px;
            border-radius: 10px;
            color: #718078;
            border: 1px solid #e7eee8;
        }

        .empty-state h3 {
            color: #176b43;
            margin: 0 0 8px;
        }

        .empty-state p {
            margin: 0;
            font-size: 14px;
        }

        /* -------------------------------------------------
           Footer
        ------------------------------------------------- */

        footer {
            max-width: 1150px;
            margin: 40px auto 0;
            padding: 18px 0;
            border-top: 1px solid #dce6df;
            color: #718078;
            text-align: center;
            font-size: 13px;
        }

        /* -------------------------------------------------
           Responsive Design
        ------------------------------------------------- */

        @media (max-width: 1000px) {

            .stats-grid {
                grid-template-columns: repeat(3, 1fr);
            }

            .details-grid {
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

            .page-heading h1 {
                font-size: 24px;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 10px;
            }

            .stat-card {
                padding: 14px;
            }

            .stat-card .number {
                font-size: 23px;
            }

            .details-grid {
                grid-template-columns: 1fr;
            }

            .complaint-card {
                padding: 15px;
            }

            .filter-form {
                align-items: stretch;
                flex-direction: column;
            }

            .filter-form select,
            .filter-form button {
                width: 100%;
            }

            .save-btn {
                width: 100%;
            }

            .timestamps {
                flex-direction: column;
            }
        }

    </style>


</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>


<main class="container">



    <?php if ($message !== ""): ?>

        <div class="message success-message" role="status">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <?php if ($error !== ""): ?>

        <div class="message error-message" role="alert">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <?php if (empty($error) || !empty($complaints)): ?>

        <!-- Statistics -->

        <section class="stats-grid">

            <div class="stat-card">
                <h3>
                    <?= e(languageText("Total Complaints", "মোট অভিযোগ")) ?>
                </h3>
                <div class="number"><?= $totalComplaints ?></div>
            </div>

            <div class="stat-card">
                <h3>
                    <?= e(complaintStatusLabel("Pending")) ?>
                </h3>
                <div class="number"><?= $pendingCount ?></div>
            </div>

            <div class="stat-card">
                <h3>
                    <?= e(complaintStatusLabel("Under Review")) ?>
                </h3>
                <div class="number"><?= $underReviewCount ?></div>
            </div>

            <div class="stat-card">
                <h3>
                    <?= e(complaintStatusLabel("Resolved")) ?>
                </h3>
                <div class="number"><?= $resolvedCount ?></div>
            </div>

            <div class="stat-card">
                <h3>
                    <?= e(complaintStatusLabel("Rejected")) ?>
                </h3>
                <div class="number"><?= $rejectedCount ?></div>
            </div>

        </section>

        <!-- Filter -->

        <section class="filter-section">

            <form
                method="GET"
                action="<?= e($complaintsUrl) ?>"
                class="filter-form"
            >

                <input
                    type="hidden"
                    name="lang"
                    value="<?= e($lang) ?>"
                >

                <label for="status">
                    <?= e(languageText("Filter by status:", "স্ট্যাটাস অনুযায়ী ফিল্টার:")) ?>
                </label>

                <select name="status" id="status">

                    <option
                        value="All"
                        <?= $filterStatus === "All" ? "selected" : "" ?>
                    >
                        <?= e(languageText("All Complaints", "সকল অভিযোগ")) ?>
                    </option>

                    <?php foreach ($allowedStatuses as $statusOption): ?>

                        <option
                            value="<?= e($statusOption) ?>"
                            <?= $filterStatus === $statusOption ? "selected" : "" ?>
                        >
                            <?= e(complaintStatusLabel($statusOption)) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <button type="submit">
                    <?= e(languageText("Apply Filter", "ফিল্টার প্রয়োগ করুন")) ?>
                </button>

                <a href="<?= e($complaintsPageUrl) ?>">
                    <?= e(languageText("Reset Filter", "ফিল্টার রিসেট করুন")) ?>
                </a>

            </form>

        </section>

        <!-- Complaints -->

        <section class="complaint-list">

            <?php if (empty($complaints)): ?>

                <div class="empty-state">

                    <h3>
                        <?= e(languageText("No Complaints Found", "কোনো অভিযোগ পাওয়া যায়নি")) ?>
                    </h3>

                    <p>
                        <?= e(languageText(
                            "There are no complaints under this filter.",
                            "এই ফিল্টারের অধীনে কোনো অভিযোগ নেই।"
                        )) ?>
                    </p>

                </div>

            <?php else: ?>

                <?php foreach ($complaints as $complaint): ?>

                    <?php

                        $status = $complaint["status"] ?? "Pending";

                        if (!in_array($status, $allowedStatuses, true)) {
                            $status = "Pending";
                        }

                        $complaintId = (int)$complaint["complaint_id"];

                        $customerName = !empty($complaint["customer_name"])
                            ? $complaint["customer_name"]
                            : languageText("Unknown Customer", "অজানা গ্রাহক");

                        $technicianName = !empty($complaint["technician_name"])
                            ? $complaint["technician_name"]
                            : languageText("Unknown Technician", "অজানা টেকনিশিয়ান");

                    ?>

                    <article class="complaint-card">

                        <div class="complaint-header">

                            <div>

                                <h2>
                                    <?= e($complaint["subject"]) ?>
                                </h2>

                                <div class="complaint-id">
                                    <?= e(languageText("Complaint", "অভিযোগ")) ?>
                                    #<?= $complaintId ?>
                                </div>

                            </div>

                            <span class="status <?= e(complaintStatusClass($status)) ?>">
                                <?= e(complaintStatusLabel($status)) ?>
                            </span>

                        </div>

                        <div class="details-grid">

                            <div class="detail-box">

                                <small>
                                    <?= e(languageText("Customer", "গ্রাহক")) ?>
                                </small>

                                <strong>
                                    <?= e($customerName) ?>
                                    (<?= e(languageText("ID", "আইডি")) ?>:
                                    <?= (int)$complaint["user_id"] ?>)
                                </strong>

                            </div>

                            <div class="detail-box">

                                <small>
                                    <?= e(languageText("Technician", "টেকনিশিয়ান")) ?>
                                </small>

                                <strong>
                                    <?= e($technicianName) ?>
                                    (<?= e(languageText("ID", "আইডি")) ?>:
                                    <?= $complaint["technician_id"] !== null
                                        ? (int)$complaint["technician_id"]
                                        : e(languageText("N/A", "প্রযোজ্য নয়")) ?>)
                                </strong>

                            </div>

                            <div class="detail-box">

                                <small>
                                    <?= e(languageText("Installation ID", "ইনস্টলেশন আইডি")) ?>
                                </small>

                                <strong>
                                    <?= $complaint["installation_id"] !== null
                                        ? "#" . (int)$complaint["installation_id"]
                                        : e(languageText("N/A", "প্রযোজ্য নয়")) ?>
                                </strong>

                            </div>

                        </div>

                        <div class="complaint-content">

                            <h3>
                                <?= e(languageText("Customer Complaint", "গ্রাহকের অভিযোগ")) ?>
                            </h3>

                            <div class="complaint-message"><?= e($complaint["complaint_message"]) ?></div>

                        </div>

                        <!-- Admin response and status update -->

                        <div class="admin-response-section">

                            <h3>
                                <?= e(languageText("Admin Action", "অ্যাডমিনের কার্যক্রম")) ?>
                            </h3>

                            <form
                                method="POST"
                                action="<?= e(
                                    $complaintsUrl . "?" .
                                    http_build_query([
                                        "status" => $filterStatus,
                                        "lang" => $lang
                                    ])
                                ) ?>"
                            >

                                <input
                                    type="hidden"
                                    name="complaint_admin_csrf"
                                    value="<?= e($_SESSION["complaint_admin_csrf"]) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="complaint_id"
                                    value="<?= $complaintId ?>"
                                >

                                <input
                                    type="hidden"
                                    name="return_status"
                                    value="<?= e($filterStatus) ?>"
                                >

                                <div class="form-group">

                                    <label for="status_<?= $complaintId ?>">
                                        <?= e(languageText("Complaint Status", "অভিযোগের স্ট্যাটাস")) ?>
                                    </label>

                                    <select
                                        name="status"
                                        id="status_<?= $complaintId ?>"
                                        required
                                    >

                                        <?php foreach ($allowedStatuses as $statusOption): ?>

                                            <option
                                                value="<?= e($statusOption) ?>"
                                                <?= $status === $statusOption ? "selected" : "" ?>
                                            >
                                                <?= e(complaintStatusLabel($statusOption)) ?>
                                            </option>

                                        <?php endforeach; ?>

                                    </select>

                                </div>

                                <div class="form-group">

                                    <label for="response_<?= $complaintId ?>">
                                        <?= e(languageText("Admin Response", "অ্যাডমিনের উত্তর")) ?>
                                    </label>

                                    <textarea
                                        name="admin_response"
                                        id="response_<?= $complaintId ?>"
                                        maxlength="10000"
                                        placeholder="<?= e(languageText(
                                            "Write your response to the customer...",
                                            "গ্রাহকের জন্য আপনার উত্তর লিখুন..."
                                        )) ?>"
                                    ><?= e($complaint["admin_response"]) ?></textarea>

                                </div>

                                <button type="submit" class="save-btn">
                                    <?= e(languageText("Save Changes", "পরিবর্তন সংরক্ষণ করুন")) ?>
                                </button>

                            </form>

                        </div>

                        <div class="timestamps">

                            <span>
                                <?= e(languageText("Submitted:", "জমা দেওয়া হয়েছে:")) ?>
                                <?= e(complaintDate($complaint["created_at"])) ?>
                            </span>

                            <span>
                                <?= e(languageText("Last Updated:", "সর্বশেষ আপডেট:")) ?>
                                <?= e(complaintDate($complaint["updated_at"])) ?>
                            </span>

                        </div>

                    </article>

                <?php endforeach; ?>

            <?php endif; ?>

        </section>

    <?php endif; ?>

</main>

<footer>
    &copy; <?= date("Y") ?> SolarMan.
    <?= e(languageText(
        "Admin Complaint Management.",
        "অ্যাডমিন অভিযোগ ব্যবস্থাপনা।"
    )) ?>
</footer>

</body>
</html>
