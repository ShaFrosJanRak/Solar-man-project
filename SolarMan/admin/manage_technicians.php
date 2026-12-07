<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SolarMan - Professional Technician Management
|--------------------------------------------------------------------------
| Preserved functionality:
| - Admin-only access
| - Create technician accounts
| - Secure password hashing
| - Activate / block technician accounts
| - Revoke Remember Me tokens when blocking
| - CSRF protection
| - Database transactions
| - English / Bangla language support
|--------------------------------------------------------------------------
*/

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Helpers
// ---------------------------------------------------------

if (!function_exists("smManageTechEscape")) {
    function smManageTechEscape($value): string
    {
        return htmlspecialchars(
            (string)($value ?? ""),
            ENT_QUOTES,
            "UTF-8"
        );
    }
}

if (!function_exists("smManageTechText")) {
    function smManageTechText(
        string $english,
        string $bangla
    ): string {
        return languageText($english, $bangla);
    }
}

if (!function_exists("smManageTechLength")) {
    function smManageTechLength(string $value): int
    {
        if (function_exists("mb_strlen")) {
            return mb_strlen($value, "UTF-8");
        }

        $count = preg_match_all('/./us', $value);

        return $count === false ? strlen($value) : $count;
    }
}

if (!function_exists("smManageTechDate")) {
    function smManageTechDate($date): string
    {
        if (!is_string($date) || trim($date) === "") {
            return smManageTechText(
                "Not available",
                "পাওয়া যায়নি"
            );
        }

        $timestamp = strtotime($date);

        if ($timestamp === false) {
            return smManageTechText(
                "Not available",
                "পাওয়া যায়নি"
            );
        }

        return date("d M Y, h:i A", $timestamp);
    }
}

if (!function_exists("smManageTechStatus")) {
    function smManageTechStatus(string $status): string
    {
        if ($status === "active") {
            return smManageTechText("Active", "সক্রিয়");
        }

        if ($status === "blocked") {
            return smManageTechText("Blocked", "ব্লক করা");
        }

        return ucfirst($status);
    }
}

// ---------------------------------------------------------
// Page URLs
// ---------------------------------------------------------

$currentLanguage = isset($lang) && $lang === "bn" ? "bn" : "en";

$pageUrl = "/SolarMan/admin/manage_technicians.php";

$dashboardUrl = "/SolarMan/admin/admin.php?" .
    http_build_query(["lang" => $currentLanguage]);

$profileUrl = "/SolarMan/admin/admin_profile.php?" .
    http_build_query(["lang" => $currentLanguage]);

$homeUrl = "/SolarMan/index.php?" .
    http_build_query(["lang" => $currentLanguage]);

$logoutUrl = "/SolarMan/logout.php?" .
    http_build_query(["lang" => $currentLanguage]);

$pageActionUrl = $pageUrl . "?" .
    http_build_query(["lang" => $currentLanguage]);

// ---------------------------------------------------------
// CSRF
// ---------------------------------------------------------

if (
    !isset($_SESSION["manage_technicians_csrf"]) ||
    !is_string($_SESSION["manage_technicians_csrf"]) ||
    $_SESSION["manage_technicians_csrf"] === ""
) {
    $_SESSION["manage_technicians_csrf"] = bin2hex(
        random_bytes(32)
    );
}

// ---------------------------------------------------------
// Page state
// ---------------------------------------------------------

$message = "";
$messageType = "";

$fullName = "";
$email = "";

$technicians = [];

$totalTechnicians = 0;
$activeTechnicians = 0;
$blockedTechnicians = 0;

$listError = false;

// ---------------------------------------------------------
// Process POST
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $action = $_POST["action"] ?? "";
    $token = $_POST["csrf_token"] ?? "";

    try {

        // Validate CSRF.
        if (
            !is_string($token) ||
            !hash_equals(
                $_SESSION["manage_technicians_csrf"],
                $token
            )
        ) {
            throw new RuntimeException(
                smManageTechText(
                    "Your session has expired. Please refresh the page and try again.",
                    "আপনার সেশন শেষ হয়েছে। অনুগ্রহ করে পেজ রিফ্রেশ করে আবার চেষ্টা করুন।"
                )
            );
        }

        if (!is_string($action)) {
            throw new RuntimeException(
                smManageTechText(
                    "Invalid request.",
                    "অনুরোধটি সঠিক নয়।"
                )
            );
        }

        // =================================================
        // CREATE TECHNICIAN
        // =================================================

        if ($action === "add") {

            $fullNameInput = $_POST["full_name"] ?? "";
            $emailInput = $_POST["email"] ?? "";
            $password = $_POST["password"] ?? "";
            $confirmPassword = $_POST["confirm_password"] ?? "";

            if (
                !is_string($fullNameInput) ||
                !is_string($emailInput) ||
                !is_string($password) ||
                !is_string($confirmPassword)
            ) {
                throw new RuntimeException(
                    smManageTechText(
                        "Invalid technician information.",
                        "টেকনিশিয়ানের তথ্য সঠিক নয়।"
                    )
                );
            }

            $fullName = trim($fullNameInput);
            $email = strtolower(trim($emailInput));

            if (
                $fullName === "" ||
                $email === "" ||
                $password === "" ||
                $confirmPassword === ""
            ) {
                throw new RuntimeException(
                    smManageTechText(
                        "Please complete all required fields.",
                        "অনুগ্রহ করে সব প্রয়োজনীয় ঘর পূরণ করুন।"
                    )
                );
            }

            if (smManageTechLength($fullName) > 100) {
                throw new RuntimeException(
                    smManageTechText(
                        "Full name cannot exceed 100 characters.",
                        "পূর্ণ নাম ১০০ অক্ষরের বেশি হতে পারবে না।"
                    )
                );
            }

            if (smManageTechLength($email) > 150) {
                throw new RuntimeException(
                    smManageTechText(
                        "Email address is too long.",
                        "ইমেইল ঠিকানাটি অনেক বড়।"
                    )
                );
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException(
                    smManageTechText(
                        "Please enter a valid email address.",
                        "অনুগ্রহ করে সঠিক ইমেইল ঠিকানা লিখুন।"
                    )
                );
            }

            if (strlen($password) < 8) {
                throw new RuntimeException(
                    smManageTechText(
                        "Password must contain at least 8 characters.",
                        "পাসওয়ার্ডে কমপক্ষে ৮টি অক্ষর থাকতে হবে।"
                    )
                );
            }

            if ($password !== $confirmPassword) {
                throw new RuntimeException(
                    smManageTechText(
                        "The passwords do not match.",
                        "পাসওয়ার্ড দুটি মিলছে না।"
                    )
                );
            }

            $hashedPassword = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            if ($hashedPassword === false) {
                throw new RuntimeException(
                    smManageTechText(
                        "Unable to secure the password.",
                        "পাসওয়ার্ড নিরাপদ করা সম্ভব হয়নি।"
                    )
                );
            }

            $stmt = $pdo->prepare("
                INSERT INTO users (
                    full_name,
                    email,
                    password,
                    role,
                    status
                )
                VALUES (?, ?, ?, 'technician', 'active')
            ");

            $stmt->execute([
                $fullName,
                $email,
                $hashedPassword
            ]);

            // Prevent form resubmission.
            $_SESSION["manage_technicians_csrf"] = bin2hex(
                random_bytes(32)
            );

            header(
                "Location: " . $pageActionUrl . "&added=1"
            );

            exit;
        }

        // =================================================
        // UPDATE TECHNICIAN STATUS
        // =================================================

        if ($action === "status") {

            $technicianIdRaw = $_POST["technician_id"] ?? "";
            $newStatus = $_POST["status"] ?? "";

            $technicianId = (
                is_string($technicianIdRaw) &&
                ctype_digit($technicianIdRaw)
            )
                ? (int)$technicianIdRaw
                : 0;

            if (
                $technicianId <= 0 ||
                !is_string($newStatus) ||
                !in_array(
                    $newStatus,
                    ["active", "blocked"],
                    true
                )
            ) {
                throw new RuntimeException(
                    smManageTechText(
                        "Invalid technician information.",
                        "টেকনিশিয়ানের তথ্য সঠিক নয়।"
                    )
                );
            }

            $pdo->beginTransaction();

            try {

                // Lock the technician account.
                $checkStmt = $pdo->prepare("
                    SELECT id, status
                    FROM users
                    WHERE id = ?
                      AND role = 'technician'
                    LIMIT 1
                    FOR UPDATE
                ");

                $checkStmt->execute([$technicianId]);

                $technician = $checkStmt->fetch(
                    PDO::FETCH_ASSOC
                );

                if (!$technician) {
                    throw new RuntimeException(
                        smManageTechText(
                            "Technician account was not found.",
                            "টেকনিশিয়ান অ্যাকাউন্ট খুঁজে পাওয়া যায়নি।"
                        )
                    );
                }

                if ($technician["status"] !== $newStatus) {

                    $updateStmt = $pdo->prepare("
                        UPDATE users
                        SET status = ?
                        WHERE id = ?
                          AND role = 'technician'
                    ");

                    $updateStmt->execute([
                        $newStatus,
                        $technicianId
                    ]);

                    // Revoke remembered-device tokens
                    // whenever an account is blocked.
                    if ($newStatus === "blocked") {

                        $deleteTokensStmt = $pdo->prepare("
                            DELETE FROM user_remember_tokens
                            WHERE user_id = ?
                        ");

                        $deleteTokensStmt->execute([
                            $technicianId
                        ]);
                    }
                }

                $pdo->commit();

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw $exception;
            }

            $_SESSION["manage_technicians_csrf"] = bin2hex(
                random_bytes(32)
            );

            header(
                "Location: " . $pageActionUrl . "&updated=1"
            );

            exit;
        }

        throw new RuntimeException(
            smManageTechText(
                "Invalid action.",
                "কার্যক্রমটি সঠিক নয়।"
            )
        );

    } catch (PDOException $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            "[SolarMan Technician Management DB Error] " .
            $exception->getMessage()
        );

        if (
            $exception->getCode() === "23000" &&
            $action === "add"
        ) {
            $message = smManageTechText(
                "This email address is already registered.",
                "এই ইমেইল ঠিকানাটি ইতোমধ্যে নিবন্ধিত।"
            );
        } else {
            $message = smManageTechText(
                "A database error occurred. Please try again.",
                "ডেটাবেজে সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
            );
        }

        $messageType = "error";

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $exception->getMessage();
        $messageType = "error";
    }

    // Rotate token after processing POST.
    $_SESSION["manage_technicians_csrf"] = bin2hex(
        random_bytes(32)
    );
}

// ---------------------------------------------------------
// Success messages
// ---------------------------------------------------------

$added = (
    isset($_GET["added"]) &&
    is_string($_GET["added"]) &&
    $_GET["added"] === "1"
);

$updated = (
    isset($_GET["updated"]) &&
    is_string($_GET["updated"]) &&
    $_GET["updated"] === "1"
);

// ---------------------------------------------------------
// Fetch technician statistics
// ---------------------------------------------------------

try {

    $statsStmt = $pdo->query("
        SELECT
            COUNT(*) AS total_technicians,
            COALESCE(
                SUM(status = 'active'),
                0
            ) AS active_technicians,
            COALESCE(
                SUM(status = 'blocked'),
                0
            ) AS blocked_technicians
        FROM users
        WHERE role = 'technician'
    ");

    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

    $totalTechnicians = (int)(
        $stats["total_technicians"] ?? 0
    );

    $activeTechnicians = (int)(
        $stats["active_technicians"] ?? 0
    );

    $blockedTechnicians = (int)(
        $stats["blocked_technicians"] ?? 0
    );

    // Fetch all technician records.
    $listStmt = $pdo->query("
        SELECT
            id,
            full_name,
            email,
            status,
            created_at
        FROM users
        WHERE role = 'technician'
        ORDER BY id DESC
    ");

    $technicians = $listStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log(
        "[SolarMan Technician Listing Error] " .
        $exception->getMessage()
    );

    $listError = true;

    $message = smManageTechText(
        "Unable to load technician records. Please try again.",
        "টেকনিশিয়ানদের তথ্য লোড করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
    );

    $messageType = "error";
}

// ---------------------------------------------------------
// Confirmation message
// ---------------------------------------------------------

$confirmationMessage = smManageTechText(
    "Are you sure you want to change this technician's account status?",
    "আপনি কি নিশ্চিত যে এই টেকনিশিয়ানের অ্যাকাউন্টের অবস্থা পরিবর্তন করতে চান?"
);

?>
<!DOCTYPE html>
<html lang="<?= smManageTechEscape($currentLanguage) ?>">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <meta
        name="description"
        content="<?= smManageTechEscape(
            smManageTechText(
                "Manage SolarMan technician accounts and access.",
                "SolarMan টেকনিশিয়ান অ্যাকাউন্ট এবং অ্যাক্সেস পরিচালনা করুন।"
            )
        ) ?>"
    >

    <meta name="theme-color" content="#123d2b">

    <title>
        <?= smManageTechEscape(
            smManageTechText(
                "Technician Management | SolarMan",
                "টেকনিশিয়ান ব্যবস্থাপনা | SolarMan"
            )
        ) ?>
    </title>

    <link
        rel="icon"
        type="image/png"
        href="/SolarMan/assets/images/solarman-logo.png"
    >


    <style>

        /* =====================================================
           SOLARMAN PROFESSIONAL TECHNICIAN MANAGEMENT
        ===================================================== */

        .sm-tech-page {
            --sm-green: #176b43;
            --sm-green-dark: #104b32;
            --sm-green-light: #eaf4ed;
            --sm-text: #1d3026;
            --sm-muted: #738078;
            --sm-border: #e5ebe7;
            --sm-background: #f5f8f6;
            --sm-white: #ffffff;

            min-height: 100vh;
            padding: 30px;
            background: var(--sm-background);
            color: var(--sm-text);
            font-family: Inter, "Segoe UI", Arial, sans-serif;
        }

        .sm-tech-page *,
        .sm-tech-page *::before,
        .sm-tech-page *::after {
            box-sizing: border-box;
        }

        .sm-tech-container {
            width: 100%;
            max-width: 1450px;
            margin: 0 auto;
        }

        /* Page heading */

        .sm-tech-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            gap: 20px;
            margin: 24px 0 28px;
        }

        .sm-tech-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 11px;
            color: var(--sm-green);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .sm-tech-eyebrow::before {
            content: "";
            width: 23px;
            height: 2px;
            border-radius: 5px;
            background: var(--sm-green);
        }

        .sm-tech-heading h1 {
            margin: 0;
            color: #183c2b;
            font-size: clamp(27px, 3vw, 36px);
            font-weight: 800;
            letter-spacing: -1.2px;
            line-height: 1.2;
        }

        .sm-tech-heading p {
            max-width: 650px;
            margin: 10px 0 0;
            color: var(--sm-muted);
            font-size: 14px;
            line-height: 1.7;
        }

        .sm-tech-heading-badge {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            padding: 11px 15px;
            border: 1px solid #dce9df;
            border-radius: 12px;
            background: #fff;
            color: var(--sm-green);
            font-size: 12px;
            font-weight: 750;
            white-space: nowrap;
        }

        .sm-tech-heading-badge svg {
            width: 17px;
            height: 17px;
        }

        /* Notifications */

        .sm-tech-alert {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin: 0 0 20px;
            padding: 15px 17px;
            border: 1px solid transparent;
            border-radius: 13px;
            font-size: 13px;
            line-height: 1.6;
        }

        .sm-tech-alert svg {
            width: 19px;
            height: 19px;
            flex: 0 0 19px;
            margin-top: 1px;
        }

        .sm-tech-alert.success {
            color: #176b43;
            background: #edf8f0;
            border-color: #d2ead9;
        }

        .sm-tech-alert.error {
            color: #a52a2a;
            background: #fff1f0;
            border-color: #f3d2cf;
        }

        /* Statistics */

        .sm-tech-stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 25px;
        }

        .sm-tech-stat {
            position: relative;
            overflow: hidden;
            min-height: 142px;
            padding: 22px;
            border: 1px solid var(--sm-border);
            border-radius: 17px;
            background: #fff;
            box-shadow: 0 5px 20px rgba(25, 55, 38, 0.035);
        }

        .sm-tech-stat::after {
            content: "";
            position: absolute;
            right: -25px;
            bottom: -45px;
            width: 120px;
            height: 120px;
            border-radius: 50%;
            background: rgba(23, 107, 67, 0.045);
        }

        .sm-tech-stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .sm-tech-stat-label {
            color: #718078;
            font-size: 12px;
            font-weight: 700;
        }

        .sm-tech-stat-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 39px;
            height: 39px;
            border-radius: 12px;
            background: #eaf4ed;
            color: var(--sm-green);
        }

        .sm-tech-stat-icon svg {
            width: 19px;
            height: 19px;
        }

        .sm-tech-stat-number {
            margin-top: 13px;
            color: #193e2b;
            font-size: 34px;
            font-weight: 800;
            letter-spacing: -1px;
            line-height: 1;
        }

        .sm-tech-stat-description {
            margin-top: 9px;
            color: #87938c;
            font-size: 11px;
        }

        .sm-tech-stat.blocked .sm-tech-stat-icon {
            color: #b54747;
            background: #fff0ef;
        }

        .sm-tech-stat.blocked .sm-tech-stat-number {
            color: #a33c3c;
        }

        .sm-tech-stat.blocked::after {
            background: rgba(181, 71, 71, 0.045);
        }

        /* Main layout */

        .sm-tech-layout {
            display: grid;
            grid-template-columns: minmax(310px, 0.82fr) minmax(0, 1.65fr);
            align-items: start;
            gap: 22px;
        }

        .sm-tech-panel {
            min-width: 0;
            overflow: hidden;
            border: 1px solid var(--sm-border);
            border-radius: 17px;
            background: #fff;
            box-shadow: 0 5px 20px rgba(25, 55, 38, 0.035);
        }

        .sm-tech-panel-header {
            display: flex;
            align-items: flex-start;
            gap: 13px;
            padding: 22px 23px;
            border-bottom: 1px solid #edf1ee;
        }

        .sm-tech-panel-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 42px;
            height: 42px;
            flex: 0 0 42px;
            border-radius: 12px;
            background: var(--sm-green-light);
            color: var(--sm-green);
        }

        .sm-tech-panel-icon svg {
            width: 20px;
            height: 20px;
        }

        .sm-tech-panel-header h2 {
            margin: 1px 0 5px;
            color: #1b3c2b;
            font-size: 16px;
            font-weight: 800;
        }

        .sm-tech-panel-header p {
            margin: 0;
            color: #839087;
            font-size: 11px;
            line-height: 1.6;
        }

        .sm-tech-panel-body {
            padding: 23px;
        }

        /* Form */

        .sm-tech-form-group {
            margin-bottom: 19px;
        }

        .sm-tech-form-group label {
            display: block;
            margin-bottom: 8px;
            color: #34493c;
            font-size: 12px;
            font-weight: 750;
        }

        .sm-tech-required {
            color: #c04444;
        }

        .sm-tech-input-wrap {
            position: relative;
        }

        .sm-tech-input-wrap svg {
            position: absolute;
            top: 50%;
            left: 13px;
            width: 17px;
            height: 17px;
            color: #84948a;
            pointer-events: none;
            transform: translateY(-50%);
        }

        .sm-tech-form-group input {
            display: block;
            width: 100%;
            min-height: 47px;
            padding: 11px 13px 11px 40px;
            border: 1px solid #dfe7e1;
            border-radius: 10px;
            outline: none;
            background: #fbfdfb;
            color: #263b2e;
            font-family: inherit;
            font-size: 13px;
            transition: border-color .2s, box-shadow .2s, background .2s;
        }

        .sm-tech-form-group input:focus {
            border-color: #4d9b70;
            background: #fff;
            box-shadow: 0 0 0 4px rgba(23, 107, 67, .09);
        }

        .sm-tech-form-group input::placeholder {
            color: #a1aca5;
        }

        .sm-tech-form-hint {
            margin: 7px 0 0;
            color: #929d95;
            font-size: 10px;
            line-height: 1.5;
        }

        .sm-tech-submit {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 9px;
            width: 100%;
            min-height: 49px;
            margin-top: 6px;
            padding: 12px 18px;
            border: 0;
            border-radius: 10px;
            background: linear-gradient(135deg, #176b43, #105333);
            color: #fff;
            font-family: inherit;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            box-shadow: 0 5px 12px rgba(23, 107, 67, .16);
            transition: transform .2s, box-shadow .2s, background .2s;
        }

        .sm-tech-submit:hover {
            background: linear-gradient(135deg, #1e8052, #176b43);
            box-shadow: 0 7px 16px rgba(23, 107, 67, .23);
            transform: translateY(-1px);
        }

        .sm-tech-submit svg {
            width: 17px;
            height: 17px;
        }

        .sm-tech-security-note {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            margin-top: 17px;
            padding: 12px;
            border-radius: 10px;
            background: #f5f8f6;
            color: #77857c;
            font-size: 10px;
            line-height: 1.6;
        }

        .sm-tech-security-note svg {
            width: 15px;
            height: 15px;
            flex: 0 0 15px;
            color: var(--sm-green);
        }

        /* Table panel */

        .sm-tech-table-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 21px 23px;
            border-bottom: 1px solid #edf1ee;
        }

        .sm-tech-table-title {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .sm-tech-table-title h2 {
            margin: 0;
            color: #1b3c2b;
            font-size: 16px;
            font-weight: 800;
        }

        .sm-tech-count {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 28px;
            height: 25px;
            padding: 0 8px;
            border-radius: 8px;
            background: #eaf4ed;
            color: #176b43;
            font-size: 11px;
            font-weight: 800;
        }

        .sm-tech-table-caption {
            padding: 13px 23px;
            border-bottom: 1px solid #edf1ee;
            color: #849188;
            font-size: 11px;
        }

        .sm-tech-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .sm-tech-table {
            width: 100%;
            min-width: 680px;
            border-collapse: collapse;
        }

        .sm-tech-table thead th {
            padding: 13px 15px;
            background: #f8faf8;
            color: #7b8980;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .45px;
            text-align: left;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .sm-tech-table tbody td {
            padding: 15px;
            border-top: 1px solid #edf1ee;
            color: #526258;
            font-size: 11px;
            vertical-align: middle;
        }

        .sm-tech-table tbody tr {
            transition: background .15s;
        }

        .sm-tech-table tbody tr:hover {
            background: #f9fcfa;
        }

        .sm-tech-person {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 165px;
        }

        .sm-tech-avatar {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 35px;
            height: 35px;
            flex: 0 0 35px;
            border-radius: 11px;
            background: #e8f2eb;
            color: #176b43;
            font-size: 12px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .sm-tech-person-name {
            color: #263c2e;
            font-size: 11px;
            font-weight: 800;
            line-height: 1.4;
        }

        .sm-tech-person-id {
            margin-top: 3px;
            color: #9aa59e;
            font-size: 9px;
        }

        .sm-tech-email {
            color: #66756c;
            white-space: nowrap;
        }

        .sm-tech-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .sm-tech-status::before {
            content: "";
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        .sm-tech-status.active {
            background: #eaf6ee;
            color: #23804b;
        }

        .sm-tech-status.blocked {
            background: #fff0ef;
            color: #b54747;
        }

        .sm-tech-date {
            min-width: 115px;
            color: #77847b;
            line-height: 1.5;
        }

        .sm-tech-action-form {
            margin: 0;
        }

        .sm-tech-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            min-height: 33px;
            padding: 7px 10px;
            border: 1px solid transparent;
            border-radius: 8px;
            font-family: inherit;
            font-size: 10px;
            font-weight: 800;
            cursor: pointer;
            white-space: nowrap;
            transition: background .2s, border-color .2s;
        }

        .sm-tech-action svg {
            width: 13px;
            height: 13px;
        }

        .sm-tech-action.block {
            border-color: #f2d8d5;
            background: #fff5f4;
            color: #ad4242;
        }

        .sm-tech-action.block:hover {
            background: #ffe8e6;
            border-color: #eabfba;
        }

        .sm-tech-action.activate {
            border-color: #d4e9da;
            background: #f0f8f2;
            color: #237449;
        }

        .sm-tech-action.activate:hover {
            background: #e0f2e5;
            border-color: #b9ddc4;
        }

        /* Empty state */

        .sm-tech-empty {
            padding: 50px 20px;
            text-align: center;
        }

        .sm-tech-empty-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 55px;
            height: 55px;
            margin: 0 auto 15px;
            border-radius: 17px;
            background: #edf5ef;
            color: #176b43;
        }

        .sm-tech-empty-icon svg {
            width: 25px;
            height: 25px;
        }

        .sm-tech-empty h3 {
            margin: 0 0 7px;
            color: #294332;
            font-size: 14px;
        }

        .sm-tech-empty p {
            margin: 0;
            color: #8b978f;
            font-size: 11px;
        }

        /* Footer */

        .sm-tech-footer {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            margin-top: 23px;
            padding: 16px 2px 0;
            border-top: 1px solid #e5ebe7;
            color: #96a198;
            font-size: 10px;
        }

        .sm-tech-footer strong {
            color: #52705c;
        }

        /* Focus accessibility */

        .sm-tech-page button:focus-visible,
        .sm-tech-page input:focus-visible,
        .sm-tech-page a:focus-visible {
            outline: 3px solid rgba(23, 107, 67, .25);
            outline-offset: 3px;
        }

        /* Responsive */

        @media (max-width: 1050px) {
            .sm-tech-layout {
                grid-template-columns: 1fr;
            }

            .sm-tech-form-panel {
                max-width: none;
            }
        }

        @media (max-width: 700px) {
            .sm-tech-page {
                padding: 18px 13px;
            }

            .sm-tech-heading {
                align-items: flex-start;
                flex-direction: column;
                margin-top: 20px;
            }

            .sm-tech-heading-badge {
                align-self: flex-start;
            }

            .sm-tech-stats {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .sm-tech-stat {
                min-height: 120px;
                padding: 18px;
            }

            .sm-tech-stat-number {
                font-size: 30px;
            }

            .sm-tech-panel-header,
            .sm-tech-panel-body,
            .sm-tech-table-header {
                padding: 17px;
            }

            .sm-tech-table-caption {
                padding: 12px 17px;
            }

            .sm-tech-footer {
                flex-direction: column;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .sm-tech-page *,
            .sm-tech-page *::before,
            .sm-tech-page *::after {
                scroll-behavior: auto !important;
                transition-duration: .01ms !important;
            }
        }

    </style>

</head>

<body>



<div class="sm-tech-page">

    <div class="sm-tech-container">

        <!-- Shared admin navigation -->

        <?php
        require_once __DIR__ . "/../includes/navigation.php";
        ?>

        <!-- Notifications -->

        <?php if ($added): ?>

            <div class="sm-tech-alert success" role="status">

                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 6 9 17l-5-5"/>
                </svg>

                <div>
                    <?= smManageTechEscape(
                        smManageTechText(
                            "Technician account created successfully.",
                            "টেকনিশিয়ান অ্যাকাউন্ট সফলভাবে তৈরি হয়েছে।"
                        )
                    ) ?>
                </div>

            </div>

        <?php endif; ?>

        <?php if ($updated): ?>

            <div class="sm-tech-alert success" role="status">

                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 6 9 17l-5-5"/>
                </svg>

                <div>
                    <?= smManageTechEscape(
                        smManageTechText(
                            "Technician account status updated successfully.",
                            "টেকনিশিয়ানের অ্যাকাউন্টের অবস্থা সফলভাবে আপডেট হয়েছে।"
                        )
                    ) ?>
                </div>

            </div>

        <?php endif; ?>

        <?php if ($message !== ""): ?>

            <div
                class="sm-tech-alert <?= $messageType === "error" ? "error" : "success" ?>"
                role="<?= $messageType === "error" ? "alert" : "status" ?>"
            >

                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 8v4M12 16h.01"/>
                </svg>

                <div>
                    <?= smManageTechEscape($message) ?>
                </div>

            </div>

        <?php endif; ?>

        <!-- Statistics -->

        <section class="sm-tech-stats">

            <article class="sm-tech-stat">

                <div class="sm-tech-stat-top">

                    <div class="sm-tech-stat-label">
                        <?= smManageTechEscape(
                            smManageTechText(
                                "TOTAL TECHNICIANS",
                                "মোট টেকনিশিয়ান"
                            )
                        ) ?>
                    </div>

                    <div class="sm-tech-stat-icon">

                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8"
                             stroke-linecap="round" stroke-linejoin="round">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                            <circle cx="9" cy="7" r="4"/>
                            <path d="M19 8v6M22 11h-6"/>
                        </svg>

                    </div>

                </div>

                <div class="sm-tech-stat-number">
                    <?= number_format($totalTechnicians) ?>
                </div>

                <div class="sm-tech-stat-description">
                    <?= smManageTechEscape(
                        smManageTechText(
                            "All registered field technicians",
                            "সকল নিবন্ধিত ফিল্ড টেকনিশিয়ান"
                        )
                    ) ?>
                </div>

            </article>

            <article class="sm-tech-stat">

                <div class="sm-tech-stat-top">

                    <div class="sm-tech-stat-label">
                        <?= smManageTechEscape(
                            smManageTechText(
                                "ACTIVE TECHNICIANS",
                                "সক্রিয় টেকনিশিয়ান"
                            )
                        ) ?>
                    </div>

                    <div class="sm-tech-stat-icon">

                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8"
                             stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9"/>
                            <path d="m8 12 2.5 2.5L16 9"/>
                        </svg>

                    </div>

                </div>

                <div class="sm-tech-stat-number">
                    <?= number_format($activeTechnicians) ?>
                </div>

                <div class="sm-tech-stat-description">
                    <?= smManageTechEscape(
                        smManageTechText(
                            "Accounts currently enabled",
                            "বর্তমানে সক্রিয় অ্যাকাউন্ট"
                        )
                    ) ?>
                </div>

            </article>

            <article class="sm-tech-stat blocked">

                <div class="sm-tech-stat-top">

                    <div class="sm-tech-stat-label">
                        <?= smManageTechEscape(
                            smManageTechText(
                                "BLOCKED TECHNICIANS",
                                "ব্লক করা টেকনিশিয়ান"
                            )
                        ) ?>
                    </div>

                    <div class="sm-tech-stat-icon">

                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8"
                             stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9"/>
                            <path d="m9 9 6 6M15 9l-6 6"/>
                        </svg>

                    </div>

                </div>

                <div class="sm-tech-stat-number">
                    <?= number_format($blockedTechnicians) ?>
                </div>

                <div class="sm-tech-stat-description">
                    <?= smManageTechEscape(
                        smManageTechText(
                            "Accounts with access restricted",
                            "সীমাবদ্ধ অ্যাক্সেস থাকা অ্যাকাউন্ট"
                        )
                    ) ?>
                </div>

            </article>

        </section>

        <!-- Main content -->

        <section class="sm-tech-layout">

            <!-- Add technician form -->

            <article class="sm-tech-panel sm-tech-form-panel">

                <div class="sm-tech-panel-header">

                    <div class="sm-tech-panel-icon">

                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8"
                             stroke-linecap="round" stroke-linejoin="round">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                            <circle cx="9" cy="7" r="4"/>
                            <path d="M19 8v6M22 11h-6"/>
                        </svg>

                    </div>

                    <div>

                        <h2>
                            <?= smManageTechEscape(
                                smManageTechText(
                                    "Add New Technician",
                                    "নতুন টেকনিশিয়ান যোগ করুন"
                                )
                            ) ?>
                        </h2>

                        <p>
                            <?= smManageTechEscape(
                                smManageTechText(
                                    "Create a secure account for a new team member.",
                                    "নতুন টিম সদস্যের জন্য নিরাপদ অ্যাকাউন্ট তৈরি করুন।"
                                )
                            ) ?>
                        </p>

                    </div>

                </div>

                <div class="sm-tech-panel-body">

                    <form
                        method="POST"
                        action="<?= smManageTechEscape($pageActionUrl) ?>"
                        autocomplete="off"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= smManageTechEscape(
                                $_SESSION["manage_technicians_csrf"]
                            ) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="add"
                        >

                        <div class="sm-tech-form-group">

                            <label for="full_name">
                                <?= smManageTechEscape(
                                    smManageTechText(
                                        "Full Name",
                                        "পূর্ণ নাম"
                                    )
                                ) ?>

                                <span class="sm-tech-required">*</span>
                            </label>

                            <div class="sm-tech-input-wrap">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="8" r="4"/>
                                    <path d="M5 21v-2a7 7 0 0 1 14 0v2"/>
                                </svg>

                                <input
                                    type="text"
                                    id="full_name"
                                    name="full_name"
                                    value="<?= smManageTechEscape($fullName) ?>"
                                    placeholder="<?= smManageTechEscape(
                                        smManageTechText(
                                            "Enter technician's full name",
                                            "টেকনিশিয়ানের পূর্ণ নাম লিখুন"
                                        )
                                    ) ?>"
                                    maxlength="100"
                                    autocomplete="name"
                                    required
                                >

                            </div>

                        </div>

                        <div class="sm-tech-form-group">

                            <label for="email">
                                <?= smManageTechEscape(
                                    smManageTechText(
                                        "Email Address",
                                        "ইমেইল ঠিকানা"
                                    )
                                ) ?>

                                <span class="sm-tech-required">*</span>
                            </label>

                            <div class="sm-tech-input-wrap">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="5" width="18" height="14" rx="2"/>
                                    <path d="m3 7 9 6 9-6"/>
                                </svg>

                                <input
                                    type="email"
                                    id="email"
                                    name="email"
                                    value="<?= smManageTechEscape($email) ?>"
                                    placeholder="<?= smManageTechEscape(
                                        smManageTechText(
                                            "technician@example.com",
                                            "technician@example.com"
                                        )
                                    ) ?>"
                                    maxlength="150"
                                    autocomplete="email"
                                    required
                                >

                            </div>

                        </div>

                        <div class="sm-tech-form-group">

                            <label for="password">
                                <?= smManageTechEscape(
                                    smManageTechText(
                                        "Password",
                                        "পাসওয়ার্ড"
                                    )
                                ) ?>

                                <span class="sm-tech-required">*</span>
                            </label>

                            <div class="sm-tech-input-wrap">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="4" y="10" width="16" height="11" rx="2"/>
                                    <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                                    <path d="M12 14v3"/>
                                </svg>

                                <input
                                    type="password"
                                    id="password"
                                    name="password"
                                    placeholder="<?= smManageTechEscape(
                                        smManageTechText(
                                            "Create a secure password",
                                            "একটি নিরাপদ পাসওয়ার্ড তৈরি করুন"
                                        )
                                    ) ?>"
                                    minlength="8"
                                    autocomplete="new-password"
                                    required
                                >

                            </div>

                            <p class="sm-tech-form-hint">
                                <?= smManageTechEscape(
                                    smManageTechText(
                                        "Use at least 8 characters.",
                                        "কমপক্ষে ৮টি অক্ষর ব্যবহার করুন।"
                                    )
                                ) ?>
                            </p>

                        </div>

                        <div class="sm-tech-form-group">

                            <label for="confirm_password">
                                <?= smManageTechEscape(
                                    smManageTechText(
                                        "Confirm Password",
                                        "পাসওয়ার্ড নিশ্চিত করুন"
                                    )
                                ) ?>

                                <span class="sm-tech-required">*</span>
                            </label>

                            <div class="sm-tech-input-wrap">

                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8"
                                     stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="4" y="10" width="16" height="11" rx="2"/>
                                    <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                                    <path d="m9 15 2 2 4-4"/>
                                </svg>

                                <input
                                    type="password"
                                    id="confirm_password"
                                    name="confirm_password"
                                    placeholder="<?= smManageTechEscape(
                                        smManageTechText(
                                            "Enter the password again",
                                            "আবার পাসওয়ার্ড লিখুন"
                                        )
                                    ) ?>"
                                    minlength="8"
                                    autocomplete="new-password"
                                    required
                                >

                            </div>

                        </div>

                        <button
                            type="submit"
                            class="sm-tech-submit"
                        >

                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2"
                                 stroke-linecap="round" stroke-linejoin="round">
                                <path d="M12 5v14M5 12h14"/>
                            </svg>

                            <?= smManageTechEscape(
                                smManageTechText(
                                    "Create Technician Account",
                                    "টেকনিশিয়ান অ্যাকাউন্ট তৈরি করুন"
                                )
                            ) ?>

                        </button>

                    </form>

                    <div class="sm-tech-security-note">

                        <svg viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.8"
                             stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>
                            <path d="m9 12 2 2 4-4"/>
                        </svg>

                        <span>
                            <?= smManageTechEscape(
                                smManageTechText(
                                    "Technician passwords are securely hashed before being stored.",
                                    "সংরক্ষণের আগে টেকনিশিয়ানের পাসওয়ার্ড নিরাপদভাবে হ্যাশ করা হয়।"
                                )
                            ) ?>
                        </span>

                    </div>

                </div>

            </article>

            <!-- Technician list -->

            <article class="sm-tech-panel">

                <div class="sm-tech-table-header">

                    <div class="sm-tech-table-title">

                        <h2>
                            <?= smManageTechEscape(
                                smManageTechText(
                                    "Technician Directory",
                                    "টেকনিশিয়ান তালিকা"
                                )
                            ) ?>
                        </h2>

                        <span class="sm-tech-count">
                            <?= number_format($totalTechnicians) ?>
                        </span>

                    </div>

                </div>

                <div class="sm-tech-table-caption">
                    <?= smManageTechEscape(
                        smManageTechText(
                            "Review technician accounts and manage their access.",
                            "টেকনিশিয়ান অ্যাকাউন্ট দেখুন এবং তাদের অ্যাক্সেস পরিচালনা করুন।"
                        )
                    ) ?>
                </div>

                <?php if (!$listError && !empty($technicians)): ?>

                    <div class="sm-tech-table-wrap">

                        <table class="sm-tech-table">

                            <thead>

                                <tr>

                                    <th>
                                        <?= smManageTechEscape(
                                            smManageTechText(
                                                "Technician",
                                                "টেকনিশিয়ান"
                                            )
                                        ) ?>
                                    </th>

                                    <th>
                                        <?= smManageTechEscape(
                                            smManageTechText(
                                                "Email",
                                                "ইমেইল"
                                            )
                                        ) ?>
                                    </th>

                                    <th>
                                        <?= smManageTechEscape(
                                            smManageTechText(
                                                "Status",
                                                "অবস্থা"
                                            )
                                        ) ?>
                                    </th>

                                    <th>
                                        <?= smManageTechEscape(
                                            smManageTechText(
                                                "Registered",
                                                "নিবন্ধন"
                                            )
                                        ) ?>
                                    </th>

                                    <th>
                                        <?= smManageTechEscape(
                                            smManageTechText(
                                                "Action",
                                                "কার্যক্রম"
                                            )
                                        ) ?>
                                    </th>

                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($technicians as $technician): ?>

                                    <?php

                                    $technicianId = (int)(
                                        $technician["id"] ?? 0
                                    );

                                    $technicianName = trim(
                                        (string)(
                                            $technician["full_name"] ?? ""
                                        )
                                    );

                                    $technicianEmail = (string)(
                                        $technician["email"] ?? ""
                                    );

                                    $technicianStatus = (string)(
                                        $technician["status"] ?? ""
                                    );

                                    $statusClass = (
                                        $technicianStatus === "active"
                                    )
                                        ? "active"
                                        : "blocked";

                                    $initial = function_exists("mb_substr")
                                        ? mb_substr(
                                            $technicianName,
                                            0,
                                            1,
                                            "UTF-8"
                                        )
                                        : substr($technicianName, 0, 1);

                                    ?>

                                    <tr>

                                        <td>

                                            <div class="sm-tech-person">

                                                <div class="sm-tech-avatar">
                                                    <?= smManageTechEscape($initial) ?>
                                                </div>

                                                <div>

                                                    <div class="sm-tech-person-name">
                                                        <?= smManageTechEscape(
                                                            $technicianName
                                                        ) ?>
                                                    </div>

                                                    <div class="sm-tech-person-id">
                                                        #<?= $technicianId ?>
                                                    </div>

                                                </div>

                                            </div>

                                        </td>

                                        <td>
                                            <span class="sm-tech-email">
                                                <?= smManageTechEscape(
                                                    $technicianEmail
                                                ) ?>
                                            </span>
                                        </td>

                                        <td>

                                            <span class="sm-tech-status <?= $statusClass ?>">
                                                <?= smManageTechEscape(
                                                    smManageTechStatus(
                                                        $technicianStatus
                                                    )
                                                ) ?>
                                            </span>

                                        </td>

                                        <td>
                                            <span class="sm-tech-date">
                                                <?= smManageTechEscape(
                                                    smManageTechDate(
                                                        $technician["created_at"] ?? null
                                                    )
                                                ) ?>
                                            </span>
                                        </td>

                                        <td>

                                            <form
                                                method="POST"
                                                action="<?= smManageTechEscape(
                                                    $pageActionUrl
                                                ) ?>"
                                                class="sm-tech-action-form"
                                                onsubmit="return confirm(<?= smManageTechEscape(
                                                    json_encode(
                                                        $confirmationMessage,
                                                        JSON_HEX_TAG |
                                                        JSON_HEX_APOS |
                                                        JSON_HEX_AMP |
                                                        JSON_HEX_QUOT
                                                    )
                                                ) ?>);"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= smManageTechEscape(
                                                        $_SESSION["manage_technicians_csrf"]
                                                    ) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="status"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="technician_id"
                                                    value="<?= $technicianId ?>"
                                                >

                                                <?php if ($technicianStatus === "active"): ?>

                                                    <input
                                                        type="hidden"
                                                        name="status"
                                                        value="blocked"
                                                    >

                                                    <button
                                                        type="submit"
                                                        class="sm-tech-action block"
                                                    >

                                                        <svg viewBox="0 0 24 24" fill="none"
                                                             stroke="currentColor" stroke-width="2"
                                                             stroke-linecap="round" stroke-linejoin="round">
                                                            <circle cx="12" cy="12" r="9"/>
                                                            <path d="m9 9 6 6M15 9l-6 6"/>
                                                        </svg>

                                                        <?= smManageTechEscape(
                                                            smManageTechText(
                                                                "Block",
                                                                "ব্লক"
                                                            )
                                                        ) ?>

                                                    </button>

                                                <?php else: ?>

                                                    <input
                                                        type="hidden"
                                                        name="status"
                                                        value="active"
                                                    >

                                                    <button
                                                        type="submit"
                                                        class="sm-tech-action activate"
                                                    >

                                                        <svg viewBox="0 0 24 24" fill="none"
                                                             stroke="currentColor" stroke-width="2"
                                                             stroke-linecap="round" stroke-linejoin="round">
                                                            <path d="M20 6 9 17l-5-5"/>
                                                        </svg>

                                                        <?= smManageTechEscape(
                                                            smManageTechText(
                                                                "Activate",
                                                                "সক্রিয়"
                                                            )
                                                        ) ?>

                                                    </button>

                                                <?php endif; ?>

                                            </form>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php elseif (!$listError): ?>

                    <div class="sm-tech-empty">

                        <div class="sm-tech-empty-icon">

                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="1.7"
                                 stroke-linecap="round" stroke-linejoin="round">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                                <circle cx="9" cy="7" r="4"/>
                                <path d="M19 8v6M22 11h-6"/>
                            </svg>

                        </div>

                        <h3>
                            <?= smManageTechEscape(
                                smManageTechText(
                                    "No technicians yet",
                                    "এখনো কোনো টেকনিশিয়ান নেই"
                                )
                            ) ?>
                        </h3>

                        <p>
                            <?= smManageTechEscape(
                                smManageTechText(
                                    "Create your first technician account using the form.",
                                    "ফর্ম ব্যবহার করে আপনার প্রথম টেকনিশিয়ান অ্যাকাউন্ট তৈরি করুন।"
                                )
                            ) ?>
                        </p>

                    </div>

                <?php endif; ?>

            </article>

        </section>

        <!-- Footer -->

        <footer class="sm-tech-footer">

            <span>
                <strong>SolarMan</strong>
                &nbsp;·&nbsp;
                <?= smManageTechEscape(
                    smManageTechText(
                        "Technician Administration",
                        "টেকনিশিয়ান ব্যবস্থাপনা"
                    )
                ) ?>
            </span>

            <span>
                <?= smManageTechEscape(
                    smManageTechText(
                        "Secure team access management",
                        "নিরাপদ টিম অ্যাক্সেস ব্যবস্থাপনা"
                    )
                ) ?>
            </span>

        </footer>

    </div>

</div>

</body>
</html>
