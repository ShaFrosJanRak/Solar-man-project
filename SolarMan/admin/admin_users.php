<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SolarMan - Premium Admin Customer Management
|--------------------------------------------------------------------------
| Preserved functionality:
| - Admin-only access
| - Customer account management
| - Activate / Block customers
| - Revoke remember-me tokens when blocking
| - CSRF protection
| - Search by name or email
| - Filter by account status
| - Pagination
| - Secure database transactions
| - English / Bangla language support
|--------------------------------------------------------------------------
*/

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation and output helpers
// ---------------------------------------------------------

function usersText(string $english, string $bangla): string
{
    return languageText($english, $bangla);
}

function usersEscape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}

function usersStatusText(string $status): string
{
    $translations = [
        "active" => "সক্রিয়",
        "blocked" => "ব্লক করা"
    ];

    return languageText(
        ucfirst($status),
        $translations[$status] ?? ucfirst($status)
    );
}

function usersPaginationUrl(
    int $page,
    string $search,
    string $status,
    string $lang
): string {
    return "/SolarMan/admin/admin_users.php?" . http_build_query([
        "lang" => $lang,
        "search" => $search,
        "status" => $status,
        "page" => $page
    ]);
}

// ---------------------------------------------------------
// URLs
// ---------------------------------------------------------

$adminDashboard = "/SolarMan/admin/admin.php?lang=" . rawurlencode($lang);
$usersUrl = "/SolarMan/admin/admin_users.php?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// CSRF
// ---------------------------------------------------------

if (
    !isset($_SESSION["admin_users_csrf"]) ||
    !is_string($_SESSION["admin_users_csrf"]) ||
    $_SESSION["admin_users_csrf"] === ""
) {
    $_SESSION["admin_users_csrf"] = bin2hex(random_bytes(32));
}

// ---------------------------------------------------------
// Initial values
// ---------------------------------------------------------

$message = "";
$messageType = "success";

$users = [];

$totalUsers = 0;
$activeUsers = 0;
$blockedUsers = 0;

$filteredUsers = 0;
$totalPages = 1;
$currentPage = 1;

// ---------------------------------------------------------
// Handle account status updates
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        $token === "" ||
        !hash_equals($_SESSION["admin_users_csrf"], $token)
    ) {
        http_response_code(403);

        $message = usersText(
            "Your request could not be verified. Refresh the page and try again.",
            "আপনার অনুরোধ যাচাই করা যায়নি। পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

        $messageType = "error";

    } else {

        $targetUserId = filter_var(
            $_POST["user_id"] ?? null,
            FILTER_VALIDATE_INT
        );

        $newStatus = $_POST["status"] ?? "";

        if (
            $targetUserId === false ||
            $targetUserId === null ||
            $targetUserId <= 0 ||
            !is_string($newStatus) ||
            !in_array($newStatus, ["active", "blocked"], true)
        ) {
            $message = usersText(
                "Invalid customer information.",
                "গ্রাহকের তথ্য সঠিক নয়।"
            );

            $messageType = "error";

        } else {

            try {

                $pdo->beginTransaction();

                $checkStmt = $pdo->prepare("
                    SELECT id, status
                    FROM users
                    WHERE id = ?
                      AND role = 'user'
                    LIMIT 1
                    FOR UPDATE
                ");

                $checkStmt->execute([$targetUserId]);

                $targetUser = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$targetUser) {

                    $pdo->rollBack();

                    $message = usersText(
                        "Customer account not found.",
                        "গ্রাহকের অ্যাকাউন্ট খুঁজে পাওয়া যায়নি।"
                    );

                    $messageType = "error";

                } elseif ($targetUser["status"] === $newStatus) {

                    $pdo->rollBack();

                    header("Location: " . $usersUrl . "&unchanged=1");
                    exit;

                } else {

                    $updateStmt = $pdo->prepare("
                        UPDATE users
                        SET status = ?
                        WHERE id = ?
                          AND role = 'user'
                    ");

                    $updateStmt->execute([
                        $newStatus,
                        $targetUserId
                    ]);

                    // Revoke remembered-device tokens when blocking.
                    if ($newStatus === "blocked") {

                        $deleteTokensStmt = $pdo->prepare("
                            DELETE FROM user_remember_tokens
                            WHERE user_id = ?
                        ");

                        $deleteTokensStmt->execute([$targetUserId]);
                    }

                    $pdo->commit();

                    // Rotate the CSRF token after a successful update.
                    $_SESSION["admin_users_csrf"] = bin2hex(random_bytes(32));

                    header("Location: " . $usersUrl . "&updated=1");
                    exit;
                }

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "[SolarMan Customer Management] " .
                    $exception->getMessage()
                );

                $message = usersText(
                    "Unable to update this customer account. Please try again.",
                    "গ্রাহকের অ্যাকাউন্ট আপডেট করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );

                $messageType = "error";
            }
        }
    }
}

// ---------------------------------------------------------
// Search and filter
// ---------------------------------------------------------

$searchInput = $_GET["search"] ?? "";

$search = is_string($searchInput)
    ? trim($searchInput)
    : "";

if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}

$statusInput = $_GET["status"] ?? "";

$statusFilter = is_string($statusInput)
    ? $statusInput
    : "";

if (!in_array($statusFilter, ["", "active", "blocked"], true)) {
    $statusFilter = "";
}

// ---------------------------------------------------------
// Pagination
// ---------------------------------------------------------

$perPage = 10;

$pageInput = filter_var(
    $_GET["page"] ?? 1,
    FILTER_VALIDATE_INT
);

$currentPage = (
    $pageInput !== false &&
    $pageInput !== null &&
    $pageInput > 0
) ? $pageInput : 1;

// ---------------------------------------------------------
// Fetch dashboard statistics and customer records
// ---------------------------------------------------------

try {

    $statsStmt = $pdo->query("
        SELECT
            COUNT(*) AS total_users,
            COALESCE(SUM(status = 'active'), 0) AS active_users,
            COALESCE(SUM(status = 'blocked'), 0) AS blocked_users
        FROM users
        WHERE role = 'user'
    ");

    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

    $totalUsers = (int)($stats["total_users"] ?? 0);
    $activeUsers = (int)($stats["active_users"] ?? 0);
    $blockedUsers = (int)($stats["blocked_users"] ?? 0);

    $where = ["role = 'user'"];
    $params = [];

    if ($search !== "") {

        $where[] = "(
            full_name LIKE ?
            OR email LIKE ?
        )";

        $searchTerm = "%" . $search . "%";

        $params[] = $searchTerm;
        $params[] = $searchTerm;
    }

    if ($statusFilter !== "") {

        $where[] = "status = ?";
        $params[] = $statusFilter;
    }

    $whereSql = implode(" AND ", $where);

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM users
        WHERE {$whereSql}
    ");

    $countStmt->execute($params);

    $filteredUsers = (int)$countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int)ceil($filteredUsers / $perPage)
    );

    $currentPage = min($currentPage, $totalPages);

    $offset = ($currentPage - 1) * $perPage;

    $sql = "
        SELECT
            id,
            full_name,
            email,
            status,
            created_at
        FROM users
        WHERE {$whereSql}
        ORDER BY id DESC
        LIMIT {$perPage}
        OFFSET {$offset}
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log(
        "[SolarMan Customer Fetch Error] " .
        $exception->getMessage()
    );

    $users = [];

    $message = usersText(
        "Unable to load customer records. Please check the database connection.",
        "গ্রাহকের তথ্য লোড করা সম্ভব হয়নি। অনুগ্রহ করে ডেটাবেস সংযোগ পরীক্ষা করুন।"
    );

    $messageType = "error";

    $filteredUsers = 0;
    $totalPages = 1;
    $currentPage = 1;
}

// ---------------------------------------------------------
// Page notification states
// ---------------------------------------------------------

$updated = isset($_GET["updated"]) && $_GET["updated"] === "1";
$unchanged = isset($_GET["unchanged"]) && $_GET["unchanged"] === "1";

$languageCode = ($lang === "en") ? "en" : "bn";

?>

<!DOCTYPE html>
<html lang="<?= usersEscape($languageCode) ?>">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta
        name="description"
        content="<?= usersEscape(usersText(
            "Manage customer accounts, search registrations and control account access.",
            "গ্রাহকের অ্যাকাউন্ট পরিচালনা, নিবন্ধন অনুসন্ধান এবং অ্যাকাউন্টের প্রবেশাধিকার নিয়ন্ত্রণ করুন।"
        )) ?>"
    >

    <meta name="theme-color" content="#f5f8f6">

    <title>
        <?= usersEscape(usersText(
            "Customer Management | SolarMan Admin",
            "গ্রাহক ব্যবস্থাপনা | SolarMan Admin"
        )) ?>
    </title>

    <link
        rel="icon"
        type="image/png"
        href="/SolarMan/assets/images/solarman-logo.png"
    >


    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >

    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <style>

        :root {
            --users-green: #176b43;
            --users-green-dark: #105333;
            --users-green-light: #eaf5ee;
            --users-text: #1d3026;
            --users-muted: #718078;
            --users-border: #e7ede9;
            --users-surface: #ffffff;
            --users-background: #f5f8f6;
            --users-red: #bd3c3c;
            --users-red-light: #fff0ef;
            --users-shadow: 0 8px 28px rgba(25, 55, 38, .055);
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
        }

        body {
            margin: 0;
            padding: 24px;
            background: var(--users-background);
            color: var(--users-text);
            font-family: "DM Sans", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        button,
        input,
        select {
            font: inherit;
        }

        a {
            text-decoration: none;
        }

        .users-page {
            width: 100%;
            max-width: 1480px;
            margin: 0 auto;
        }

        /* -------------------------------------------------
           Page heading
        ------------------------------------------------- */

        .users-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            gap: 20px;
            margin: 30px 0 25px;
        }

        .users-heading-main {
            min-width: 0;
        }

        .users-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
            color: var(--users-green);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .users-eyebrow::before {
            content: "";
            width: 22px;
            height: 2px;
            border-radius: 5px;
            background: var(--users-green);
        }

        .users-heading h1 {
            margin: 0;
            color: #183a29;
            font-family: "Manrope", Arial, sans-serif;
            font-size: clamp(27px, 3vw, 36px);
            font-weight: 800;
            letter-spacing: -1.1px;
            line-height: 1.2;
        }

        .users-heading p {
            max-width: 680px;
            margin: 10px 0 0;
            color: var(--users-muted);
            font-size: 14px;
            line-height: 1.7;
        }

        .users-heading-side {
            display: flex;
            align-items: center;
            gap: 9px;
            flex-shrink: 0;
        }

        .users-live-indicator {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 13px;
            border: 1px solid #dcebe1;
            border-radius: 30px;
            background: #f0f8f2;
            color: #286b46;
            font-size: 12px;
            font-weight: 700;
        }

        .users-live-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #2e9c5e;
            box-shadow: 0 0 0 4px rgba(46, 156, 94, .10);
        }

        /* -------------------------------------------------
           Alerts
        ------------------------------------------------- */

        .users-alert {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin: 18px 0;
            padding: 15px 17px;
            border: 1px solid;
            border-radius: 12px;
            font-size: 13px;
            line-height: 1.6;
        }

        .users-alert-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 28px;
            height: 28px;
            flex-shrink: 0;
            border-radius: 9px;
            font-size: 15px;
            font-weight: 800;
        }

        .users-alert.success {
            color: #176b43;
            border-color: #cde8d5;
            background: #eff9f1;
        }

        .users-alert.success .users-alert-icon {
            background: #d9f0df;
        }

        .users-alert.error {
            color: #a12c2c;
            border-color: #f1d1cf;
            background: #fff3f2;
        }

        .users-alert.error .users-alert-icon {
            background: #ffe3e0;
        }

        /* -------------------------------------------------
           Statistics cards
        ------------------------------------------------- */

        .users-stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
            margin: 25px 0;
        }

        .users-stat-card {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            min-width: 0;
            padding: 23px;
            overflow: hidden;
            border: 1px solid var(--users-border);
            border-radius: 17px;
            background: var(--users-surface);
            box-shadow: var(--users-shadow);
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .users-stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 13px 32px rgba(25, 55, 38, .09);
        }

        .users-stat-card::after {
            position: absolute;
            right: -30px;
            bottom: -48px;
            width: 125px;
            height: 125px;
            border-radius: 50%;
            background: var(--stat-soft);
            content: "";
            opacity: .7;
        }

        .users-stat-content {
            position: relative;
            z-index: 1;
            min-width: 0;
        }

        .users-stat-label {
            margin-bottom: 11px;
            color: var(--users-muted);
            font-size: 12px;
            font-weight: 700;
        }

        .users-stat-number {
            color: #1b3929;
            font-family: "Manrope", Arial, sans-serif;
            font-size: clamp(27px, 3vw, 35px);
            font-weight: 800;
            letter-spacing: -1px;
            line-height: 1.1;
        }

        .users-stat-note {
            margin-top: 8px;
            color: #849188;
            font-size: 11px;
        }

        .users-stat-icon {
            position: relative;
            z-index: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            width: 49px;
            height: 49px;
            flex-shrink: 0;
            border-radius: 15px;
            background: var(--stat-soft);
            color: var(--stat-color);
        }

        .users-stat-icon svg {
            width: 23px;
            height: 23px;
        }

        .users-stat-total {
            --stat-color: #176b43;
            --stat-soft: #e8f4ec;
        }

        .users-stat-active {
            --stat-color: #21834e;
            --stat-soft: #e8f6ec;
        }

        .users-stat-blocked {
            --stat-color: #bd3c3c;
            --stat-soft: #fff0ef;
        }

        /* -------------------------------------------------
           Main management panel
        ------------------------------------------------- */

        .users-panel {
            margin-top: 25px;
            overflow: hidden;
            border: 1px solid var(--users-border);
            border-radius: 18px;
            background: var(--users-surface);
            box-shadow: var(--users-shadow);
        }

        .users-panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            padding: 23px 24px;
            border-bottom: 1px solid var(--users-border);
        }

        .users-panel-title {
            margin: 0;
            color: #203b2c;
            font-family: "Manrope", Arial, sans-serif;
            font-size: 17px;
            font-weight: 800;
        }

        .users-panel-description {
            margin: 5px 0 0;
            color: var(--users-muted);
            font-size: 12px;
        }

        .users-total-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 34px;
            height: 30px;
            padding: 0 10px;
            border: 1px solid #dcebe1;
            border-radius: 20px;
            background: #f0f8f2;
            color: var(--users-green);
            font-size: 12px;
            font-weight: 800;
        }

        /* -------------------------------------------------
           Search and filters
        ------------------------------------------------- */

        .users-filters {
            display: grid;
            grid-template-columns: minmax(220px, 1fr) 190px auto auto;
            gap: 11px;
            padding: 20px 24px;
            border-bottom: 1px solid var(--users-border);
            background: #fcfdfc;
        }

        .users-search-wrap {
            position: relative;
            min-width: 0;
        }

        .users-search-icon {
            position: absolute;
            top: 50%;
            left: 14px;
            width: 17px;
            height: 17px;
            color: #87958c;
            transform: translateY(-50%);
            pointer-events: none;
        }

        .users-search-input,
        .users-status-select {
            width: 100%;
            height: 45px;
            border: 1px solid #dfe7e2;
            border-radius: 10px;
            outline: none;
            background: #fff;
            color: #263b2f;
            font-size: 13px;
            transition: border-color .2s ease, box-shadow .2s ease;
        }

        .users-search-input {
            padding: 0 14px 0 42px;
        }

        .users-status-select {
            padding: 0 13px;
            cursor: pointer;
        }

        .users-search-input::placeholder {
            color: #9aa69f;
        }

        .users-search-input:focus,
        .users-status-select:focus {
            border-color: #5c9b73;
            box-shadow: 0 0 0 3px rgba(23, 107, 67, .09);
        }

        .users-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 45px;
            padding: 0 18px;
            border: 1px solid transparent;
            border-radius: 10px;
            cursor: pointer;
            font-size: 12px;
            font-weight: 800;
            white-space: nowrap;
            transition: background .2s ease, transform .2s ease;
        }

        .users-btn svg {
            width: 16px;
            height: 16px;
        }

        .users-btn-primary {
            background: var(--users-green);
            color: #fff;
        }

        .users-btn-primary:hover {
            background: var(--users-green-dark);
            transform: translateY(-1px);
        }

        .users-btn-secondary {
            border-color: #dfe7e2;
            background: #fff;
            color: #52645a;
        }

        .users-btn-secondary:hover {
            background: #f1f6f2;
        }

        /* -------------------------------------------------
           Results toolbar
        ------------------------------------------------- */

        .users-results-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 16px 24px;
        }

        .users-results-text {
            color: #7b8981;
            font-size: 12px;
        }

        .users-results-text strong {
            color: #30483a;
            font-weight: 800;
        }

        .users-filter-active {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: var(--users-green);
            font-size: 11px;
            font-weight: 700;
        }

        /* -------------------------------------------------
           Customer table
        ------------------------------------------------- */

        .users-table-wrap {
            width: 100%;
            overflow-x: auto;
            border-top: 1px solid var(--users-border);
        }

        .users-table {
            width: 100%;
            min-width: 900px;
            border-collapse: collapse;
        }

        .users-table thead th {
            padding: 14px 17px;
            background: #f7faf8;
            color: #77867d;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .8px;
            text-align: left;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .users-table tbody td {
            padding: 16px 17px;
            border-top: 1px solid #edf1ee;
            color: #405247;
            font-size: 12px;
            vertical-align: middle;
        }

        .users-table tbody tr {
            transition: background .15s ease;
        }

        .users-table tbody tr:hover {
            background: #fbfdfb;
        }

        .users-id {
            color: #8b9890;
            font-size: 11px;
            font-weight: 700;
        }

        .users-customer {
            display: flex;
            align-items: center;
            gap: 11px;
            min-width: 190px;
        }

        .users-avatar {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 39px;
            height: 39px;
            flex-shrink: 0;
            border: 1px solid #dcebe1;
            border-radius: 12px;
            background: linear-gradient(145deg, #e8f5ec, #d9ebdf);
            color: #176b43;
            font-size: 14px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .users-customer-name {
            max-width: 220px;
            overflow: hidden;
            color: #253d2e;
            font-size: 12px;
            font-weight: 800;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .users-customer-label {
            margin-top: 4px;
            color: #9aa69f;
            font-size: 10px;
        }

        .users-email {
            color: #617168;
            overflow-wrap: anywhere;
        }

        .users-status {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 7px 10px;
            border: 1px solid transparent;
            border-radius: 30px;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .users-status::before {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
            content: "";
        }

        .users-status.active {
            border-color: #d6ecdd;
            background: #eff8f1;
            color: #23834d;
        }

        .users-status.blocked {
            border-color: #f2d9d6;
            background: #fff3f1;
            color: #bd3c3c;
        }

        .users-date {
            color: #77867d;
            font-size: 11px;
            white-space: nowrap;
        }

        .users-action-form {
            margin: 0;
        }

        .users-action-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-height: 34px;
            padding: 0 12px;
            border: 1px solid transparent;
            border-radius: 8px;
            cursor: pointer;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
            transition: background .2s ease, transform .2s ease;
        }

        .users-action-btn svg {
            width: 14px;
            height: 14px;
        }

        .users-action-btn.block {
            border-color: #f2d9d6;
            background: #fff5f4;
            color: #b33b37;
        }

        .users-action-btn.block:hover {
            background: #ffe8e5;
            transform: translateY(-1px);
        }

        .users-action-btn.activate {
            border-color: #d4e9da;
            background: #eff8f1;
            color: #176b43;
        }

        .users-action-btn.activate:hover {
            background: #e0f2e5;
            transform: translateY(-1px);
        }

        /* -------------------------------------------------
           Empty state
        ------------------------------------------------- */

        .users-empty {
            padding: 58px 20px;
            text-align: center;
        }

        .users-empty-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 58px;
            height: 58px;
            margin: 0 auto 16px;
            border-radius: 18px;
            background: #edf5ef;
            color: #4d8b64;
        }

        .users-empty-icon svg {
            width: 27px;
            height: 27px;
        }

        .users-empty h3 {
            margin: 0 0 7px;
            color: #30483a;
            font-size: 15px;
            font-weight: 800;
        }

        .users-empty p {
            margin: 0;
            color: #849188;
            font-size: 12px;
        }

        /* -------------------------------------------------
           Pagination
        ------------------------------------------------- */

        .users-pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            padding: 19px 24px;
            border-top: 1px solid var(--users-border);
        }

        .users-pagination-info {
            color: #849188;
            font-size: 11px;
        }

        .users-pagination-controls {
            display: flex;
            align-items: center;
            gap: 7px;
        }

        .users-page-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 34px;
            padding: 0 12px;
            border: 1px solid #e0e8e3;
            border-radius: 8px;
            background: #fff;
            color: #52645a;
            font-size: 11px;
            font-weight: 700;
            transition: background .2s ease;
        }

        .users-page-link:hover {
            background: #eff6f1;
            color: var(--users-green);
        }

        .users-page-link.current {
            border-color: var(--users-green);
            background: var(--users-green);
            color: #fff;
        }

        .users-page-link.disabled {
            background: #f6f8f6;
            color: #b0bab3;
            cursor: not-allowed;
        }

        /* -------------------------------------------------
           Footer note
        ------------------------------------------------- */

        .users-security-note {
            display: flex;
            align-items: center;
            gap: 9px;
            margin: 18px 2px 5px;
            color: #8b9890;
            font-size: 11px;
            line-height: 1.6;
        }

        .users-security-note svg {
            width: 15px;
            height: 15px;
            flex-shrink: 0;
            color: #5b9770;
        }

        /* -------------------------------------------------
           Accessibility
        ------------------------------------------------- */

        .users-page button:focus-visible,
        .users-page a:focus-visible,
        .users-page input:focus-visible,
        .users-page select:focus-visible {
            outline: 3px solid rgba(23, 107, 67, .22);
            outline-offset: 3px;
        }

        /* -------------------------------------------------
           Responsive layout
        ------------------------------------------------- */

        @media (max-width: 900px) {

            body {
                padding: 18px;
            }

            .users-filters {
                grid-template-columns: minmax(0, 1fr) 180px;
            }

            .users-filters .users-btn {
                width: 100%;
            }
        }

        @media (max-width: 650px) {

            body {
                padding: 12px;
            }

            .users-heading {
                align-items: flex-start;
                flex-direction: column;
                margin-top: 23px;
            }

            .users-heading-side {
                width: 100%;
            }

            .users-stats {
                grid-template-columns: 1fr;
                gap: 11px;
                margin: 18px 0;
            }

            .users-stat-card {
                padding: 18px;
            }

            .users-stat-number {
                font-size: 29px;
            }

            .users-panel {
                border-radius: 14px;
            }

            .users-panel-header {
                padding: 18px;
            }

            .users-filters {
                grid-template-columns: 1fr;
                padding: 16px;
            }

            .users-results-toolbar {
                align-items: flex-start;
                flex-direction: column;
                padding: 15px 17px;
            }

            .users-pagination {
                align-items: flex-start;
                flex-direction: column;
                padding: 17px;
            }

            .users-pagination-controls {
                width: 100%;
                flex-wrap: wrap;
            }

            .users-page-link {
                flex: 1;
            }

            .users-security-note {
                align-items: flex-start;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                transition-duration: .01ms !important;
            }
        }

    </style>

</head>

<body>



<div class="users-page">

    <!-- Shared SolarMan navigation -->
    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>



    <!-- Feedback messages -->
    <?php if ($updated): ?>

        <div class="users-alert success" role="status">
            <span class="users-alert-icon">✓</span>
            <div>
                <strong>
                    <?= usersEscape(usersText(
                        "Account updated successfully.",
                        "অ্যাকাউন্ট সফলভাবে আপডেট হয়েছে।"
                    )) ?>
                </strong>
                <div>
                    <?= usersEscape(usersText(
                        "The customer's account status has been changed.",
                        "গ্রাহকের অ্যাকাউন্টের অবস্থা পরিবর্তন করা হয়েছে।"
                    )) ?>
                </div>
            </div>
        </div>

    <?php endif; ?>

    <?php if ($unchanged): ?>

        <div class="users-alert success" role="status">
            <span class="users-alert-icon">✓</span>
            <div>
                <strong>
                    <?= usersEscape(usersText(
                        "No changes were necessary.",
                        "কোনো পরিবর্তনের প্রয়োজন হয়নি।"
                    )) ?>
                </strong>
                <div>
                    <?= usersEscape(usersText(
                        "The customer already has the selected account status.",
                        "গ্রাহকের অ্যাকাউন্টে নির্বাচিত অবস্থাটি আগে থেকেই রয়েছে।"
                    )) ?>
                </div>
            </div>
        </div>

    <?php endif; ?>

    <?php if ($message !== ""): ?>

        <div
            class="users-alert <?= usersEscape($messageType) ?>"
            role="alert"
        >
            <span class="users-alert-icon">
                <?= $messageType === "error" ? "!" : "✓" ?>
            </span>
            <div><?= usersEscape($message) ?></div>
        </div>

    <?php endif; ?>

    <!-- Customer statistics -->
    <section class="users-stats">

        <article class="users-stat-card users-stat-total">

            <div class="users-stat-content">

                <div class="users-stat-label">
                    <?= usersEscape(usersText(
                        "TOTAL CUSTOMERS",
                        "মোট গ্রাহক"
                    )) ?>
                </div>

                <div class="users-stat-number">
                    <?= number_format($totalUsers) ?>
                </div>

                <div class="users-stat-note">
                    <?= usersEscape(usersText(
                        "All registered customer accounts",
                        "সকল নিবন্ধিত গ্রাহক অ্যাকাউন্ট"
                    )) ?>
                </div>

            </div>

            <div class="users-stat-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                    <circle cx="10" cy="7" r="4"/>
                    <path d="M20 21v-2a4 4 0 0 0-3-3.87"/>
                    <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
            </div>

        </article>

        <article class="users-stat-card users-stat-active">

            <div class="users-stat-content">

                <div class="users-stat-label">
                    <?= usersEscape(usersText(
                        "ACTIVE ACCOUNTS",
                        "সক্রিয় অ্যাকাউন্ট"
                    )) ?>
                </div>

                <div class="users-stat-number">
                    <?= number_format($activeUsers) ?>
                </div>

                <div class="users-stat-note">
                    <?= usersEscape(usersText(
                        "Customers with account access",
                        "অ্যাকাউন্ট ব্যবহারের অনুমতিপ্রাপ্ত গ্রাহক"
                    )) ?>
                </div>

            </div>

            <div class="users-stat-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 7 10 17l-5-5"/>
                    <circle cx="12" cy="12" r="10"/>
                </svg>
            </div>

        </article>

        <article class="users-stat-card users-stat-blocked">

            <div class="users-stat-content">

                <div class="users-stat-label">
                    <?= usersEscape(usersText(
                        "BLOCKED ACCOUNTS",
                        "ব্লক করা অ্যাকাউন্ট"
                    )) ?>
                </div>

                <div class="users-stat-number">
                    <?= number_format($blockedUsers) ?>
                </div>

                <div class="users-stat-note">
                    <?= usersEscape(usersText(
                        "Customers with restricted access",
                        "সীমাবদ্ধ প্রবেশাধিকার থাকা গ্রাহক"
                    )) ?>
                </div>

            </div>

            <div class="users-stat-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="m15 9-6 6"/>
                    <path d="m9 9 6 6"/>
                </svg>
            </div>

        </article>

    </section>

    <!-- Customer management panel -->
    <section class="users-panel">

        <div class="users-panel-header">

            <div>
                <h2 class="users-panel-title">
                    <?= usersEscape(usersText(
                        "Registered Customers",
                        "নিবন্ধিত গ্রাহক"
                    )) ?>
                </h2>

                <p class="users-panel-description">
                    <?= usersEscape(usersText(
                        "Search, review and manage customer account access.",
                        "গ্রাহকের অ্যাকাউন্ট খুঁজুন, পর্যালোচনা করুন এবং প্রবেশাধিকার পরিচালনা করুন।"
                    )) ?>
                </p>
            </div>

            <span class="users-total-badge">
                <?= number_format($filteredUsers) ?>
            </span>

        </div>

        <!-- Search and filters -->
        <form
            method="GET"
            action="/SolarMan/admin/admin_users.php"
            class="users-filters"
        >

            <input
                type="hidden"
                name="lang"
                value="<?= usersEscape($lang) ?>"
            >

            <div class="users-search-wrap">

                <svg class="users-search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                    <circle cx="11" cy="11" r="7"/>
                    <path d="m20 20-4-4"/>
                </svg>

                <input
                    class="users-search-input"
                    type="search"
                    name="search"
                    placeholder="<?= usersEscape(usersText(
                        "Search customer name or email...",
                        "গ্রাহকের নাম অথবা ইমেইল খুঁজুন..."
                    )) ?>"
                    value="<?= usersEscape($search) ?>"
                    maxlength="100"
                    aria-label="<?= usersEscape(usersText(
                        "Search customers",
                        "গ্রাহক খুঁজুন"
                    )) ?>"
                >

            </div>

            <select
                class="users-status-select"
                name="status"
                aria-label="<?= usersEscape(usersText(
                    "Filter account status",
                    "অ্যাকাউন্টের অবস্থা ফিল্টার"
                )) ?>"
            >

                <option value="">
                    <?= usersEscape(usersText(
                        "All account statuses",
                        "সকল অ্যাকাউন্ট"
                    )) ?>
                </option>

                <option
                    value="active"
                    <?= $statusFilter === "active" ? "selected" : "" ?>
                >
                    <?= usersEscape(usersText("Active", "সক্রিয়")) ?>
                </option>

                <option
                    value="blocked"
                    <?= $statusFilter === "blocked" ? "selected" : "" ?>
                >
                    <?= usersEscape(usersText("Blocked", "ব্লক করা")) ?>
                </option>

            </select>

            <button type="submit" class="users-btn users-btn-primary">

                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                    <circle cx="11" cy="11" r="7"/>
                    <path d="m20 20-4-4"/>
                </svg>

                <?= usersEscape(usersText("Search", "খুঁজুন")) ?>

            </button>

            <a
                href="<?= usersEscape($usersUrl) ?>"
                class="users-btn users-btn-secondary"
            >

                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 12a9 9 0 1 0 3-6.7L3 8"/>
                    <path d="M3 3v5h5"/>
                </svg>

                <?= usersEscape(usersText("Reset", "রিসেট")) ?>

            </a>

        </form>

        <!-- Result information -->
        <div class="users-results-toolbar">

            <div class="users-results-text">

                <?= usersEscape(usersText("Showing", "দেখানো হচ্ছে")) ?>

                <strong><?= number_format(count($users)) ?></strong>

                <?= usersEscape(usersText("of", "মোট")) ?>

                <strong><?= number_format($filteredUsers) ?></strong>

                <?= usersEscape(usersText(
                    "matching customers",
                    "জন গ্রাহকের মধ্যে"
                )) ?>

            </div>

            <?php if ($search !== "" || $statusFilter !== ""): ?>

                <div class="users-filter-active">
                    <span>●</span>
                    <?= usersEscape(usersText(
                        "Filters applied",
                        "ফিল্টার প্রয়োগ করা হয়েছে"
                    )) ?>
                </div>

            <?php endif; ?>

        </div>

        <!-- Customer records -->
        <div class="users-table-wrap">

            <?php if (!empty($users)): ?>

                <table class="users-table">

                    <thead>
                        <tr>
                            <th><?= usersEscape(usersText("ID", "আইডি")) ?></th>
                            <th><?= usersEscape(usersText("Customer", "গ্রাহক")) ?></th>
                            <th><?= usersEscape(usersText("Email Address", "ইমেইল ঠিকানা")) ?></th>
                            <th><?= usersEscape(usersText("Account Status", "অ্যাকাউন্টের অবস্থা")) ?></th>
                            <th><?= usersEscape(usersText("Registration Date", "নিবন্ধনের তারিখ")) ?></th>
                            <th><?= usersEscape(usersText("Account Action", "অ্যাকাউন্ট কার্যক্রম")) ?></th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($users as $user): ?>

                            <?php
                            $customerName = (string)($user["full_name"] ?? "");
                            $customerStatus = (string)($user["status"] ?? "");

                            $initial = function_exists("mb_substr")
                                ? mb_substr($customerName, 0, 1, "UTF-8")
                                : substr($customerName, 0, 1);

                            $initial = $initial !== "" ? $initial : "?";

                            $createdAt = (string)($user["created_at"] ?? "");

                            $formattedDate = $createdAt;

                            if ($createdAt !== "") {
                                try {
                                    $date = new DateTime($createdAt);
                                    $formattedDate = $date->format("d M Y");
                                } catch (Throwable $dateException) {
                                    $formattedDate = $createdAt;
                                }
                            }
                            ?>

                            <tr>

                                <td>
                                    <span class="users-id">
                                        #<?= (int)$user["id"] ?>
                                    </span>
                                </td>

                                <td>

                                    <div class="users-customer">

                                        <div class="users-avatar">
                                            <?= usersEscape($initial) ?>
                                        </div>

                                        <div>
                                            <div class="users-customer-name">
                                                <?= usersEscape($customerName) ?>
                                            </div>

                                            <div class="users-customer-label">
                                                <?= usersEscape(usersText(
                                                    "Registered customer",
                                                    "নিবন্ধিত গ্রাহক"
                                                )) ?>
                                            </div>
                                        </div>

                                    </div>

                                </td>

                                <td>
                                    <span class="users-email">
                                        <?= usersEscape($user["email"]) ?>
                                    </span>
                                </td>

                                <td>

                                    <span class="users-status <?= usersEscape(
                                        $customerStatus === "active" ? "active" : "blocked"
                                    ) ?>">
                                        <?= usersEscape(usersStatusText($customerStatus)) ?>
                                    </span>

                                </td>

                                <td>
                                    <span class="users-date">
                                        <?= usersEscape($formattedDate) ?>
                                    </span>
                                </td>

                                <td>

                                    <form
                                        method="POST"
                                        action="<?= usersEscape($usersUrl) ?>"
                                        class="users-action-form"
                                        onsubmit="return confirm(<?= usersEscape(json_encode(
                                            $customerStatus === "active"
                                                ? usersText(
                                                    "Are you sure you want to block this customer? Their remembered-device login tokens will also be revoked.",
                                                    "আপনি কি এই গ্রাহককে ব্লক করতে চান? তার মনে রাখা ডিভাইসের লগইন টোকেনও বাতিল করা হবে।"
                                                )
                                                : usersText(
                                                    "Are you sure you want to activate this customer account?",
                                                    "আপনি কি এই গ্রাহকের অ্যাকাউন্ট সক্রিয় করতে চান?"
                                                ),
                                            JSON_HEX_TAG |
                                            JSON_HEX_APOS |
                                            JSON_HEX_AMP |
                                            JSON_HEX_QUOT
                                        )) ?>);"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= usersEscape($_SESSION["admin_users_csrf"]) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="user_id"
                                            value="<?= (int)$user["id"] ?>"
                                        >

                                        <?php if ($customerStatus === "active"): ?>

                                            <input
                                                type="hidden"
                                                name="status"
                                                value="blocked"
                                            >

                                            <button
                                                type="submit"
                                                class="users-action-btn block"
                                            >

                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                                    <circle cx="12" cy="12" r="9"/>
                                                    <path d="m9 9 6 6"/>
                                                    <path d="m15 9-6 6"/>
                                                </svg>

                                                <?= usersEscape(usersText(
                                                    "Block",
                                                    "ব্লক করুন"
                                                )) ?>

                                            </button>

                                        <?php else: ?>

                                            <input
                                                type="hidden"
                                                name="status"
                                                value="active"
                                            >

                                            <button
                                                type="submit"
                                                class="users-action-btn activate"
                                            >

                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M20 7 10 17l-5-5"/>
                                                </svg>

                                                <?= usersEscape(usersText(
                                                    "Activate",
                                                    "সক্রিয় করুন"
                                                )) ?>

                                            </button>

                                        <?php endif; ?>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            <?php else: ?>

                <div class="users-empty">

                    <div class="users-empty-icon">

                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="7"/>
                            <path d="m20 20-4-4"/>
                            <path d="M8 11h6"/>
                        </svg>

                    </div>

                    <h3>
                        <?= usersEscape(usersText(
                            "No customers found",
                            "কোনো গ্রাহক পাওয়া যায়নি"
                        )) ?>
                    </h3>

                    <p>
                        <?= usersEscape(usersText(
                            "Try changing your search keywords or account status filter.",
                            "অনুসন্ধানের শব্দ অথবা অ্যাকাউন্টের ফিল্টার পরিবর্তন করে দেখুন।"
                        )) ?>
                    </p>

                </div>

            <?php endif; ?>

        </div>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>

            <div class="users-pagination">

                <div class="users-pagination-info">

                    <?= usersEscape(usersText(
                        "Page",
                        "পৃষ্ঠা"
                    )) ?>

                    <strong><?= number_format($currentPage) ?></strong>

                    <?= usersEscape(usersText(
                        "of",
                        "এর মধ্যে"
                    )) ?>

                    <strong><?= number_format($totalPages) ?></strong>

                </div>

                <div class="users-pagination-controls">

                    <?php if ($currentPage > 1): ?>

                        <a
                            class="users-page-link"
                            href="<?= usersEscape(usersPaginationUrl(
                                $currentPage - 1,
                                $search,
                                $statusFilter,
                                $lang
                            )) ?>"
                        >
                            &laquo;
                            <?= usersEscape(usersText("Previous", "পূর্ববর্তী")) ?>
                        </a>

                    <?php else: ?>

                        <span class="users-page-link disabled">
                            &laquo;
                            <?= usersEscape(usersText("Previous", "পূর্ববর্তী")) ?>
                        </span>

                    <?php endif; ?>

                    <span class="users-page-link current">
                        <?= number_format($currentPage) ?>
                    </span>

                    <?php if ($currentPage < $totalPages): ?>

                        <a
                            class="users-page-link"
                            href="<?= usersEscape(usersPaginationUrl(
                                $currentPage + 1,
                                $search,
                                $statusFilter,
                                $lang
                            )) ?>"
                        >
                            <?= usersEscape(usersText("Next", "পরবর্তী")) ?>
                            &raquo;
                        </a>

                    <?php else: ?>

                        <span class="users-page-link disabled">
                            <?= usersEscape(usersText("Next", "পরবর্তী")) ?>
                            &raquo;
                        </span>

                    <?php endif; ?>

                </div>

            </div>

        <?php endif; ?>

    </section>

    <!-- Security information -->
    <div class="users-security-note">

        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/>
            <path d="m9 12 2 2 4-4"/>
        </svg>

        <?= usersEscape(usersText(
            "Customer account changes are protected by administrator authentication and CSRF verification. Blocking an account also revokes its remembered-device login tokens.",
            "গ্রাহকের অ্যাকাউন্ট পরিবর্তন অ্যাডমিন অনুমোদন এবং CSRF যাচাই দ্বারা সুরক্ষিত। অ্যাকাউন্ট ব্লক করলে মনে রাখা ডিভাইসের লগইন টোকেনও বাতিল করা হয়।"
        )) ?>

    </div>

</div>

</body>
</html>
