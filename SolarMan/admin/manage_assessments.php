<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Navigation
// ---------------------------------------------------------

$adminDashboard = "/SolarMan/admin/admin.php";
$profileUrl = "/SolarMan/admin/admin_profile.php";
$homeUrl = "/SolarMan/index.php";
$logoutUrl = "/SolarMan/logout.php";

$adminDashboard .= "?lang=" . rawurlencode($lang);
$profileUrl .= "?lang=" . rawurlencode($lang);
$homeUrl .= "?lang=" . rawurlencode($lang);
$logoutUrl .= "?lang=" . rawurlencode($lang);

$manageAssessmentsUrl = "/SolarMan/admin/manage_assessments.php?" .
    http_build_query(["lang" => $lang]);

// ---------------------------------------------------------
// Helper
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
// Assessment status translation
// ---------------------------------------------------------

function assessmentStatusText(string $status): string
{
    return match ($status) {
        "Pending" => languageText("Pending", "অপেক্ষমাণ"),
        "Assigned" => languageText("Assigned", "নিয়োগ করা হয়েছে"),
        "In Progress" => languageText("In Progress", "কাজ চলছে"),
        "Completed" => languageText("Completed", "সম্পন্ন"),
        "Rejected" => languageText("Rejected", "বাতিল"),
        default => $status
    };
}

// ---------------------------------------------------------
// Flash messages
// ---------------------------------------------------------

$success = $_SESSION["assessment_admin_success"] ?? "";
$error = $_SESSION["assessment_admin_error"] ?? "";

unset(
    $_SESSION["assessment_admin_success"],
    $_SESSION["assessment_admin_error"]
);

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["assessment_admin_csrf"]) ||
    !is_string($_SESSION["assessment_admin_csrf"])
) {
    $_SESSION["assessment_admin_csrf"] = bin2hex(random_bytes(32));
}

// ---------------------------------------------------------
// Handle admin update
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    try {

        // -------------------------------------------------
        // Validate CSRF token
        // -------------------------------------------------

        $token = $_POST["csrf_token"] ?? "";

        if (
            !is_string($token) ||
            !hash_equals($_SESSION["assessment_admin_csrf"], $token)
        ) {
            throw new RuntimeException(
                languageText(
                    "Invalid request. Please refresh the page and try again.",
                    "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পৃষ্ঠাটি রিফ্রেশ করে আবার চেষ্টা করুন।"
                )
            );
        }

        // -------------------------------------------------
        // Validate submitted values
        // -------------------------------------------------

        $requestId = filter_var(
            $_POST["request_id"] ?? null,
            FILTER_VALIDATE_INT,
            ["options" => ["min_range" => 1]]
        );

        $technicianInput = $_POST["technician_id"] ?? "";
        $status = $_POST["status"] ?? "";
        $rejectionReason = $_POST["rejection_reason"] ?? "";

        if ($requestId === false || $requestId === null) {
            throw new RuntimeException(
                languageText(
                    "Invalid assessment request.",
                    "অ্যাসেসমেন্ট অনুরোধটি সঠিক নয়।"
                )
            );
        }

        if (
            !is_string($technicianInput) ||
            !is_string($status) ||
            !is_string($rejectionReason)
        ) {
            throw new RuntimeException(
                languageText(
                    "Invalid submitted information.",
                    "জমা দেওয়া তথ্য সঠিক নয়।"
                )
            );
        }

        $requestId = (int)$requestId;
        $technicianInput = trim($technicianInput);
        $rejectionReason = trim($rejectionReason);

        // Admin cannot start or complete an assessment.
        $allowedAdminStatuses = [
            "Pending",
            "Assigned",
            "Rejected"
        ];

        if (!in_array($status, $allowedAdminStatuses, true)) {
            throw new RuntimeException(
                languageText(
                    "Invalid assessment status.",
                    "অ্যাসেসমেন্টের স্ট্যাটাস সঠিক নয়।"
                )
            );
        }

        if (
            $status === "Rejected" &&
            $rejectionReason === ""
        ) {
            throw new RuntimeException(
                languageText(
                    "Please enter a reason before rejecting this request.",
                    "অনুরোধটি বাতিল করার আগে অনুগ্রহ করে কারণ লিখুন।"
                )
            );
        }

        if (strlen($rejectionReason) > 5000) {
            throw new RuntimeException(
                languageText(
                    "Rejection reason cannot exceed 5,000 characters.",
                    "বাতিলের কারণ ৫,০০০ অক্ষরের বেশি হতে পারবে না।"
                )
            );
        }

        // -------------------------------------------------
        // Validate technician ID
        // -------------------------------------------------

        if ($technicianInput !== "") {

            $technicianId = filter_var(
                $technicianInput,
                FILTER_VALIDATE_INT,
                ["options" => ["min_range" => 1]]
            );

            if ($technicianId === false) {
                throw new RuntimeException(
                    languageText(
                        "Invalid technician selected.",
                        "নির্বাচিত টেকনিশিয়ান সঠিক নয়।"
                    )
                );
            }

            $technicianId = (int)$technicianId;

        } else {
            $technicianId = null;
        }

        // -------------------------------------------------
        // Validate status requirements
        // -------------------------------------------------

        if (
            $status === "Assigned" &&
            $technicianId === null
        ) {
            throw new RuntimeException(
                languageText(
                    "Please assign a technician before selecting Assigned.",
                    "Assigned নির্বাচন করার আগে অনুগ্রহ করে একজন টেকনিশিয়ান নিয়োগ করুন।"
                )
            );
        }

        // -------------------------------------------------
        // Database transaction and row locking
        // -------------------------------------------------

        $pdo->beginTransaction();

        // Lock the assessment request to prevent conflicting updates.
        $check = $pdo->prepare("
            SELECT
                id,
                status,
                technician_id
            FROM assessment_requests
            WHERE id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $check->execute([$requestId]);

        $existingRequest = $check->fetch(PDO::FETCH_ASSOC);

        if (!$existingRequest) {
            throw new RuntimeException(
                languageText(
                    "Assessment request not found.",
                    "অ্যাসেসমেন্ট অনুরোধটি পাওয়া যায়নি।"
                )
            );
        }

        $currentStatus = (string)$existingRequest["status"];

        $existingTechnicianId =
            $existingRequest["technician_id"] !== null
                ? (int)$existingRequest["technician_id"]
                : null;

        // -------------------------------------------------
        // Prevent updates to finalized requests
        // -------------------------------------------------

        if (
            in_array(
                $currentStatus,
                ["Completed", "Rejected"],
                true
            )
        ) {
            throw new RuntimeException(
                languageText(
                    "This assessment request is already finalized and cannot be updated.",
                    "এই অ্যাসেসমেন্ট অনুরোধটি ইতোমধ্যে চূড়ান্ত করা হয়েছে। এটি আর আপডেট করা যাবে না।"
                )
            );
        }

        // -------------------------------------------------
        // Protect technician-controlled progress
        // -------------------------------------------------

        if ($currentStatus === "In Progress") {

            if ($status !== "Rejected") {
                throw new RuntimeException(
                    languageText(
                        "An assessment already in progress can only be rejected by admin. The technician controls its progress.",
                        "কাজ শুরু হওয়া অ্যাসেসমেন্ট অ্যাডমিন শুধুমাত্র বাতিল করতে পারবেন। এর অগ্রগতি টেকনিশিয়ান নিয়ন্ত্রণ করবেন।"
                    )
                );
            }

            if ($technicianId !== $existingTechnicianId) {
                throw new RuntimeException(
                    languageText(
                        "You cannot reassign an assessment after the technician has started working.",
                        "টেকনিশিয়ান কাজ শুরু করার পর অ্যাসেসমেন্টের দায়িত্ব অন্য টেকনিশিয়ানকে দেওয়া যাবে না।"
                    )
                );
            }

        } elseif ($status === "In Progress") {

            // Admin cannot start an assessment.
            throw new RuntimeException(
                languageText(
                    "Only the assigned technician can start an assessment.",
                    "শুধুমাত্র নিয়োগপ্রাপ্ত টেকনিশিয়ান অ্যাসেসমেন্ট শুরু করতে পারবেন।"
                )
            );
        }

        // -------------------------------------------------
        // Validate selected technician
        // -------------------------------------------------

        if ($technicianId !== null) {

            $techCheck = $pdo->prepare("
                SELECT id
                FROM users
                WHERE id = ?
                AND role = 'technician'
                AND status = 'active'
                LIMIT 1
            ");

            $techCheck->execute([$technicianId]);

            if (!$techCheck->fetch(PDO::FETCH_ASSOC)) {
                throw new RuntimeException(
                    languageText(
                        "Selected technician is not available.",
                        "নির্বাচিত টেকনিশিয়ান বর্তমানে উপলব্ধ নন।"
                    )
                );
            }
        }

        // -------------------------------------------------
        // Update assessment request
        // -------------------------------------------------

        $update = $pdo->prepare("
            UPDATE assessment_requests
            SET
                technician_id = ?,
                status = ?,
                rejection_reason = CASE
                    WHEN ? = 'Rejected' THEN ?
                    ELSE NULL
                END
            WHERE id = ?
        ");

        $update->execute([
            $technicianId,
            $status,
            $status,
            $status === "Rejected" ? $rejectionReason : null,
            $requestId
        ]);

        $pdo->commit();

        $_SESSION["assessment_admin_success"] =
            languageText(
                "Assessment request updated successfully!",
                "অ্যাসেসমেন্ট অনুরোধ সফলভাবে আপডেট করা হয়েছে!"
            );

    } catch (PDOException $exception) {

        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable $rollbackException) {
                error_log(
                    "SolarMan Assessment Rollback Error: " .
                    $rollbackException->getMessage()
                );
            }
        }

        error_log(
            "SolarMan Assessment Update Database Error: " .
            $exception->getMessage()
        );

        $_SESSION["assessment_admin_error"] =
            languageText(
                "Database error. Please try again.",
                "ডেটাবেজে সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
            );

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable $rollbackException) {
                error_log(
                    "SolarMan Assessment Rollback Error: " .
                    $rollbackException->getMessage()
                );
            }
        }

        $_SESSION["assessment_admin_error"] =
            $exception->getMessage();
    }

    // -----------------------------------------------------
    // Rotate CSRF token
    // -----------------------------------------------------

    $_SESSION["assessment_admin_csrf"] = bin2hex(random_bytes(32));

    // -----------------------------------------------------
    // Redirect after POST
    // -----------------------------------------------------

    header("Location: " . $manageAssessmentsUrl);
    exit;
}

// ---------------------------------------------------------
// Fetch active technicians and assessment requests
// ---------------------------------------------------------

try {

    $technicianQuery = $pdo->query("
        SELECT
            id,
            full_name,
            email
        FROM users
        WHERE role = 'technician'
        AND status = 'active'
        ORDER BY full_name ASC
    ");

    $technicians = $technicianQuery->fetchAll(PDO::FETCH_ASSOC);

    $requestQuery = $pdo->query("
        SELECT
            ar.*,
            u.full_name AS user_name,
            t.full_name AS technician_name
        FROM assessment_requests ar
        JOIN users u
            ON ar.user_id = u.id
        LEFT JOIN users t
            ON ar.technician_id = t.id
        ORDER BY ar.created_at DESC
    ");

    $requests = $requestQuery->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log(
        "SolarMan Assessment Fetch Error: " .
        $exception->getMessage()
    );

    http_response_code(500);

    exit(e(languageText(
        "Unable to load assessment requests. Please try again later.",
        "অ্যাসেসমেন্ট অনুরোধগুলো লোড করা সম্ভব হয়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
    )));
}

// ---------------------------------------------------------
// JavaScript translations
// ---------------------------------------------------------

$confirmUpdateText = languageText(
    "Are you sure you want to update this assessment request?",
    "আপনি কি নিশ্চিত যে এই অ্যাসেসমেন্ট অনুরোধটি আপডেট করতে চান?"
);

?>
<!DOCTYPE html>
<html lang="<?= e($lang === "en" ? "en" : "bn") ?>">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(languageText("Manage Assessments", "অ্যাসেসমেন্ট পরিচালনা")) ?> | SolarMan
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
        }

        .container {
            max-width: 1150px;
            margin: auto;
        }

        /* Standard Admin Dashboard Header */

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

        /* Page Content */

        h1,
        h2 {
            color: #176b43;
        }

        h1 {
            margin-bottom: 10px;
        }

        .description {
            margin-bottom: 20px;
            line-height: 1.6;
        }

        .info-note {
            padding: 12px 15px;
            margin: 15px 0 20px;
            border-radius: 8px;
            background: #eaf3ff;
            color: #15549a;
            font-size: 14px;
            line-height: 1.6;
        }

        .notice {
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 15px;
            line-height: 1.5;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
        }

        .table-wrap {
            background: white;
            border-radius: 10px;
            padding: 15px;
            overflow-x: auto;
            box-shadow: 0 3px 12px #0000000d;
        }

        table {
            width: 100%;
            min-width: 1250px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 13px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: #176b43;
            color: white;
            white-space: nowrap;
        }

        tbody tr:hover {
            background: #f8faf9;
        }

        td {
            line-height: 1.5;
            font-size: 14px;
        }

        small {
            color: #64748b;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 15px;
            font-weight: bold;
            font-size: 12px;
            background: #fff0cf;
            color: #805600;
            white-space: nowrap;
        }

        .status.assigned {
            background: #e0f4e8;
            color: #176b43;
        }

        .status.in-progress {
            background: #dcecff;
            color: #15549a;
        }

        .status.completed {
            background: #e0f4e8;
            color: #15803d;
        }

        .status.rejected {
            background: #ffe8e8;
            color: #a40000;
        }

        .update-form {
            min-width: 190px;
        }

        .update-form label {
            display: block;
            margin-top: 8px;
            margin-bottom: 5px;
            font-weight: bold;
            font-size: 13px;
        }

        select,
        textarea {
            width: 100%;
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 7px;
            font-size: 14px;
            font-family: Arial, sans-serif;
            background: white;
        }

        select:focus,
        textarea:focus {
            outline: 2px solid #d2eadb;
            border-color: #176b43;
        }

        textarea {
            min-height: 75px;
            resize: vertical;
        }

        .update-btn {
            width: 100%;
            margin-top: 12px;
            padding: 11px;
            background: #176b43;
            color: white;
            border: none;
            border-radius: 7px;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
        }

        .update-btn:hover {
            background: #267447;
        }

        .final-message {
            min-width: 180px;
            color: #64748b;
            font-size: 13px;
            line-height: 1.5;
        }

        .final-message p {
            margin: 9px 0 0;
        }

        .reason-box {
            margin-top: 10px;
            padding: 10px;
            background: #fff1f1;
            border-left: 3px solid #dc2626;
            border-radius: 5px;
            color: #991b1b;
            overflow-wrap: anywhere;
        }

        .empty {
            text-align: center;
            padding: 35px;
            color: #64748b;
        }

        .empty h3 {
            color: #176b43;
        }

        .admin-note {
            color: #64748b;
            font-size: 12px;
            margin-top: 8px;
            line-height: 1.5;
        }

        .back {
            display: inline-block;
            margin-top: 20px;
            color: #176b43;
            text-decoration: none;
            font-weight: bold;
        }

        .back:hover {
            color: #267447;
            text-decoration: underline;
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

            h1 {
                font-size: 23px;
                text-align: center;
            }

            .description {
                text-align: center;
            }

            .table-wrap {
                padding: 10px;
            }
        }

    </style>


</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>




    <div class="info-note">
        <strong>
            <?= e(languageText("Admin permissions:", "অ্যাডমিনের অনুমতি:")) ?>
        </strong>

        <?= e(languageText(
            "You can assign technicians and reject requests with a reason. Only the assigned technician can start and complete an assessment.",
            "আপনি টেকনিশিয়ান নিয়োগ করতে এবং কারণসহ অনুরোধ বাতিল করতে পারবেন। শুধুমাত্র নিয়োগপ্রাপ্ত টেকনিশিয়ান অ্যাসেসমেন্ট শুরু ও সম্পন্ন করতে পারবেন।"
        )) ?>
    </div>

    <?php if (is_string($success) && $success !== ""): ?>

        <div class="notice success" role="status">
            <?= e($success) ?>
        </div>

    <?php endif; ?>

    <?php if (is_string($error) && $error !== ""): ?>

        <div class="notice error" role="alert">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <div class="table-wrap">

        <?php if (count($requests) > 0): ?>

            <table>

                <thead>
                    <tr>
                        <th><?= e(languageText("Request ID", "অনুরোধ আইডি")) ?></th>
                        <th><?= e(languageText("Customer", "গ্রাহক")) ?></th>
                        <th><?= e(languageText("Phone", "ফোন")) ?></th>
                        <th><?= e(languageText("Address", "ঠিকানা")) ?></th>
                        <th><?= e(languageText("Requirements", "প্রয়োজনীয়তা")) ?></th>
                        <th><?= e(languageText("Preferred Date", "পছন্দের তারিখ")) ?></th>
                        <th><?= e(languageText("Technician", "টেকনিশিয়ান")) ?></th>
                        <th><?= e(languageText("Status", "স্ট্যাটাস")) ?></th>
                        <th><?= e(languageText("Admin Actions", "অ্যাডমিনের কার্যক্রম")) ?></th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($requests as $request): ?>

                    <?php
                    $currentStatus = (string)$request["status"];

                    $isFinalized = in_array(
                        $currentStatus,
                        ["Completed", "Rejected"],
                        true
                    );

                    $statusClass = strtolower(
                        str_replace(" ", "-", $currentStatus)
                    );

                    $isInProgress = $currentStatus === "In Progress";

                    $requestId = (int)$request["id"];

                    $assignedTechnicianId =
                        $request["technician_id"] !== null
                            ? (int)$request["technician_id"]
                            : null;
                    ?>

                    <tr>

                        <td>
                            #<?= $requestId ?>
                        </td>

                        <td>
                            <?= e($request["customer_name"]) ?>
                            <br>
                            <small>
                                <?= e(languageText("Account:", "অ্যাকাউন্ট:")) ?>
                                <?= e($request["user_name"]) ?>
                            </small>
                        </td>

                        <td>
                            <?= e($request["phone"]) ?>
                        </td>

                        <td>
                            <?= nl2br(e($request["address"])) ?>
                        </td>

                        <td>
                            <?= nl2br(e($request["system_requirements"])) ?>
                        </td>

                        <td>
                            <?= !empty($request["preferred_date"])
                                ? e($request["preferred_date"])
                                : e(languageText("Not specified", "উল্লেখ করা হয়নি")) ?>
                        </td>

                        <td>
                            <?= e(
                                $request["technician_name"]
                                    ?? languageText("Not assigned", "নিয়োগ করা হয়নি")
                            ) ?>
                        </td>

                        <td>

                            <span class="status <?= e($statusClass) ?>">
                                <?= e(assessmentStatusText($currentStatus)) ?>
                            </span>

                            <?php if (
                                $currentStatus === "Rejected" &&
                                !empty($request["rejection_reason"])
                            ): ?>

                                <div class="reason-box">
                                    <strong>
                                        <?= e(languageText(
                                            "Rejection reason:",
                                            "বাতিলের কারণ:"
                                        )) ?>
                                    </strong>
                                    <br>
                                    <?= nl2br(e($request["rejection_reason"])) ?>
                                </div>

                            <?php endif; ?>

                        </td>

                        <td>

                            <?php if ($isFinalized): ?>

                                <div class="final-message">

                                    <span class="status <?= e($statusClass) ?>">
                                        <?= e(assessmentStatusText($currentStatus)) ?>
                                    </span>

                                    <p>
                                        <?= e(languageText(
                                            "This request is finalized. No further updates are allowed.",
                                            "এই অনুরোধটি চূড়ান্ত করা হয়েছে। আর কোনো আপডেট করা যাবে না।"
                                        )) ?>
                                    </p>

                                </div>

                            <?php else: ?>

                                <form
                                    method="POST"
                                    action="<?= e($manageAssessmentsUrl) ?>"
                                    class="update-form"
                                    onsubmit="return confirm(<?= e(json_encode(
                                        $confirmUpdateText,
                                        JSON_HEX_APOS |
                                        JSON_HEX_QUOT |
                                        JSON_HEX_TAG |
                                        JSON_HEX_AMP
                                    )) ?>);"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION["assessment_admin_csrf"]) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="request_id"
                                        value="<?= $requestId ?>"
                                    >

                                    <label for="technician-<?= $requestId ?>">
                                        <?= e(languageText(
                                            "Assign Technician",
                                            "টেকনিশিয়ান নিয়োগ করুন"
                                        )) ?>
                                    </label>

                                    <select
                                        id="technician-<?= $requestId ?>"
                                        name="technician_id"
                                        <?= $isInProgress ? "disabled" : "" ?>
                                    >

                                        <option value="">
                                            <?= e(languageText(
                                                "Not Assigned",
                                                "নিয়োগ করা হয়নি"
                                            )) ?>
                                        </option>

                                        <?php foreach ($technicians as $technician): ?>

                                            <option
                                                value="<?= (int)$technician["id"] ?>"
                                                <?= $assignedTechnicianId === (int)$technician["id"]
                                                    ? "selected"
                                                    : "" ?>
                                            >
                                                <?= e($technician["full_name"]) ?>
                                            </option>

                                        <?php endforeach; ?>

                                    </select>

                                    <?php if ($isInProgress): ?>

                                        <input
                                            type="hidden"
                                            name="technician_id"
                                            value="<?= $assignedTechnicianId ?? "" ?>"
                                        >

                                        <div class="admin-note">
                                            <?= e(languageText(
                                                "Technician assignment is locked while work is in progress.",
                                                "কাজ চলাকালীন টেকনিশিয়ানের নিয়োগ পরিবর্তন করা যাবে না।"
                                            )) ?>
                                        </div>

                                    <?php endif; ?>

                                    <label for="status-<?= $requestId ?>">
                                        <?= e(languageText(
                                            "Request Status",
                                            "অনুরোধের স্ট্যাটাস"
                                        )) ?>
                                    </label>

                                    <select
                                        id="status-<?= $requestId ?>"
                                        name="status"
                                        class="status-select"
                                        data-request="<?= $requestId ?>"
                                        required
                                    >

                                        <?php if ($isInProgress): ?>

                                            <option value="In Progress" selected>
                                                <?= e(assessmentStatusText("In Progress")) ?>
                                            </option>

                                        <?php else: ?>

                                            <option
                                                value="Pending"
                                                <?= $currentStatus === "Pending" ? "selected" : "" ?>
                                            >
                                                <?= e(assessmentStatusText("Pending")) ?>
                                            </option>

                                            <option
                                                value="Assigned"
                                                <?= $currentStatus === "Assigned" ? "selected" : "" ?>
                                            >
                                                <?= e(assessmentStatusText("Assigned")) ?>
                                            </option>

                                        <?php endif; ?>

                                        <option value="Rejected">
                                            <?= e(assessmentStatusText("Rejected")) ?>
                                        </option>

                                    </select>

                                    <div
                                        class="rejection-area"
                                        id="reason-<?= $requestId ?>"
                                        style="display:none;"
                                    >

                                        <label for="rejection-<?= $requestId ?>">
                                            <?= e(languageText(
                                                "Rejection Reason *",
                                                "বাতিলের কারণ *"
                                            )) ?>
                                        </label>

                                        <textarea
                                            id="rejection-<?= $requestId ?>"
                                            name="rejection_reason"
                                            maxlength="5000"
                                            placeholder="<?= e(languageText(
                                                "Explain why this assessment request is being rejected...",
                                                "কেন এই অ্যাসেসমেন্ট অনুরোধটি বাতিল করা হচ্ছে তা লিখুন..."
                                            )) ?>"
                                        ></textarea>

                                    </div>

                                    <button
                                        type="submit"
                                        class="update-btn"
                                    >
                                        <?= e(languageText(
                                            "Update Request",
                                            "অনুরোধ আপডেট করুন"
                                        )) ?>
                                    </button>

                                    <?php if ($isInProgress): ?>

                                        <div class="admin-note">
                                            <?= e(languageText(
                                                "You may reject this request, but only the technician can mark it Completed.",
                                                "আপনি এই অনুরোধটি বাতিল করতে পারবেন, তবে শুধুমাত্র টেকনিশিয়ান এটিকে সম্পন্ন হিসেবে চিহ্নিত করতে পারবেন।"
                                            )) ?>
                                        </div>

                                    <?php endif; ?>

                                </form>

                            <?php endif; ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

                </tbody>

            </table>

        <?php else: ?>

            <div class="empty">

                <h3>
                    <?= e(languageText(
                        "No Assessment Requests Yet",
                        "এখনো কোনো অ্যাসেসমেন্ট অনুরোধ নেই"
                    )) ?>
                </h3>

                <p>
                    <?= e(languageText(
                        "Customer assessment requests will appear here.",
                        "গ্রাহকদের অ্যাসেসমেন্ট অনুরোধ এখানে দেখা যাবে।"
                    )) ?>
                </p>

            </div>

        <?php endif; ?>

    </div>

    <a href="<?= e($adminDashboard) ?>" class="back">
        &larr;
        <?= e(languageText(
            "Back to Admin Dashboard",
            "অ্যাডমিন ড্যাশবোর্ডে ফিরে যান"
        )) ?>
    </a>

</div>

<script>
document.querySelectorAll(".status-select").forEach(function(select) {

    function toggleReason() {

        const requestId = select.dataset.request;
        const reasonArea = document.getElementById("reason-" + requestId);
        const textarea = reasonArea.querySelector("textarea");

        if (select.value === "Rejected") {
            reasonArea.style.display = "block";
            textarea.required = true;
        } else {
            reasonArea.style.display = "none";
            textarea.required = false;
            textarea.value = "";
        }
    }

    select.addEventListener("change", toggleReason);

    toggleReason();

});
</script>

</body>
</html>