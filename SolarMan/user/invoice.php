<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function invoiceText(
    string $key,
    string $english,
    string $bangla
): string {
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Translate order status for display
// ---------------------------------------------------------

function invoiceStatusLabel(string $status): string
{
    return match ($status) {
        "Pending" => invoiceText(
            "pending",
            "Pending",
            "অপেক্ষমাণ"
        ),

        "Approved" => invoiceText(
            "approved",
            "Approved",
            "অনুমোদিত"
        ),

        "Processing" => invoiceText(
            "processing",
            "Processing",
            "প্রক্রিয়াধীন"
        ),

        "Completed" => invoiceText(
            "completed",
            "Completed",
            "সম্পন্ন"
        ),

        "Rejected" => invoiceText(
            "rejected",
            "Rejected",
            "বাতিল"
        ),

        "Cancelled" => invoiceText(
            "cancelled",
            "Cancelled",
            "বাতিল"
        ),

        default => $status
    };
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

    exit(invoiceText(
        "unauthorized_access",
        "Unauthorized access.",
        "অননুমোদিত প্রবেশ।"
    ));
}

$userId = (int)$userId;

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
// Format invoice date
// ---------------------------------------------------------

function formatInvoiceDate($date): string
{
    if (!is_string($date) || trim($date) === "") {
        return invoiceText(
            "not_available",
            "Not available",
            "পাওয়া যায়নি"
        );
    }

    $timestamp = strtotime($date);

    return $timestamp !== false
        ? date("d M Y, h:i A", $timestamp)
        : invoiceText(
            "not_available",
            "Not available",
            "পাওয়া যায়নি"
        );
}

// ---------------------------------------------------------
// Validate order ID
// ---------------------------------------------------------

$orderId = filter_input(
    INPUT_GET,
    "order_id",
    FILTER_VALIDATE_INT
);

if (
    $orderId === false ||
    $orderId === null ||
    $orderId < 1
) {
    http_response_code(400);

    exit(invoiceText(
        "invalid_invoice_request",
        "Invalid invoice request.",
        "ইনভয়েসের অনুরোধটি সঠিক নয়।"
    ));
}

$orderId = (int)$orderId;

// ---------------------------------------------------------
// Fetch only this customer's order
// ---------------------------------------------------------

try {

    $stmt = $pdo->prepare("
        SELECT
            id,
            user_id,
            product_id,
            customer_name,
            phone,
            address,
            quantity,
            unit_price,
            total_price,
            status,
            payment_method,
            payment_status,
            created_at
        FROM orders
        WHERE id = ?
          AND user_id = ?
        LIMIT 1
    ");

    $stmt->execute([
        $orderId,
        $userId
    ]);

    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        http_response_code(404);

        exit(invoiceText(
            "invoice_not_found",
            "Invoice not found or you do not have permission to view it.",
            "ইনভয়েসটি পাওয়া যায়নি অথবা এটি দেখার অনুমতি আপনার নেই।"
        ));
    }

    // -----------------------------------------------------
    // Fetch order products
    // -----------------------------------------------------

    $itemsStmt = $pdo->prepare("
        SELECT
            oi.product_id,
            oi.quantity,
            oi.unit_price,
            oi.subtotal,
            p.name AS product_name,
            p.category AS product_category
        FROM order_items oi
        LEFT JOIN products p
            ON oi.product_id = p.id
        WHERE oi.order_id = ?
        ORDER BY oi.id ASC
    ");

    $itemsStmt->execute([$orderId]);

    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    // -----------------------------------------------------
    // Legacy order fallback
    // -----------------------------------------------------

    if (empty($items)) {

        $fallbackStmt = $pdo->prepare("
            SELECT
                o.product_id,
                o.quantity,
                o.unit_price,
                o.total_price AS subtotal,
                p.name AS product_name,
                p.category AS product_category
            FROM orders o
            LEFT JOIN products p
                ON o.product_id = p.id
            WHERE o.id = ?
            LIMIT 1
        ");

        $fallbackStmt->execute([$orderId]);

        $items = $fallbackStmt->fetchAll(PDO::FETCH_ASSOC);
    }

} catch (Throwable $exception) {

    error_log(
        "Invoice Error: " . $exception->getMessage()
    );

    http_response_code(500);

    exit(invoiceText(
        "invoice_generation_error",
        "Unable to generate this invoice. Please try again later.",
        "ইনভয়েস তৈরি করা সম্ভব হয়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
    ));
}

// ---------------------------------------------------------
// Calculate invoice quantities and item subtotals
// ---------------------------------------------------------

$totalQuantity = 0;

foreach ($items as &$item) {

    $quantity = max(0, (int)($item["quantity"] ?? 0));

    $unitPrice = max(
        0,
        (float)($item["unit_price"] ?? 0)
    );

    $item["quantity"] = $quantity;
    $item["unit_price"] = $unitPrice;

    $item["subtotal"] = isset($item["subtotal"])
        ? (float)$item["subtotal"]
        : ($unitPrice * $quantity);

    $totalQuantity += $quantity;
}

unset($item);

// Stored order total remains authoritative.
$grandTotal = (float)($order["total_price"] ?? 0);

$paymentMethod = $order["payment_method"] ?? "Cash on Delivery";
$paymentStatus = $order["payment_status"] ?? "Pending";
$orderStatus = (string)($order["status"] ?? "");

// ---------------------------------------------------------
// Translate payment method for display
// ---------------------------------------------------------

$paymentMethodLabels = [

    "Cash on Delivery" => invoiceText(
        "cash_on_delivery",
        "Cash on Delivery",
        "ক্যাশ অন ডেলিভারি"
    ),

    "bKash" => "bKash",
    "Nagad" => "Nagad",
    "Rocket" => "Rocket"
];

$displayPaymentMethod = $paymentMethodLabels[$paymentMethod]
    ?? $paymentMethod;

// ---------------------------------------------------------
// Translate payment status for display
// ---------------------------------------------------------

$paymentStatusLabels = [

    "Pending" => invoiceText(
        "pending",
        "Pending",
        "অপেক্ষমাণ"
    ),

    "Paid" => invoiceText(
        "paid",
        "Paid",
        "পরিশোধিত"
    ),

    "Failed" => invoiceText(
        "failed",
        "Failed",
        "ব্যর্থ"
    ),

    "Refunded" => invoiceText(
        "refunded",
        "Refunded",
        "ফেরত দেওয়া হয়েছে"
    ),

    "Approved" => invoiceText(
        "approved",
        "Approved",
        "অনুমোদিত"
    ),

    "Rejected" => invoiceText(
        "rejected",
        "Rejected",
        "বাতিল"
    )
];

$displayPaymentStatus = $paymentStatusLabels[$paymentStatus]
    ?? $paymentStatus;

// ---------------------------------------------------------
// Calculate dynamic cart count
// ---------------------------------------------------------

$cartCount = 0;

if (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"])) {

    foreach ($_SESSION["cart"] as $cartItem) {

        $quantity = is_array($cartItem)
            ? ($cartItem["quantity"] ?? 0)
            : $cartItem;

        $quantity = filter_var(
            $quantity,
            FILTER_VALIDATE_INT
        );

        if ($quantity !== false && $quantity > 0) {
            $cartCount += $quantity;
        }
    }
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$langQuery = "?lang=" . rawurlencode($lang);

$homeUrl = "/SolarMan/index.php" . $langQuery;
$dashboardUrl = "/SolarMan/user/user.php" . $langQuery;
$cartUrl = "/SolarMan/user/cart.php" . $langQuery;
$profileUrl = "/SolarMan/user/profile.php" . $langQuery;
$logoutUrl = "/SolarMan/logout.php" . $langQuery;
$ordersUrl = "/SolarMan/user/my_orders.php" . $langQuery;

// Language toggle URLs
$banglaLanguageUrl = languageUrl("bn");
$englishLanguageUrl = languageUrl("en");

// Correct HTML language attribute.
$htmlLang = $lang === "en" ? "en" : "bn";

?>

<!DOCTYPE html>
<html lang="<?= e($htmlLang) ?>">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(invoiceText("invoice", "Invoice", "ইনভয়েস")) ?>
        #<?= (int)$order["id"] ?> | SolarMan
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
        }

        .container {
            max-width: 1150px;
            margin: auto;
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
        }

        .logo img {
            width: 230px;
            height: 65px;
            object-fit: contain;
            display: block;
        }

        .header-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 18px;
        }

        .header-right {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 18px;
        }

        .header-right a {
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
            font-size: 14px;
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
           Standard Sliding Language Switcher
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

        .invoice-container {
            max-width: 950px;
            margin: 0 auto;
            background: #fff;
            padding: 35px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .invoice-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
            padding-bottom: 25px;
            border-bottom: 3px solid #176b43;
        }

        .company-details {
            margin-top: 8px;
            color: #687572;
            font-size: 13px;
            line-height: 1.7;
        }

        .invoice-title {
            text-align: right;
        }

        .invoice-title h1 {
            margin: 0 0 10px;
            color: #176b43;
            font-size: 30px;
        }

        .invoice-title p {
            margin: 6px 0;
            color: #687572;
            font-size: 14px;
        }

        .invoice-info {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin: 30px 0;
        }

        .info-box {
            background: #f3f6f4;
            padding: 20px;
            border-radius: 9px;
            border: 1px solid #e5ebe7;
            min-width: 0;
        }

        .info-box h3 {
            color: #176b43;
            font-size: 15px;
            margin: 0 0 14px;
        }

        .info-box p {
            margin: 8px 0;
            font-size: 14px;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .section-title {
            color: #176b43;
            margin: 30px 0 15px;
            font-size: 19px;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
            border-radius: 9px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 600px;
        }

        th,
        td {
            padding: 13px 12px;
            border-bottom: 1px solid #e5ebe7;
            text-align: left;
            font-size: 14px;
        }

        th {
            background: #176b43;
            color: #fff;
            white-space: nowrap;
        }

        tbody tr:hover {
            background: #f8fbf9;
        }

        .right {
            text-align: right;
        }

        .total-section {
            margin-top: 25px;
            margin-left: auto;
            max-width: 350px;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            padding: 10px 0;
            border-bottom: 1px solid #edf0ee;
            font-size: 15px;
        }

        .grand-total {
            color: #176b43;
            font-size: 21px;
            font-weight: bold;
            border-bottom: none;
            padding-top: 15px;
        }

        .payment-note {
            margin-top: 25px;
            padding: 15px;
            border-radius: 8px;
            background: #e0f4e8;
            color: #176b43;
            font-size: 14px;
            line-height: 1.7;
            overflow-wrap: anywhere;
        }

        .footer-note {
            text-align: center;
            border-top: 1px solid #e5ebe7;
            margin-top: 35px;
            padding-top: 20px;
            color: #78837d;
            font-size: 13px;
            line-height: 1.7;
        }

        .actions {
            max-width: 950px;
            margin: 20px auto 0;
            display: flex;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-block;
            padding: 12px 20px;
            border-radius: 7px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
            font-family: Arial, sans-serif;
        }

        .back-btn {
            background: #e5ece8;
            color: #234b38;
        }

        .back-btn:hover {
            background: #d8e5dd;
        }

        .print-btn {
            background: #176b43;
            color: #fff;
        }

        .print-btn:hover {
            background: #267447;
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

            .header-actions {
                justify-content: center;
                width: 100%;
            }

            .header-right {
                justify-content: center;
                gap: 14px;
            }

            .language-switcher {
                width: 150px;
                margin: 0;
            }

            .invoice-container {
                padding: 20px;
            }

            .invoice-header {
                flex-direction: column;
                align-items: flex-start;
            }

            .invoice-title {
                text-align: left;
            }

            .invoice-title h1 {
                font-size: 26px;
            }

            .invoice-info {
                grid-template-columns: 1fr;
                gap: 15px;
            }

            .total-section {
                max-width: 100%;
            }

            .actions {
                flex-direction: column;
            }

            .btn {
                text-align: center;
                width: 100%;
            }
        }

        @media print {

            @page {
                size: A4;
                margin: 15mm;
            }

            body {
                padding: 0;
                background: #fff;
                color: #24352c;
            }

            .topbar,
            .actions {
                display: none !important;
            }

            .container,
            .invoice-container {
                max-width: none;
                margin: 0;
                padding: 0;
                box-shadow: none;
                border-radius: 0;
            }

            .invoice-container {
                border: none;
            }

            .table-wrapper {
                overflow: visible;
            }

            table {
                min-width: 0;
            }

            th {
                background: #176b43 !important;
                color: #fff !important;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .info-box,
            .payment-note {
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            tbody tr:hover {
                background: transparent;
            }
        }

    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <!-- Invoice -->

    <div class="invoice-container">

        <div class="invoice-header">

            <div class="company">

                <div class="company-details">

                    <?= e(invoiceText(
                        "company_description",
                        "Solar Plant Installation and Management System",
                        "সোলার প্ল্যান্ট স্থাপন ও ব্যবস্থাপনা সিস্টেম"
                    )) ?>

                </div>

            </div>

            <div class="invoice-title">

                <h1>
                    <?= e(invoiceText(
                        "invoice",
                        "INVOICE",
                        "ইনভয়েস"
                    )) ?>
                </h1>

                <p>
                    <?= e(invoiceText(
                        "invoice_no",
                        "Invoice No:",
                        "ইনভয়েস নম্বর:"
                    )) ?>

                    <strong>SM-<?= (int)$order["id"] ?></strong>
                </p>

                <p>
                    <?= e(invoiceText(
                        "order_date",
                        "Order Date:",
                        "অর্ডারের তারিখ:"
                    )) ?>

                    <?= e(formatInvoiceDate($order["created_at"] ?? null)) ?>
                </p>

            </div>

        </div>

        <!-- Customer and Order Information -->

        <div class="invoice-info">

            <div class="info-box">

                <h3>
                    <?= e(invoiceText(
                        "bill_to",
                        "BILL TO",
                        "বিল প্রাপক"
                    )) ?>
                </h3>

                <p>
                    <strong><?= e($order["customer_name"]) ?></strong>
                </p>

                <p>
                    <?= e(invoiceText(
                        "phone",
                        "Phone:",
                        "ফোন:"
                    )) ?>

                    <?= e($order["phone"]) ?>
                </p>

                <p>
                    <?= e(invoiceText(
                        "address",
                        "Address:",
                        "ঠিকানা:"
                    )) ?>

                    <?= nl2br(e($order["address"])) ?>
                </p>

            </div>

            <div class="info-box">

                <h3>
                    <?= e(invoiceText(
                        "order_information",
                        "ORDER INFORMATION",
                        "অর্ডারের তথ্য"
                    )) ?>
                </h3>

                <p>
                    <?= e(invoiceText(
                        "order_id",
                        "Order ID:",
                        "অর্ডার আইডি:"
                    )) ?>

                    #<?= (int)$order["id"] ?>
                </p>

                <p>
                    <?= e(invoiceText(
                        "order_status",
                        "Order Status:",
                        "অর্ডারের অবস্থা:"
                    )) ?>

                    <?= e(invoiceStatusLabel($orderStatus)) ?>
                </p>

                <p>
                    <?= e(invoiceText(
                        "payment_method",
                        "Payment Method:",
                        "পেমেন্ট পদ্ধতি:"
                    )) ?>

                    <?= e($displayPaymentMethod) ?>
                </p>

                <p>
                    <?= e(invoiceText(
                        "payment_status",
                        "Payment Status:",
                        "পেমেন্টের অবস্থা:"
                    )) ?>

                    <?= e($displayPaymentStatus) ?>
                </p>

            </div>

        </div>

        <!-- Order Items -->

        <h2 class="section-title">
            <?= e(invoiceText(
                "order_items",
                "Order Items",
                "অর্ডারের পণ্যসমূহ"
            )) ?>
        </h2>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>
                            <?= e(invoiceText(
                                "product",
                                "Product",
                                "পণ্য"
                            )) ?>
                        </th>

                        <th>
                            <?= e(invoiceText(
                                "category",
                                "Category",
                                "ক্যাটাগরি"
                            )) ?>
                        </th>

                        <th>
                            <?= e(invoiceText(
                                "unit_price",
                                "Unit Price",
                                "একক মূল্য"
                            )) ?>
                        </th>

                        <th>
                            <?= e(invoiceText(
                                "quantity",
                                "Quantity",
                                "পরিমাণ"
                            )) ?>
                        </th>

                        <th class="right">
                            <?= e(invoiceText(
                                "subtotal",
                                "Subtotal",
                                "উপমোট"
                            )) ?>
                        </th>

                    </tr>

                </thead>

                <tbody>

                    <?php if (!empty($items)): ?>

                        <?php foreach ($items as $item): ?>

                            <tr>

                                <td>
                                    <?= e(
                                        $item["product_name"] ??
                                        invoiceText(
                                            "product_unavailable",
                                            "Product no longer available",
                                            "পণ্যটি বর্তমানে পাওয়া যাচ্ছে না"
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <?= e(
                                        $item["product_category"] ??
                                        invoiceText(
                                            "not_available",
                                            "Not available",
                                            "পাওয়া যায়নি"
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    ৳<?= number_format(
                                        (float)$item["unit_price"],
                                        2
                                    ) ?>
                                </td>

                                <td>
                                    <?= (int)$item["quantity"] ?>
                                </td>

                                <td class="right">
                                    ৳<?= number_format(
                                        (float)$item["subtotal"],
                                        2
                                    ) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="5">

                                <?= e(invoiceText(
                                    "no_order_items",
                                    "No order items are available for this invoice.",
                                    "এই ইনভয়েসের জন্য কোনো অর্ডার আইটেম পাওয়া যায়নি।"
                                )) ?>

                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

        <!-- Invoice Totals -->

        <div class="total-section">

            <div class="total-row">

                <span>
                    <?= e(invoiceText(
                        "product_types",
                        "Product Types",
                        "পণ্যের ধরন"
                    )) ?>
                </span>

                <strong><?= count($items) ?></strong>

            </div>

            <div class="total-row">

                <span>
                    <?= e(invoiceText(
                        "total_quantity",
                        "Total Quantity",
                        "মোট পরিমাণ"
                    )) ?>
                </span>

                <strong><?= $totalQuantity ?></strong>

            </div>

            <div class="total-row grand-total">

                <span>
                    <?= e(invoiceText(
                        "grand_total",
                        "Grand Total",
                        "সর্বমোট"
                    )) ?>
                </span>

                <span>
                    ৳<?= number_format($grandTotal, 2) ?>
                </span>

            </div>

        </div>

        <!-- Payment Information -->

        <div class="payment-note">

            <strong>
                <?= e(invoiceText(
                    "payment_information",
                    "Payment Information:",
                    "পেমেন্টের তথ্য:"
                )) ?>
            </strong>

            <?= e(invoiceText(
                "payment_method",
                "Payment method:",
                "পেমেন্ট পদ্ধতি:"
            )) ?>

            <?= e($displayPaymentMethod) ?>.

            <?= e(invoiceText(
                "current_payment_status",
                "Current payment status:",
                "বর্তমান পেমেন্টের অবস্থা:"
            )) ?>

            <?= e($displayPaymentStatus) ?>.

        </div>

        <!-- Invoice Footer -->

        <div class="footer-note">

            <?= e(invoiceText(
                "thank_you",
                "Thank you for choosing SolarMan!",
                "SolarMan বেছে নেওয়ার জন্য আপনাকে ধন্যবাদ!"
            )) ?>

            <br>

            <?= e(invoiceText(
                "electronic_invoice",
                "This invoice was generated electronically by SolarMan.",
                "এই ইনভয়েসটি SolarMan কর্তৃক ইলেকট্রনিকভাবে তৈরি করা হয়েছে।"
            )) ?>

        </div>

    </div>

    <!-- Invoice Actions -->

    <div class="actions">

        <a href="<?= e($ordersUrl) ?>" class="btn back-btn">

            ← <?= e(invoiceText(
                "back_to_my_orders",
                "Back to My Orders",
                "আমার অর্ডারসমূহে ফিরে যান"
            )) ?>

        </a>

        <button
            type="button"
            class="btn print-btn"
            onclick="window.print()"
        >
            <?= e(invoiceText(
                "print_save_pdf",
                "Print / Save as PDF",
                "প্রিন্ট / PDF হিসেবে সংরক্ষণ করুন"
            )) ?>
        </button>

    </div>

</div>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
