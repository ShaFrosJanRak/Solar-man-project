<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function myOrdersText(
    string $key,
    string $english,
    string $bangla
): string {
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
    exit(myOrdersText(
        "unauthorized_access",
        "Unauthorized access.",
        "অননুমোদিত প্রবেশ।"
    ));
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
// Product image URL
// ---------------------------------------------------------

function productImageUrl($image): string
{
    $image = trim((string)($image ?? ""));

    if ($image === "") {
        return "";
    }

    if (preg_match('#^https?://#i', $image)) {
        return filter_var($image, FILTER_VALIDATE_URL)
            ? $image
            : "";
    }

    if (
        preg_match('#^[a-z][a-z0-9+.-]*:#i', $image) ||
        strpos($image, "//") === 0
    ) {
        return "";
    }

    $image = str_replace("\\", "/", $image);

    foreach (explode("/", $image) as $segment) {
        if ($segment === "..") {
            return "";
        }
    }

    if (strpos($image, "/") === 0) {
        return $image;
    }

    if (strpos($image, "SolarMan/") === 0) {
        return "/" . $image;
    }

    if (strpos($image, "uploads/") === 0) {
        return "/SolarMan/" . $image;
    }

    if (strpos($image, "/") === false) {
        return "/SolarMan/uploads/products/" . rawurlencode($image);
    }

    return "";
}

// ---------------------------------------------------------
// Order status information
// ---------------------------------------------------------

function getStatusDescription($status): string
{
    $descriptions = [
        "Pending" => myOrdersText(
            "order_waiting_approval",
            "Your order is waiting for admin approval.",
            "আপনার অর্ডারটি অ্যাডমিনের অনুমোদনের অপেক্ষায় রয়েছে।"
        ),
        "Approved" => myOrdersText(
            "order_approved",
            "Your order has been approved.",
            "আপনার অর্ডারটি অনুমোদিত হয়েছে।"
        ),
        "Processing" => myOrdersText(
            "order_processing",
            "Your order is currently being processed.",
            "আপনার অর্ডারটি বর্তমানে প্রক্রিয়াধীন রয়েছে।"
        ),
        "Completed" => myOrdersText(
            "order_completed",
            "Your order has been completed.",
            "আপনার অর্ডারটি সম্পন্ন হয়েছে।"
        ),
        "Rejected" => myOrdersText(
            "order_rejected",
            "Your order has been rejected.",
            "আপনার অর্ডারটি বাতিল করা হয়েছে।"
        )
    ];

    return $descriptions[$status] ??
        myOrdersText(
            "order_status_unavailable",
            "Order status is currently unavailable.",
            "অর্ডারের অবস্থা বর্তমানে পাওয়া যাচ্ছে না।"
        );
}

function getStatusStep($status): int
{
    $steps = [
        "Pending" => 1,
        "Approved" => 2,
        "Processing" => 3,
        "Completed" => 4
    ];

    return $steps[$status] ?? 0;
}

function getStatusLabel($status): string
{
    $labels = [
        "Pending" => myOrdersText("pending", "Pending", "অপেক্ষমাণ"),
        "Approved" => myOrdersText("approved", "Approved", "অনুমোদিত"),
        "Processing" => myOrdersText("processing", "Processing", "প্রক্রিয়াধীন"),
        "Completed" => myOrdersText("completed", "Completed", "সম্পন্ন"),
        "Rejected" => myOrdersText("rejected", "Rejected", "বাতিল")
    ];

    return $labels[$status] ?? (string)$status;
}

// ---------------------------------------------------------
// Review status display
// ---------------------------------------------------------

function getReviewStatusLabel($status): string
{
    $labels = [
        "Pending" => myOrdersText("pending", "Pending", "অপেক্ষমাণ"),
        "Approved" => myOrdersText("approved", "Approved", "অনুমোদিত"),
        "Rejected" => myOrdersText("rejected", "Rejected", "বাতিল")
    ];

    return $labels[$status] ?? (string)$status;
}

// ---------------------------------------------------------
// Date formatting
// ---------------------------------------------------------

function formatDate($date): string
{
    global $lang;

    if (!is_string($date) || trim($date) === "") {
        return myOrdersText(
            "not_available",
            "Not available",
            "পাওয়া যায়নি"
        );
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return myOrdersText(
            "not_available",
            "Not available",
            "পাওয়া যায়নি"
        );
    }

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
// Payment submission status CSS class
// ---------------------------------------------------------

function getSubmissionClass($status): string
{
    switch ($status) {
        case "Approved":
            return "payment-approved";

        case "Pending":
            return "payment-pending";

        case "Rejected":
            return "payment-rejected";

        default:
            return "payment-not-submitted";
    }
}

function getSubmissionLabel($status): string
{
    $labels = [
        "Approved" => myOrdersText("approved", "Approved", "অনুমোদিত"),
        "Pending" => myOrdersText("pending", "Pending", "অপেক্ষমাণ"),
        "Rejected" => myOrdersText("rejected", "Rejected", "বাতিল")
    ];

    return $labels[$status] ??
        myOrdersText(
            "not_submitted",
            "Not Submitted",
            "জমা দেওয়া হয়নি"
        );
}

// ---------------------------------------------------------
// Payment method eligibility
// ---------------------------------------------------------

function isMobilePayment($method): bool
{
    return in_array(
        $method,
        ["bKash", "Nagad", "Rocket", "upay", "Bank Transfer"],
        true
    );
}

// ---------------------------------------------------------
// Payment method display
// ---------------------------------------------------------

function getPaymentMethodLabel($method): string
{
    if ($method === "Cash on Delivery") {
        return myOrdersText(
            "cash_on_delivery",
            "Cash on Delivery",
            "ক্যাশ অন ডেলিভারি"
        );
    }

    return (string)$method;
}

function getPaymentStatusLabel($status): string
{
    $labels = [
        "Pending" => myOrdersText("pending", "Pending", "অপেক্ষমাণ"),
        "Paid" => myOrdersText("paid", "Paid", "পরিশোধিত"),
        "Failed" => myOrdersText("failed", "Failed", "ব্যর্থ"),
        "Refunded" => myOrdersText("refunded", "Refunded", "ফেরত দেওয়া হয়েছে")
    ];

    return $labels[$status] ?? (string)$status;
}

// ---------------------------------------------------------
// Installation status display
// ---------------------------------------------------------

function getInstallationStatusLabel($status): string
{
    $labels = [
        "Pending" => myOrdersText(
            "pending",
            "Pending",
            "অপেক্ষমাণ"
        ),
        "Assigned" => myOrdersText(
            "assigned",
            "Assigned",
            "নিয়োগ করা হয়েছে"
        ),
        "In Progress" => myOrdersText(
            "in_progress",
            "In Progress",
            "কাজ চলছে"
        ),
        "Completed" => myOrdersText(
            "completed",
            "Completed",
            "সম্পন্ন"
        ),
        "Cancelled" => myOrdersText(
            "cancelled",
            "Cancelled",
            "বাতিল"
        )
    ];

    return $labels[$status] ?? (string)$status;
}

// ---------------------------------------------------------
// Initialize page data
// ---------------------------------------------------------

$orders = [];
$orderItems = [];
$customerReviews = [];
$technicianReviews = [];
$orderInstallations = [];
$databaseError = "";

// Customer installation confirmation CSRF token.
if (
    empty($_SESSION["customer_installation_csrf"]) ||
    !is_string($_SESSION["customer_installation_csrf"])
) {
    $_SESSION["customer_installation_csrf"] = bin2hex(
        random_bytes(32)
    );
}

$customerInstallationCsrf = $_SESSION["customer_installation_csrf"];

// ---------------------------------------------------------
// Fetch orders, order items, reviews and installations
// ---------------------------------------------------------

try {

    // Latest payment submission for each order.
    $stmt = $pdo->prepare("
        SELECT
            o.*,
            ps.payment_status AS submission_status,
            ps.sender_number,
            ps.transaction_id,
            ps.amount AS submitted_amount,
            ps.admin_note,
            ps.submitted_at
        FROM orders o
        LEFT JOIN payment_submissions ps
            ON ps.id = (
                SELECT MAX(ps2.id)
                FROM payment_submissions ps2
                WHERE ps2.order_id = o.id
                  AND ps2.user_id = o.user_id
            )
        WHERE o.user_id = ?
        ORDER BY o.created_at DESC, o.id DESC
    ");

    $stmt->execute([$userId]);

    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // -----------------------------------------------------
    // Fetch all order items
    // -----------------------------------------------------

    if (!empty($orders)) {

        $orderIds = array_map(
            "intval",
            array_column($orders, "id")
        );

        $placeholders = implode(
            ",",
            array_fill(0, count($orderIds), "?")
        );

        $itemsStmt = $pdo->prepare("
            SELECT
                oi.id AS item_id,
                oi.order_id,
                oi.product_id,
                oi.quantity,
                oi.unit_price,
                oi.subtotal,
                p.name AS product_name,
                p.image AS product_image,
                p.category AS product_category
            FROM order_items oi
            LEFT JOIN products p
                ON oi.product_id = p.id
            WHERE oi.order_id IN ($placeholders)
            ORDER BY oi.order_id DESC, oi.id ASC
        ");

        $itemsStmt->execute($orderIds);

        $allItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allItems as $item) {
            $orderItems[(int)$item["order_id"]][] = $item;
        }

        // -------------------------------------------------
        // Fallback for older orders without order_items
        // -------------------------------------------------

        $missingOrderIds = [];

        foreach ($orders as $order) {

            $id = (int)$order["id"];

            if (empty($orderItems[$id])) {
                $missingOrderIds[] = $id;
            }
        }

        if (!empty($missingOrderIds)) {

            $missingPlaceholders = implode(
                ",",
                array_fill(0, count($missingOrderIds), "?")
            );

            $fallbackStmt = $pdo->prepare("
                SELECT
                    o.id AS order_id,
                    o.product_id,
                    o.quantity,
                    o.unit_price,
                    o.total_price AS subtotal,
                    p.name AS product_name,
                    p.image AS product_image,
                    p.category AS product_category
                FROM orders o
                LEFT JOIN products p
                    ON o.product_id = p.id
                WHERE o.user_id = ?
                  AND o.id IN ($missingPlaceholders)
            ");

            $fallbackStmt->execute(
                array_merge([$userId], $missingOrderIds)
            );

            foreach (
                $fallbackStmt->fetchAll(PDO::FETCH_ASSOC) as $item
            ) {
                $orderItems[(int)$item["order_id"]][] = $item;
            }
        }
    }

    // -----------------------------------------------------
    // Fetch reviews already submitted by this customer
    // -----------------------------------------------------

    $reviewStmt = $pdo->prepare("
        SELECT order_id, product_id, status
        FROM product_reviews
        WHERE user_id = ?
    ");

    $reviewStmt->execute([$userId]);

    foreach ($reviewStmt->fetchAll(PDO::FETCH_ASSOC) as $review) {

        $reviewKey = (int)$review["order_id"] . "_" .
                     (int)$review["product_id"];

        $customerReviews[$reviewKey] = $review["status"];
    }

    // -----------------------------------------------------
    // Fetch technician reviews already submitted by customer
    // -----------------------------------------------------

    $technicianReviewStmt = $pdo->prepare("
        SELECT
            installation_id,
            status
        FROM technician_reviews
        WHERE user_id = ?
    ");

    $technicianReviewStmt->execute([$userId]);

    foreach (
        $technicianReviewStmt->fetchAll(PDO::FETCH_ASSOC) as $review
    ) {
        $installationId = (int)$review["installation_id"];

        $technicianReviews[$installationId] = $review["status"];
    }

    // -----------------------------------------------------
    // Fetch installations linked to customer's orders
    // -----------------------------------------------------

    if (!empty($orders)) {

        $installationOrderIds = array_map(
            "intval",
            array_column($orders, "id")
        );

        $installationPlaceholders = implode(
            ",",
            array_fill(
                0,
                count($installationOrderIds),
                "?"
            )
        );

        $installationStmt = $pdo->prepare("
            SELECT
                i.id,
                i.order_id,
                i.technician_id,
                i.status,
                i.completed_at,
                i.customer_confirmed_at
            FROM installations i
            INNER JOIN orders o
                ON o.id = i.order_id
            WHERE o.user_id = ?
              AND i.order_id IN ($installationPlaceholders)
            ORDER BY i.id DESC
        ");

        $installationStmt->execute(
            array_merge(
                [$userId],
                $installationOrderIds
            )
        );

        foreach (
            $installationStmt->fetchAll(PDO::FETCH_ASSOC) as $installation
        ) {
            $orderInstallations[
                (int)$installation["order_id"]
            ] = $installation;
        }
    }

} catch (Throwable $exception) {

    error_log(
        "SolarMan My Orders Error: " .
        $exception->getMessage()
    );

    $orders = [];
    $orderItems = [];
    $customerReviews = [];
    $technicianReviews = [];
    $orderInstallations = [];

    $databaseError = myOrdersText(
        "orders_load_error",
        "Unable to load your orders right now. Please try again later.",
        "এই মুহূর্তে আপনার অর্ডারগুলো লোড করা যাচ্ছে না। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
    );
}

// ---------------------------------------------------------
// Installation confirmation flash message
// ---------------------------------------------------------

$installationConfirmation = $_GET["installation_confirmation"] ?? "";

$installationFlashMessage = "";
$installationFlashClass = "payment-warning";

if (is_string($installationConfirmation)) {

    switch ($installationConfirmation) {

        case "success":
            $installationFlashMessage = myOrdersText(
                "installation_confirmation_success",
                "You have successfully confirmed the installation. If the product payment and other eligibility requirements are satisfied, the technician's commission can be reviewed by the admin.",
                "আপনি সফলভাবে ইনস্টলেশন নিশ্চিত করেছেন। পণ্যের পেমেন্ট এবং অন্যান্য যোগ্যতার শর্ত পূরণ হলে অ্যাডমিন টেকনিশিয়ানের কমিশন পর্যালোচনা করতে পারবেন।"
            );
            $installationFlashClass = "payment-success";
            break;

        case "already_confirmed":
            $installationFlashMessage = myOrdersText(
                "installation_already_confirmed",
                "This installation has already been confirmed.",
                "এই ইনস্টলেশনটি ইতোমধ্যে নিশ্চিত করা হয়েছে।"
            );
            $installationFlashClass = "payment-warning";
            break;

        case "not_completed":
            $installationFlashMessage = myOrdersText(
                "installation_not_completed",
                "You can confirm the installation only after the technician marks it as completed.",
                "টেকনিশিয়ান কাজ সম্পন্ন হিসেবে চিহ্নিত করার পরেই আপনি ইনস্টলেশন নিশ্চিত করতে পারবেন।"
            );
            $installationFlashClass = "payment-warning";
            break;

        case "not_found":
            $installationFlashMessage = myOrdersText(
                "installation_not_found",
                "The installation could not be found for your order.",
                "আপনার অর্ডারের জন্য ইনস্টলেশনটি খুঁজে পাওয়া যায়নি।"
            );
            $installationFlashClass = "payment-rejection-note";
            break;

        case "invalid":
            $installationFlashMessage = myOrdersText(
                "installation_invalid_request",
                "Invalid installation confirmation request.",
                "ইনস্টলেশন নিশ্চিতকরণের অনুরোধটি সঠিক নয়।"
            );
            $installationFlashClass = "payment-rejection-note";
            break;

        case "security_error":
            $installationFlashMessage = myOrdersText(
                "installation_security_error",
                "Security verification failed. Please try again.",
                "নিরাপত্তা যাচাই ব্যর্থ হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
            );
            $installationFlashClass = "payment-rejection-note";
            break;

        case "error":
            $installationFlashMessage = myOrdersText(
                "installation_confirmation_error",
                "Unable to confirm the installation. Please try again later.",
                "ইনস্টলেশন নিশ্চিত করা যাচ্ছে না। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
            );
            $installationFlashClass = "payment-rejection-note";
            break;
    }
}

// ---------------------------------------------------------
// Customer navigation
// ---------------------------------------------------------

$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$dashboardUrl = "/SolarMan/user/user.php?lang=" . rawurlencode($lang);
$cartUrl = "/SolarMan/user/cart.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/user/profile.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);
$exploreUrl = "/SolarMan/view_products.php?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// Dynamic cart count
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

?>

<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(myOrdersText("my_orders", "My Orders", "আমার অর্ডারসমূহ")) ?>
        | SolarMan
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
            color: white;
            font-size: 11px;
            border-radius: 20px;
            text-align: center;
        }

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            color: #176b43;
            font-size: 27px;
            margin: 0 0 5px;
        }

        .subtitle {
            color: #687572;
            font-size: 14px;
            margin: 0;
        }

        .order-card {
            background: #fff;
            padding: 25px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
            margin-bottom: 25px;
        }

        .order-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            padding-bottom: 18px;
            border-bottom: 1px solid #e5ebe7;
        }

        .order-top h3 {
            color: #176b43;
            font-size: 19px;
            margin: 0;
        }

        .order-date {
            color: #687572;
            font-size: 13px;
            margin-top: 4px;
        }

        .order-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }

        .invoice-btn {
            display: inline-block;
            background: #176b43;
            color: #fff;
            padding: 9px 16px;
            border-radius: 7px;
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
        }

        .invoice-btn:hover {
            background: #267447;
        }

        .status {
            display: inline-block;
            padding: 7px 14px;
            border-radius: 30px;
            font-size: 12px;
            font-weight: bold;
        }

        .Pending {
            background: #fff3cd;
            color: #856404;
        }

        .Approved {
            background: #d4edda;
            color: #155724;
        }

        .Processing {
            background: #cce5ff;
            color: #004085;
        }

        .Completed {
            background: #d4edda;
            color: #155724;
        }

        .Rejected {
            background: #f8d7da;
            color: #721c24;
        }

        .product-section {
            display: flex;
            align-items: center;
            gap: 22px;
            padding: 22px 0;
            border-bottom: 1px solid #e5ebe7;
        }

        .product-image {
            width: 125px;
            height: 120px;
            object-fit: contain;
            border-radius: 9px;
            background: #f3f6f4;
            padding: 10px;
            flex-shrink: 0;
        }

        .product-placeholder {
            width: 125px;
            height: 120px;
            border-radius: 9px;
            background: #edf3ef;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #668174;
            font-size: 13px;
            text-align: center;
            flex-shrink: 0;
        }

        .product-details {
            flex: 1;
            min-width: 0;
        }

        .product-details h2 {
            font-size: 18px;
            color: #176b43;
            margin: 0 0 8px;
            overflow-wrap: anywhere;
        }

        .product-details p {
            color: #626e69;
            margin: 5px 0;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .item-subtotal {
            color: #176b43 !important;
            font-weight: bold;
        }

        .review-btn {
            display: inline-block;
            margin-top: 12px;
            background: #f5b301;
            color: #24352c;
            padding: 9px 15px;
            border-radius: 7px;
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
        }

        .review-btn:hover {
            background: #e0a400;
        }

        .review-submitted {
            display: inline-block;
            margin-top: 12px;
            color: #176b43;
            font-size: 13px;
            font-weight: bold;
        }

        .information-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
            padding: 22px 0;
        }

        .info-box {
            background: #f3f6f4;
            border-radius: 9px;
            padding: 18px;
            min-width: 0;
        }

        .info-box h3 {
            color: #176b43;
            font-size: 15px;
            margin: 0 0 12px;
        }

        .info-box p {
            font-size: 14px;
            color: #58645f;
            margin: 6px 0;
            overflow-wrap: anywhere;
        }

        .total-price {
            color: #176b43 !important;
            font-size: 19px !important;
            font-weight: bold;
            margin-top: 12px !important;
        }

        .payment-box {
            background: #f3f8f5;
            border: 1px solid #d5e7da;
            border-radius: 9px;
            padding: 18px;
            margin-bottom: 20px;
        }

        .payment-box h3 {
            color: #176b43;
            font-size: 16px;
            margin: 0 0 12px;
        }

        .payment-box p {
            margin: 8px 0;
            font-size: 14px;
            color: #52645a;
            overflow-wrap: anywhere;
        }

        .payment-badge {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .payment-approved {
            background: #d4edda;
            color: #155724;
        }

        .payment-pending {
            background: #fff3cd;
            color: #856404;
        }

        .payment-rejected {
            background: #f8d7da;
            color: #721c24;
        }

        .payment-not-submitted {
            background: #e2e8f0;
            color: #475569;
        }

        .payment-action {
            display: inline-block;
            margin-top: 12px;
            background: #176b43;
            color: #fff;
            padding: 10px 16px;
            border-radius: 7px;
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
        }

        .payment-action:hover {
            background: #267447;
        }

        .payment-action:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .payment-warning {
            background: #fff3cd;
            color: #856404;
            border-radius: 7px;
            padding: 11px 13px;
            font-size: 13px;
            margin-top: 12px;
        }

        .payment-success {
            background: #d4edda;
            color: #155724;
            border-radius: 7px;
            padding: 11px 13px;
            font-size: 13px;
            margin-top: 12px;
        }

        .payment-rejection-note {
            background: #ffe8e8;
            color: #a40000;
            border-radius: 7px;
            padding: 11px 13px;
            font-size: 13px;
            margin-top: 12px;
            overflow-wrap: anywhere;
        }

        .installation-box {
            background: #f3f8f5;
            border: 1px solid #d5e7da;
            border-radius: 9px;
            padding: 18px;
            margin: 20px 0;
        }

        .installation-box h3 {
            color: #176b43;
            font-size: 16px;
            margin: 0 0 12px;
        }

        .installation-box p {
            margin: 8px 0;
            font-size: 14px;
            color: #52645a;
            overflow-wrap: anywhere;
        }

        .installation-status {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            background: #e2e8f0;
            color: #475569;
        }

        .installation-status.Completed {
            background: #d4edda;
            color: #155724;
        }

        .installation-status.InProgress {
            background: #cce5ff;
            color: #004085;
        }

        .installation-status.Cancelled {
            background: #f8d7da;
            color: #721c24;
        }

        .installation-confirm-form {
            margin-top: 14px;
        }

        .installation-confirm-form button {
            border: none;
            cursor: pointer;
            font-family: inherit;
        }

        .installation-confirm-form button:hover {
            background: #267447;
        }

        .installation-confirm-form button:focus-visible {
            outline: 3px solid #91c5a5;
            outline-offset: 3px;
        }

        /* Technician Review */

        .technician-review-box {
            background: #ffffff;
            border: 1px solid #d5e7da;
            border-radius: 9px;
            padding: 18px;
            margin-top: 15px;
        }

        .technician-review-box h3 {
            color: #176b43;
            font-size: 16px;
            margin: 0 0 10px;
        }

        .technician-review-box p {
            color: #52645a;
            font-size: 14px;
            margin: 8px 0;
        }

        .technician-review-btn {
            margin-top: 10px;
        }

        .technician-review-status {
            margin-top: 12px;
            padding: 12px;
            background: #f3f8f5;
            border-radius: 8px;
        }

        .technician-review-status strong {
            display: block;
            color: #176b43;
            margin-bottom: 8px;
        }

        .technician-review-status p {
            margin-bottom: 0;
        }

        .progress-section {
            padding-top: 18px;
            border-top: 1px solid #e5ebe7;
        }

        .progress-section h3 {
            font-size: 16px;
            color: #176b43;
            margin: 0 0 18px;
        }

        .progress-tracker {
            display: flex;
            justify-content: space-between;
            position: relative;
            margin: 10px 5px 20px;
        }

        .progress-tracker::before {
            content: "";
            position: absolute;
            height: 4px;
            background: #e1e8e4;
            left: 0;
            right: 0;
            top: 13px;
            z-index: 0;
        }

        .progress-step {
            position: relative;
            z-index: 1;
            text-align: center;
            width: 25%;
        }

        .step-circle {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            background: #dce4df;
            color: #68756e;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 8px;
            font-size: 12px;
            font-weight: bold;
        }

        .progress-step.done .step-circle {
            background: #176b43;
            color: #fff;
        }

        .progress-step span {
            font-size: 12px;
            color: #77817c;
        }

        .progress-step.done span {
            color: #176b43;
            font-weight: bold;
        }

        .progress-message {
            background: #e0f4e8;
            padding: 12px 15px;
            border-radius: 8px;
            color: #176b43;
            font-size: 14px;
        }

        .rejected-message {
            background: #ffe8e8;
            color: #a40000;
        }

        .empty {
            background: #fff;
            padding: 55px 20px;
            text-align: center;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .empty h2 {
            color: #176b43;
            margin: 0 0 10px;
        }

        .empty p {
            color: #687572;
        }

        .shop-btn {
            display: inline-block;
            margin-top: 20px;
            background: #176b43;
            color: #fff;
            padding: 12px 24px;
            border-radius: 7px;
            text-decoration: none;
            font-weight: bold;
        }

        .shop-btn:hover {
            background: #267447;
        }

        .error-message {
            background: #fff0f0;
            color: #b42318;
            padding: 15px;
            border-radius: 8px;
            border: 1px solid #f1c1c1;
        }

        footer {
            text-align: center;
            padding: 25px 10px;
            color: #718076;
            font-size: 13px;
            margin-top: 25px;
        }

        @media (max-width: 768px) {
            .information-grid {
                grid-template-columns: 1fr;
            }

            .product-section {
                align-items: flex-start;
                gap: 15px;
            }

            .product-image,
            .product-placeholder {
                width: 110px;
                height: 110px;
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

            .page-heading h1 {
                font-size: 23px;
            }

            .order-card {
                padding: 17px;
            }

            .product-section {
                flex-direction: column;
            }

            .product-image,
            .product-placeholder {
                width: 100%;
                height: 180px;
            }

            .progress-step span {
                font-size: 10px;
            }

            .order-top {
                align-items: flex-start;
                flex-direction: column;
            }

            .order-actions {
                width: 100%;
            }
        }
    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>


    <!-- Page Heading -->



    <!-- Installation Confirmation Flash Message -->

    <?php if ($installationFlashMessage !== ""): ?>

        <div
            class="<?= e($installationFlashClass) ?>"
            role="alert"
            style="margin-bottom: 20px;"
        >
            <?= e($installationFlashMessage) ?>
        </div>

    <?php endif; ?>

    <?php if ($databaseError !== ""): ?>

        <div class="error-message" role="alert">
            <?= e($databaseError) ?>
        </div>

    <?php elseif (!empty($orders)): ?>

        <?php foreach ($orders as $order): ?>

            <?php

                $orderId = (int)$order["id"];

                $status = is_string($order["status"] ?? null)
                    ? $order["status"]
                    : "Pending";

                $items = $orderItems[$orderId] ?? [];

                $totalQuantity = 0;

                foreach ($items as $item) {
                    $totalQuantity += max(0, (int)$item["quantity"]);
                }

                $paymentMethod = $order["payment_method"]
                    ?? "Cash on Delivery";

                $paymentStatus = $order["payment_status"]
                    ?? "Pending";

                $submissionStatus = $order["submission_status"]
                    ?? null;

                // Do not allow payment submission for rejected orders.
                $canSubmitPayment = (
                    $status !== "Rejected" &&
                    isMobilePayment($paymentMethod) &&
                    $paymentStatus === "Pending" &&
                    !in_array(
                        $submissionStatus,
                        ["Pending", "Approved"],
                        true
                    )
                );

                // Verified amount recorded when payment was approved.
                $verifiedPaidAmount = (float)(
                    $order["verified_paid_amount"] ?? 0
                );

                // Installation linked to this order.
                $installation = $orderInstallations[$orderId] ?? null;

                // -------------------------------------------------
                // FIX: Determine progress status BEFORE current step
                // -------------------------------------------------

                $progressStatus = $status;

                $installationConfirmed = (
                    $installation !== null &&
                    !empty($installation["customer_confirmed_at"]) &&
                    $installation["customer_confirmed_at"] !== "0000-00-00 00:00:00"
                );

                $installationCompleted = (
                    $installation !== null &&
                    ($installation["status"] ?? "") === "Completed"
                );

                // A completed and customer-confirmed installation
                // completes the customer's overall progress tracker.
                if (
                    $installationCompleted &&
                    $installationConfirmed
                ) {
                    $progressStatus = "Completed";
                }

                // Calculate the progress only AFTER progressStatus
                // has been correctly determined.
                $currentStep = getStatusStep($progressStatus);

                // Product review is allowed when the order is completed,
                // OR when its installation is completed and confirmed.
                $canReviewProduct = (
                    $status === "Completed" ||
                    (
                        $installationCompleted &&
                        $installationConfirmed
                    )
                );

            ?>

            <section class="order-card">

                <div class="order-top">

                    <div>

                        <h3>
                            <?= e(myOrdersText("order", "Order", "অর্ডার")) ?>
                            #<?= $orderId ?>
                        </h3>

                        <p class="order-date">
                            <?= e(myOrdersText(
                                "placed_on",
                                "Placed on:",
                                "অর্ডারের তারিখ:"
                            )) ?>
                            <?= e(formatDate($order["created_at"] ?? null)) ?>
                        </p>

                    </div>

                    <div class="order-actions">

                        <span class="status <?= e($status) ?>">
                            <?= e(getStatusLabel($status)) ?>
                        </span>

                        <a
                            href="invoice.php?order_id=<?= $orderId ?>&amp;lang=<?= e(rawurlencode($lang)) ?>"
                            class="invoice-btn"
                        >
                            <?= e(myOrdersText(
                                "view_invoice",
                                "View Invoice",
                                "ইনভয়েস দেখুন"
                            )) ?>
                        </a>

                    </div>

                </div>

                <!-- All Products in This Order -->

                <?php foreach ($items as $item): ?>

                    <?php

                        $productId = (int)($item["product_id"] ?? 0);

                        $imageUrl = productImageUrl(
                            $item["product_image"] ?? ""
                        );

                        $reviewKey = $orderId . "_" . $productId;

                        $reviewStatus = $customerReviews[$reviewKey] ?? null;

                    ?>

                    <div class="product-section">

                        <?php if ($imageUrl !== ""): ?>

                            <img
                                src="<?= e($imageUrl) ?>"
                                alt="<?= e(
                                    $item["product_name"] ??
                                    myOrdersText(
                                        "solar_product",
                                        "Solar product",
                                        "সোলার পণ্য"
                                    )
                                ) ?>"
                                class="product-image"
                                loading="lazy"
                            >

                        <?php else: ?>

                            <div class="product-placeholder">
                                <?= e(myOrdersText(
                                    "product_image_not_available",
                                    "Product Image Not Available",
                                    "পণ্যের ছবি পাওয়া যায়নি"
                                )) ?>
                            </div>

                        <?php endif; ?>

                        <div class="product-details">

                            <h2>
                                <?= e(
                                    $item["product_name"] ??
                                    myOrdersText(
                                        "product_unavailable",
                                        "Product no longer available",
                                        "পণ্যটি বর্তমানে পাওয়া যাচ্ছে না"
                                    )
                                ) ?>
                            </h2>

                            <p>
                                <?= e(myOrdersText("category", "Category:", "ক্যাটাগরি:")) ?>
                                <?= e($item["product_category"] ?? myOrdersText(
                                    "not_available",
                                    "Not available",
                                    "পাওয়া যায়নি"
                                )) ?>
                            </p>

                            <p>
                                <?= e(myOrdersText("product_id", "Product ID:", "পণ্য আইডি:")) ?>
                                <?= $productId > 0
                                    ? $productId
                                    : e(myOrdersText(
                                        "not_available",
                                        "Not available",
                                        "পাওয়া যায়নি"
                                    ))
                                ?>
                            </p>

                            <p>
                                <?= e(myOrdersText("unit_price", "Unit Price:", "একক মূল্য:")) ?>
                                ৳<?= number_format(
                                    (float)$item["unit_price"],
                                    2
                                ) ?>
                            </p>

                            <p>
                                <?= e(myOrdersText("quantity", "Quantity:", "পরিমাণ:")) ?>
                                <?= max(0, (int)$item["quantity"]) ?>
                            </p>

                            <p class="item-subtotal">
                                <?= e(myOrdersText("subtotal", "Subtotal:", "উপমোট:")) ?>
                                ৳<?= number_format(
                                    (float)$item["subtotal"],
                                    2
                                ) ?>
                            </p>

                            <!-- Product Review -->

                            <?php if (
                                $canReviewProduct &&
                                $productId > 0
                            ): ?>

                                <?php if ($reviewStatus === null): ?>

                                    <a
                                        href="write_review.php?order_id=<?= $orderId ?>&amp;product_id=<?= $productId ?>&amp;lang=<?= e(rawurlencode($lang)) ?>"
                                        class="review-btn"
                                    >
                                        ★ <?= e(myOrdersText(
                                            "write_review",
                                            "Write a Review",
                                            "রিভিউ লিখুন"
                                        )) ?>
                                    </a>

                                <?php else: ?>

                                    <span class="review-submitted">
                                        ★ <?= e(myOrdersText(
                                            "review_submitted",
                                            "Review Submitted",
                                            "রিভিউ জমা দেওয়া হয়েছে"
                                        )) ?>
                                        (<?= e(getReviewStatusLabel($reviewStatus)) ?>)
                                    </span>

                                <?php endif; ?>

                            <?php endif; ?>

                        </div>

                    </div>

                <?php endforeach; ?>

                <!-- Order and Customer Information -->

                <div class="information-grid">

                    <div class="info-box">

                        <h3>
                            <?= e(myOrdersText(
                                "order_information",
                                "Order Information",
                                "অর্ডারের তথ্য"
                            )) ?>
                        </h3>

                        <p>
                            <?= e(myOrdersText(
                                "total_products",
                                "Total Products:",
                                "মোট পণ্য:"
                            )) ?>
                            <?= count($items) ?>
                        </p>

                        <p>
                            <?= e(myOrdersText(
                                "total_quantity",
                                "Total Quantity:",
                                "মোট পরিমাণ:"
                            )) ?>
                            <?= $totalQuantity ?>
                        </p>

                        <p>
                            <?= e(myOrdersText(
                                "payment_method",
                                "Payment Method:",
                                "পেমেন্ট পদ্ধতি:"
                            )) ?>
                            <?= e(getPaymentMethodLabel($paymentMethod)) ?>
                        </p>

                        <p>
                            <?= e(myOrdersText(
                                "payment_status",
                                "Payment Status:",
                                "পেমেন্টের অবস্থা:"
                            )) ?>
                            <?= e(getPaymentStatusLabel($paymentStatus)) ?>
                        </p>

                        <p class="total-price">
                            <?= e(myOrdersText(
                                "grand_total",
                                "Grand Total:",
                                "সর্বমোট:"
                            )) ?>
                            ৳<?= number_format(
                                (float)$order["total_price"],
                                2
                            ) ?>
                        </p>

                        <?php if (
                            $paymentStatus === "Paid" ||
                            $verifiedPaidAmount > 0
                        ): ?>

                            <p>
                                <strong>
                                    <?= e(myOrdersText(
                                        "verified_paid_amount",
                                        "Verified Paid Amount:",
                                        "যাচাইকৃত পরিশোধিত অর্থ:"
                                    )) ?>
                                </strong>
                                ৳<?= number_format(
                                    $verifiedPaidAmount,
                                    2
                                ) ?>
                            </p>

                        <?php endif; ?>

                    </div>

                    <div class="info-box">

                        <h3>
                            <?= e(myOrdersText(
                                "customer_delivery_information",
                                "Customer & Delivery Information",
                                "গ্রাহক ও ডেলিভারির তথ্য"
                            )) ?>
                        </h3>

                        <p>
                            <strong><?= e(myOrdersText("name", "Name:", "নাম:")) ?></strong>
                            <?= e($order["customer_name"] ?? "") ?>
                        </p>

                        <p>
                            <strong><?= e(myOrdersText("phone", "Phone:", "ফোন:")) ?></strong>
                            <?= e($order["phone"] ?? "") ?>
                        </p>

                        <p>
                            <strong><?= e(myOrdersText("address", "Address:", "ঠিকানা:")) ?></strong>
                            <?= nl2br(e($order["address"] ?? "")) ?>
                        </p>

                    </div>

                </div>

                <!-- Payment Submission Details -->

                <?php if (isMobilePayment($paymentMethod)): ?>

                    <div class="payment-box">

                        <h3>
                            <?= e(myOrdersText(
                                "mobile_payment_details",
                                "Payment Details",
                                "পেমেন্টের বিবরণ"
                            )) ?>
                        </h3>

                        <p>
                            <strong><?= e(myOrdersText(
                                "payment_method",
                                "Payment Method:",
                                "পেমেন্ট পদ্ধতি:"
                            )) ?></strong>
                            <?= e(getPaymentMethodLabel($paymentMethod)) ?>
                        </p>

                        <p>
                            <strong><?= e(myOrdersText(
                                "payment_status",
                                "Payment Status:",
                                "পেমেন্টের অবস্থা:"
                            )) ?></strong>
                            <?= e(getPaymentStatusLabel($paymentStatus)) ?>
                        </p>

                        <p>
                            <strong><?= e(myOrdersText(
                                "submission_status",
                                "Submission Status:",
                                "জমার অবস্থা:"
                            )) ?></strong>

                            <span class="payment-badge <?= e(
                                getSubmissionClass($submissionStatus)
                            ) ?>">
                                <?= e(getSubmissionLabel($submissionStatus)) ?>
                            </span>

                        </p>

                        <?php if (
                            isset($order["submitted_amount"]) &&
                            $order["submitted_amount"] !== null
                        ): ?>

                            <p>
                                <strong><?= e(myOrdersText(
                                    "submitted_payment_amount",
                                    "Submitted Payment Amount:",
                                    "জমা দেওয়া পেমেন্টের পরিমাণ:"
                                )) ?></strong>
                                ৳<?= number_format(
                                    (float)$order["submitted_amount"],
                                    2
                                ) ?>
                            </p>

                        <?php endif; ?>

                        <?php if (!empty($order["sender_number"])): ?>

                            <p>
                                <strong><?= e(myOrdersText(
                                    "sender_number",
                                    "Sender Number:",
                                    "প্রেরকের নম্বর:"
                                )) ?></strong>
                                <?= e($order["sender_number"]) ?>
                            </p>

                        <?php endif; ?>

                        <?php if (!empty($order["transaction_id"])): ?>

                            <p>
                                <strong><?= e(myOrdersText(
                                    "transaction_id",
                                    "Transaction ID:",
                                    "ট্রানজ্যাকশন আইডি:"
                                )) ?></strong>
                                <?= e($order["transaction_id"]) ?>
                            </p>

                        <?php endif; ?>

                        <?php if (!empty($order["submitted_at"])): ?>

                            <p>
                                <strong><?= e(myOrdersText(
                                    "submitted_at",
                                    "Submitted At:",
                                    "জমা দেওয়ার সময়:"
                                )) ?></strong>
                                <?= e(formatDate($order["submitted_at"])) ?>
                            </p>

                        <?php endif; ?>

                        <?php if (!empty($order["admin_note"])): ?>

                            <div class="payment-rejection-note">

                                <strong><?= e(myOrdersText(
                                    "admin_note",
                                    "Admin Note:",
                                    "অ্যাডমিনের মন্তব্য:"
                                )) ?></strong><br>

                                <?= nl2br(e($order["admin_note"])) ?>

                            </div>

                        <?php endif; ?>

                        <?php if ($submissionStatus === "Pending"): ?>

                            <div class="payment-warning">
                                <?= e(myOrdersText(
                                    "payment_submitted_wait",
                                    "Your transaction details have been submitted. Please wait for admin verification.",
                                    "আপনার লেনদেনের তথ্য জমা দেওয়া হয়েছে। অনুগ্রহ করে অ্যাডমিনের যাচাইয়ের জন্য অপেক্ষা করুন।"
                                )) ?>
                            </div>

                        <?php elseif ($submissionStatus === "Approved"): ?>

                            <div class="payment-success">
                                <?= e(myOrdersText(
                                    "payment_submission_approved",
                                    "Your payment submission has been approved.",
                                    "আপনার পেমেন্টের তথ্য অনুমোদিত হয়েছে।"
                                )) ?>
                            </div>

                        <?php elseif ($submissionStatus === "Rejected"): ?>

                            <div class="payment-rejection-note">
                                <?= e(myOrdersText(
                                    "payment_submission_rejected",
                                    "Your previous payment submission was rejected. Please check the admin note and submit the correct transaction details again.",
                                    "আপনার আগের পেমেন্টের তথ্য বাতিল করা হয়েছে। অনুগ্রহ করে অ্যাডমিনের মন্তব্য দেখে সঠিক লেনদেনের তথ্য আবার জমা দিন।"
                                )) ?>
                            </div>

                        <?php elseif ($paymentStatus === "Pending"): ?>

                            <div class="payment-warning">
                                <?= e(myOrdersText(
                                    "payment_not_submitted",
                                    "Payment details have not been submitted yet. Please submit your transaction information.",
                                    "এখনো পেমেন্টের তথ্য জমা দেওয়া হয়নি। অনুগ্রহ করে আপনার লেনদেনের তথ্য জমা দিন।"
                                )) ?>
                            </div>

                        <?php endif; ?>

                        <?php if ($canSubmitPayment): ?>

                            <a
                                href="submit_payment.php?order_id=<?= $orderId ?>&amp;lang=<?= e(rawurlencode($lang)) ?>"
                                class="payment-action"
                            >
                                <?= e(myOrdersText(
                                    $submissionStatus === "Rejected"
                                        ? "resubmit_payment_details"
                                        : "submit_payment_details",
                                    $submissionStatus === "Rejected"
                                        ? "Resubmit Payment Details"
                                        : "Submit Payment Details",
                                    $submissionStatus === "Rejected"
                                        ? "পেমেন্টের তথ্য আবার জমা দিন"
                                        : "পেমেন্টের তথ্য জমা দিন"
                                )) ?>
                                →
                            </a>

                        <?php endif; ?>

                    </div>

                <?php else: ?>

                    <div class="payment-box">

                        <h3>
                            <?= e(myOrdersText(
                                "payment_information",
                                "Payment Information",
                                "পেমেন্টের তথ্য"
                            )) ?>
                        </h3>

                        <p>
                            <strong><?= e(myOrdersText(
                                "payment_method",
                                "Payment Method:",
                                "পেমেন্ট পদ্ধতি:"
                            )) ?></strong>
                            <?= e(getPaymentMethodLabel($paymentMethod)) ?>
                        </p>

                        <p>
                            <strong><?= e(myOrdersText(
                                "payment_status",
                                "Payment Status:",
                                "পেমেন্টের অবস্থা:"
                            )) ?></strong>
                            <?= e(getPaymentStatusLabel($paymentStatus)) ?>
                        </p>

                        <?php if ($paymentMethod === "Cash on Delivery"): ?>

                            <p>
                                <?= e(myOrdersText(
                                    "cod_collection_note",
                                    "Payment will be collected during delivery.",
                                    "ডেলিভারির সময় পেমেন্ট সংগ্রহ করা হবে।"
                                )) ?>
                            </p>

                        <?php endif; ?>

                    </div>

                <?php endif; ?>

                <!-- Customer Installation Details and Confirmation -->

                <?php if ($installation !== null): ?>

                    <?php

                        $installationId = (int)$installation["id"];

                        $installationStatus = (string)$installation["status"];

                        $installationConfirmed = !empty(
                            $installation["customer_confirmed_at"]
                        ) && $installation["customer_confirmed_at"] !== "0000-00-00 00:00:00";

                        $assignedTechnicianId = (int)(
                            $installation["technician_id"] ?? 0
                        );

                        $technicianReviewStatus =
                            $technicianReviews[$installationId] ?? null;

                        $canReviewTechnician = (
                            $installationStatus === "Completed" &&
                            $installationConfirmed &&
                            $assignedTechnicianId > 0
                        );

                        // The installation commission is not a separate
                        // customer installation charge.

                        $confirmationPrompt = myOrdersText(
                            "confirm_installation_prompt",
                            "Are you sure you want to confirm that this installation is completed?",
                            "আপনি কি নিশ্চিত যে এই ইনস্টলেশনের কাজ সম্পন্ন হয়েছে?"
                        );

                        $confirmationPromptJson = json_encode(
                            $confirmationPrompt,
                            JSON_HEX_APOS |
                            JSON_HEX_QUOT |
                            JSON_HEX_TAG |
                            JSON_HEX_AMP
                        );

                        if ($confirmationPromptJson === false) {
                            $confirmationPromptJson = '"Confirm installation?"';
                        }

                    ?>

                    <div class="installation-box">

                        <h3>
                            <?= e(myOrdersText(
                                "installation_information",
                                "Installation Information",
                                "ইনস্টলেশনের তথ্য"
                            )) ?>
                        </h3>

                        <p>
                            <strong>
                                <?= e(myOrdersText(
                                    "installation_id",
                                    "Installation ID:",
                                    "ইনস্টলেশন আইডি:"
                                )) ?>
                            </strong>
                            #<?= $installationId ?>
                        </p>

                        <p>
                            <strong>
                                <?= e(myOrdersText(
                                    "installation_status",
                                    "Installation Status:",
                                    "ইনস্টলেশনের অবস্থা:"
                                )) ?>
                            </strong>

                            <span class="installation-status <?= e(
                                str_replace(" ", "", $installationStatus)
                            ) ?>">
                                <?= e(getInstallationStatusLabel($installationStatus)) ?>
                            </span>
                        </p>

                        <?php if (!empty($installation["completed_at"])): ?>

                            <p>
                                <strong>
                                    <?= e(myOrdersText(
                                        "installation_completed_at",
                                        "Completed At:",
                                        "সম্পন্ন হওয়ার সময়:"
                                    )) ?>
                                </strong>
                                <?= e(formatDate($installation["completed_at"])) ?>
                            </p>

                        <?php endif; ?>

                        <?php if ($installationConfirmed): ?>

                            <div class="payment-success">

                                <strong>
                                    <?= e(myOrdersText(
                                        "installation_customer_confirmed",
                                        "Installation Confirmed",
                                        "ইনস্টলেশন নিশ্চিত করা হয়েছে"
                                    )) ?>
                                </strong>

                                <p>
                                    <?= e(myOrdersText(
                                        "installation_confirmation_date",
                                        "Your confirmation date:",
                                        "আপনার নিশ্চিতকরণের তারিখ:"
                                    )) ?>
                                    <?= e(formatDate(
                                        $installation["customer_confirmed_at"]
                                    )) ?>
                                </p>

                                <?= e(myOrdersText(
                                    "technician_earning_review",
                                    "Your confirmation has been recorded. The technician's commission is subject to verified product payment and admin review. Confirmation does not mean that the commission has already been approved or paid.",
                                    "আপনার নিশ্চিতকরণ সংরক্ষণ করা হয়েছে। টেকনিশিয়ানের কমিশন যাচাইকৃত পণ্যের পেমেন্ট এবং অ্যাডমিনের পর্যালোচনার ওপর নির্ভরশীল। নিশ্চিতকরণ মানেই কমিশন অনুমোদিত বা পরিশোধিত হয়েছে এমন নয়।"
                                )) ?>

                            </div>

                        <?php elseif ($installationStatus === "Completed"): ?>

                            <div class="payment-warning">

                                <?= e(myOrdersText(
                                    "installation_confirmation_required",
                                    "The technician has marked this installation as completed. Please confirm that the installation work has been completed satisfactorily.",
                                    "টেকনিশিয়ান এই ইনস্টলেশনটি সম্পন্ন হিসেবে চিহ্নিত করেছেন। অনুগ্রহ করে নিশ্চিত করুন যে ইনস্টলেশনের কাজ সন্তোষজনকভাবে সম্পন্ন হয়েছে।"
                                )) ?>

                            </div>

                            <form
                                action="confirm_installation.php?lang=<?= e(rawurlencode($lang)) ?>"
                                method="POST"
                                class="installation-confirm-form"
                                onsubmit="return confirm(<?= e($confirmationPromptJson) ?>);"
                            >

                                <input
                                    type="hidden"
                                    name="order_id"
                                    value="<?= $orderId ?>"
                                >

                                <input
                                    type="hidden"
                                    name="customer_installation_csrf"
                                    value="<?= e($customerInstallationCsrf) ?>"
                                >

                                <button
                                    type="submit"
                                    class="payment-action"
                                >
                                    ✓
                                    <?= e(myOrdersText(
                                        "confirm_installation",
                                        "Confirm Installation",
                                        "ইনস্টলেশন নিশ্চিত করুন"
                                    )) ?>
                                </button>

                            </form>

                        <?php elseif ($installationStatus === "Cancelled"): ?>

                            <div class="payment-rejection-note">
                                <?= e(myOrdersText(
                                    "installation_cancelled_message",
                                    "This installation has been cancelled. Please contact SolarMan support if you need assistance.",
                                    "এই ইনস্টলেশনটি বাতিল করা হয়েছে। সহায়তার প্রয়োজন হলে SolarMan সাপোর্টের সাথে যোগাযোগ করুন।"
                                )) ?>
                            </div>

                        <?php else: ?>

                            <div class="payment-warning">
                                <?= e(myOrdersText(
                                    "installation_waiting_technician",
                                    "Your installation is waiting for the technician to complete the work. You can confirm it after the technician marks it as completed.",
                                    "আপনার ইনস্টলেশনের কাজ সম্পন্ন করার জন্য টেকনিশিয়ানের অপেক্ষা করা হচ্ছে। টেকনিশিয়ান কাজ সম্পন্ন হিসেবে চিহ্নিত করার পর আপনি নিশ্চিত করতে পারবেন।"
                                )) ?>
                            </div>

                        <?php endif; ?>

                        <!-- Technician Review -->

                        <?php if ($canReviewTechnician): ?>

                            <div class="technician-review-box">

                                <h3>
                                    ★
                                    <?= e(myOrdersText(
                                        "technician_review",
                                        "Technician Review",
                                        "টেকনিশিয়ান রিভিউ"
                                    )) ?>
                                </h3>

                                <p>
                                    <?= e(myOrdersText(
                                        "technician_review_description",
                                        "Share your experience with the technician who completed your installation.",
                                        "আপনার ইনস্টলেশনের কাজ সম্পন্ন করা টেকনিশিয়ান সম্পর্কে আপনার অভিজ্ঞতা জানান।"
                                    )) ?>
                                </p>

                                <?php if ($technicianReviewStatus === null): ?>

                                    <a
                                        href="write_technician_review.php?installation_id=<?= $installationId ?>&amp;lang=<?= e(rawurlencode($lang)) ?>"
                                        class="review-btn technician-review-btn"
                                    >
                                        ★
                                        <?= e(myOrdersText(
                                            "write_technician_review",
                                            "Write Technician Review",
                                            "টেকনিশিয়ান রিভিউ লিখুন"
                                        )) ?>
                                    </a>

                                <?php else: ?>

                                    <div class="technician-review-status">

                                        <strong>
                                            <?= e(myOrdersText(
                                                "technician_review_submitted",
                                                "Technician Review Submitted",
                                                "টেকনিশিয়ান রিভিউ জমা দেওয়া হয়েছে"
                                            )) ?>
                                        </strong>

                                        <span class="payment-badge <?= e(
                                            getSubmissionClass($technicianReviewStatus)
                                        ) ?>">
                                            <?= e(
                                                getReviewStatusLabel($technicianReviewStatus)
                                            ) ?>
                                        </span>

                                        <?php if ($technicianReviewStatus === "Pending"): ?>

                                            <p>
                                                <?= e(myOrdersText(
                                                    "technician_review_pending_message",
                                                    "Your review has been submitted and is waiting for admin approval.",
                                                    "আপনার রিভিউ জমা হয়েছে এবং অ্যাডমিনের অনুমোদনের অপেক্ষায় রয়েছে।"
                                                )) ?>
                                            </p>

                                        <?php elseif ($technicianReviewStatus === "Approved"): ?>

                                            <p>
                                                <?= e(myOrdersText(
                                                    "technician_review_approved_message",
                                                    "Your review has been approved.",
                                                    "আপনার রিভিউ অনুমোদিত হয়েছে।"
                                                )) ?>
                                            </p>

                                        <?php elseif ($technicianReviewStatus === "Rejected"): ?>

                                            <p>
                                                <?= e(myOrdersText(
                                                    "technician_review_rejected_message",
                                                    "Your review was rejected by the admin.",
                                                    "আপনার রিভিউ অ্যাডমিন বাতিল করেছেন।"
                                                )) ?>
                                            </p>

                                        <?php endif; ?>

                                    </div>

                                <?php endif; ?>

                            </div>

                        <?php endif; ?>

                    </div>

                <?php endif; ?>

                <!-- Order Tracking -->

                <div class="progress-section">

                    <h3>
                        <?= e(myOrdersText(
                            "order_progress",
                            "Order Progress",
                            "অর্ডারের অগ্রগতি"
                        )) ?>
                    </h3>

                    <?php if ($status === "Rejected"): ?>

                        <div class="progress-message rejected-message">

                            <strong>
                                <?= e(myOrdersText(
                                    "order_rejected",
                                    "Order Rejected",
                                    "অর্ডার বাতিল হয়েছে"
                                )) ?>
                            </strong><br>

                            <?= e(getStatusDescription($status)) ?>

                            <?= e(myOrdersText(
                                "contact_support_note",
                                "Please contact SolarMan support if you need assistance.",
                                "সহায়তার প্রয়োজন হলে অনুগ্রহ করে SolarMan সাপোর্টের সাথে যোগাযোগ করুন।"
                            )) ?>

                        </div>

                    <?php else: ?>

                        <div class="progress-tracker">

                            <?php

                                $steps = [
                                    "Pending",
                                    "Approved",
                                    "Processing",
                                    "Completed"
                                ];

                            ?>

                            <?php foreach ($steps as $index => $step): ?>

                                <?php

                                    $stepNumber = $index + 1;

                                    $done = $currentStep >= $stepNumber;

                                ?>

                                <div class="progress-step <?= $done ? "done" : "" ?>">

                                    <div class="step-circle">
                                        <?= $done ? "✓" : $stepNumber ?>
                                    </div>

                                    <span>
                                        <?= e(getStatusLabel($step)) ?>
                                    </span>

                                </div>

                            <?php endforeach; ?>

                        </div>

                        <div class="progress-message">

                            <?php if (
                                $progressStatus === "Completed" &&
                                $status !== "Completed"
                            ): ?>

                                <?= e(myOrdersText(
                                    "installation_completed_order_progress",
                                    "Your installation has been completed and confirmed successfully.",
                                    "আপনার ইনস্টলেশন সফলভাবে সম্পন্ন এবং নিশ্চিত করা হয়েছে।"
                                )) ?>

                            <?php else: ?>

                                <?= e(getStatusDescription($status)) ?>

                            <?php endif; ?>

                        </div>

                    <?php endif; ?>

                </div>

            </section>

        <?php endforeach; ?>

    <?php else: ?>

        <div class="empty">

            <h2>
                <?= e(myOrdersText(
                    "no_orders_found",
                    "No Orders Found!",
                    "কোনো অর্ডার পাওয়া যায়নি!"
                )) ?>
            </h2>

            <p>
                <?= e(myOrdersText(
                    "no_orders_message",
                    "You have not placed any orders yet. Explore our solar products to get started.",
                    "আপনি এখনো কোনো অর্ডার করেননি। শুরু করতে আমাদের সোলার পণ্যগুলো দেখুন।"
                )) ?>
            </p>

            <a href="<?= e($exploreUrl) ?>" class="shop-btn">
                <?= e(myOrdersText(
                    "browse_solar_products",
                    "Browse Solar Products",
                    "সোলার পণ্য দেখুন"
                )) ?>
            </a>

        </div>

    <?php endif; ?>

</main>

<footer>

    &copy; <?= date("Y") ?> SolarMan.
    <?= e(myOrdersText(
        "company_description",
        "Solar Plant Installation and Management System",
        "সোলার প্ল্যান্ট স্থাপন ও ব্যবস্থাপনা সিস্টেম"
    )) ?>.

</footer>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
