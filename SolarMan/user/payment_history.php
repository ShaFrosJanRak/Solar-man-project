<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function paymentHistoryText(
    string $key,
    string $english,
    string $bangla
): string {
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Display translation helpers
// ---------------------------------------------------------

function paymentHistoryStatusText(string $status): string
{
    $translations = [
        "Paid" => "পরিশোধিত",
        "Pending" => "অপেক্ষমাণ",
        "Refunded" => "ফেরত দেওয়া হয়েছে",
        "Failed" => "ব্যর্থ",
        "Not Submitted" => "জমা দেওয়া হয়নি",
        "Approved" => "অনুমোদিত",
        "Rejected" => "প্রত্যাখ্যাত",
        "Completed" => "সম্পন্ন",
        "Processing" => "প্রক্রিয়াধীন",
        "Cancelled" => "বাতিল",
        "Canceled" => "বাতিল",
        "Shipped" => "পাঠানো হয়েছে",
        "Delivered" => "ডেলিভারি সম্পন্ন",
        "Confirmed" => "নিশ্চিত",
        "In Progress" => "চলমান"
    ];

    if (isset($translations[$status])) {
        return languageText($status, $translations[$status]);
    }

    return $status;
}

// ---------------------------------------------------------
// Session validation
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if ($userId === false || $userId === null) {
    http_response_code(403);

    exit(
        e(paymentHistoryText(
            "invalid_session",
            "Invalid user session.",
            "ব্যবহারকারীর সেশন সঠিক নয়।"
        ))
    );
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$languageQuery = "?lang=" . rawurlencode($lang);

$homeUrl = "/SolarMan/index.php" . $languageQuery;
$dashboardUrl = "/SolarMan/user/user.php" . $languageQuery;
$profileUrl = "/SolarMan/user/profile.php" . $languageQuery;
$cartUrl = "/SolarMan/user/cart.php" . $languageQuery;
$logoutUrl = "/SolarMan/logout.php" . $languageQuery;
$exploreUrl = "/SolarMan/view_products.php" . $languageQuery;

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

// ---------------------------------------------------------
// Payment status CSS class
// ---------------------------------------------------------

function paymentStatusClass($status): string
{
    switch ($status) {

        case "Paid":
            return "paid";

        case "Pending":
            return "pending";

        case "Refunded":
            return "refunded";

        case "Failed":
            return "failed";

        default:
            return "not-submitted";
    }
}

// ---------------------------------------------------------
// Submission status CSS class
// ---------------------------------------------------------

function submissionStatusClass($status): string
{
    switch ($status) {

        case "Approved":
            return "paid";

        case "Pending":
            return "pending";

        case "Rejected":
            return "failed";

        default:
            return "not-submitted";
    }
}

// ---------------------------------------------------------
// Format date safely
// ---------------------------------------------------------

function formatPaymentDate($date): string
{
    if (
        !is_string($date) ||
        trim($date) === ""
    ) {
        return "-";
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return "-";
    }

    return date("d M Y, h:i A", $timestamp);
}

// ---------------------------------------------------------
// Dynamic cart count
// ---------------------------------------------------------

$cartCount = 0;
$cart = $_SESSION["cart"] ?? [];

if (is_array($cart)) {

    foreach ($cart as $item) {

        if (is_array($item)) {

            $quantity = filter_var(
                $item["quantity"] ?? 1,
                FILTER_VALIDATE_INT
            );

        } else {

            $quantity = filter_var(
                $item,
                FILTER_VALIDATE_INT
            );
        }

        if ($quantity !== false && $quantity > 0) {
            $cartCount += $quantity;
        }
    }
}

// ---------------------------------------------------------
// Default values
// ---------------------------------------------------------

$payments = [];

$totalPaid = 0.0;
$totalPending = 0.0;
$totalRefunded = 0.0;

$error = "";

// ---------------------------------------------------------
// Fetch payment records
// ---------------------------------------------------------

try {

    $stmt = $pdo->prepare("
        SELECT
            o.id,
            o.total_price,
            o.payment_method,
            o.payment_status,
            o.status,
            o.created_at,

            ps.payment_status AS submission_status,
            ps.sender_number,
            ps.transaction_id,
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

    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // -----------------------------------------------------
    // Calculate payment summary
    // -----------------------------------------------------

    foreach ($payments as $payment) {

        $amount = (float)($payment["total_price"] ?? 0);

        $orderStatus = $payment["status"] ?? "";
        $paymentStatus = $payment["payment_status"] ?? "";

        // Do not count rejected orders as paid or pending

        if ($orderStatus !== "Rejected") {

            if ($paymentStatus === "Paid") {
                $totalPaid += $amount;
            }

            if ($paymentStatus === "Pending") {
                $totalPending += $amount;
            }
        }

        if ($paymentStatus === "Refunded") {
            $totalRefunded += $amount;
        }
    }

} catch (PDOException $exception) {

    error_log(
        "Customer Payment History Error: " .
        $exception->getMessage()
    );

    $error = "Unable to load your payment history right now.";
}

?>

<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(paymentHistoryText(
            "my_payment_history",
            "My Payment History",
            "আমার পেমেন্টের ইতিহাস"
        )) ?> | SolarMan
    </title>

    <link rel="icon" href="/SolarMan/assets/images/solarman-logo.png">

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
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

        /* Customer Header */

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 15px;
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

        /* Language Switcher */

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

        /* Explore Products */

        .explore-link-wrapper {
            margin-bottom: 22px;
        }

        .explore-link {
            display: inline-block;
            color: #176b43;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .explore-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        /* Main Content */

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            color: #176b43;
            margin-bottom: 6px;
            font-size: 28px;
        }

        .page-heading p {
            color: #68776d;
            font-size: 14px;
        }

        /* Summary Cards */

        .summary {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 30px;
        }

        .summary-card {
            background: #ffffff;
            padding: 22px;
            border: 1px solid #e2eae4;
            border-left: 5px solid #218c4a;
            border-radius: 9px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .summary-card h3 {
            color: #68776d;
            font-size: 14px;
            margin-bottom: 10px;
        }

        .summary-card .amount {
            color: #176b43;
            font-size: 25px;
            font-weight: bold;
            overflow-wrap: anywhere;
        }

        /* Table Card */

        .table-card {
            background: #ffffff;
            padding: 25px;
            border: 1px solid #e2eae4;
            border-radius: 9px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .table-card h2 {
            margin-bottom: 20px;
            color: #176b43;
            font-size: 21px;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1200px;
        }

        th,
        td {
            padding: 13px 12px;
            text-align: left;
            border-bottom: 1px solid #e8eee9;
            vertical-align: middle;
        }

        th {
            background: #176b43;
            color: #ffffff;
            font-size: 13px;
            white-space: nowrap;
        }

        td {
            font-size: 13px;
            color: #405148;
        }

        tbody tr:hover {
            background: #f7faf7;
        }

        /* Status Badges */

        .status {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .paid {
            background: #dff5e5;
            color: #16803b;
        }

        .pending {
            background: #fff3cd;
            color: #946c00;
        }

        .refunded {
            background: #e5e7ff;
            color: #4549a8;
        }

        .failed {
            background: #fde2e2;
            color: #c0392b;
        }

        .not-submitted {
            background: #e9ecef;
            color: #4b5563;
        }

        .order-status {
            font-weight: bold;
            color: #405148;
        }

        /* Transaction Details */

        .transaction-info {
            line-height: 1.8;
        }

        .transaction-info strong {
            color: #176b43;
        }

        .admin-note {
            white-space: normal;
            min-width: 150px;
            max-width: 230px;
            color: #76531b;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        /* Messages */

        .empty-message {
            text-align: center;
            padding: 40px 20px;
            color: #68776d;
            font-size: 14px;
        }

        .error-message {
            background: #fdeeee;
            color: #a52828;
            border: 1px solid #f5bcbc;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        /* Footer */

        footer {
            max-width: 1150px;
            margin: 35px auto 0;
            padding: 18px 10px;
            text-align: center;
            color: #68776d;
            border-top: 1px solid #dce6df;
            font-size: 13px;
        }

        /* Responsive */

        @media (max-width: 850px) {

            .summary {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 700px) {

            body {
                padding: 15px;
            }

            .language-switcher {
                width: 150px;
                margin: 0;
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

            .page-heading h1 {
                font-size: 24px;
            }

            .summary {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .summary-card {
                padding: 18px;
            }

            .table-card {
                padding: 15px;
            }

            .table-card h2 {
                font-size: 19px;
            }
        }

    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <!-- Main Content -->

    <main>



        <?php if ($error !== ""): ?>

            <div class="error-message" role="alert">

                <?= e(paymentHistoryText(
                    "payment_history_error",
                    "Unable to load your payment history right now.",
                    "এই মুহূর্তে আপনার পেমেন্টের ইতিহাস লোড করা সম্ভব হচ্ছে না।"
                )) ?>

            </div>

        <?php endif; ?>

        <!-- Payment Summary -->

        <section class="summary">

            <div class="summary-card">

                <h3>

                    <?= e(paymentHistoryText(
                        "total_paid",
                        "Total Paid",
                        "মোট পরিশোধিত"
                    )) ?>

                </h3>

                <div class="amount">
                    ৳<?= number_format($totalPaid, 2) ?>
                </div>

            </div>

            <div class="summary-card">

                <h3>

                    <?= e(paymentHistoryText(
                        "pending_payment",
                        "Pending Payment",
                        "অপেক্ষমাণ পেমেন্ট"
                    )) ?>

                </h3>

                <div class="amount">
                    ৳<?= number_format($totalPending, 2) ?>
                </div>

            </div>

            <div class="summary-card">

                <h3>

                    <?= e(paymentHistoryText(
                        "total_refunded",
                        "Total Refunded",
                        "মোট ফেরত দেওয়া হয়েছে"
                    )) ?>

                </h3>

                <div class="amount">
                    ৳<?= number_format($totalRefunded, 2) ?>
                </div>

            </div>

        </section>

        <!-- Payment Records -->

        <section class="table-card">

            <h2>

                <?= e(paymentHistoryText(
                    "payment_records",
                    "Payment Records",
                    "পেমেন্টের রেকর্ড"
                )) ?>

            </h2>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>
                                <?= e(paymentHistoryText(
                                    "order_id",
                                    "Order ID",
                                    "অর্ডার আইডি"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "amount",
                                    "Amount",
                                    "পরিমাণ"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "payment_method",
                                    "Payment Method",
                                    "পেমেন্ট পদ্ধতি"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "payment_status",
                                    "Payment Status",
                                    "পেমেন্টের অবস্থা"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "submission_status",
                                    "Submission Status",
                                    "জমা দেওয়ার অবস্থা"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "sender_number",
                                    "Sender Number",
                                    "প্রেরকের নম্বর"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "transaction_id",
                                    "Transaction ID",
                                    "লেনদেন আইডি"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "admin_note",
                                    "Admin Note",
                                    "অ্যাডমিনের মন্তব্য"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "order_status",
                                    "Order Status",
                                    "অর্ডারের অবস্থা"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "order_date",
                                    "Order Date",
                                    "অর্ডারের তারিখ"
                                )) ?>
                            </th>

                            <th>
                                <?= e(paymentHistoryText(
                                    "submission_date",
                                    "Submission Date",
                                    "জমা দেওয়ার তারিখ"
                                )) ?>
                            </th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php if ($error !== ""): ?>

                            <tr>

                                <td colspan="11" class="empty-message">

                                    <?= e(paymentHistoryText(
                                        "payment_records_unavailable",
                                        "Payment records could not be loaded.",
                                        "পেমেন্টের রেকর্ড লোড করা সম্ভব হয়নি।"
                                    )) ?>

                                </td>

                            </tr>

                        <?php elseif (empty($payments)): ?>

                            <tr>

                                <td colspan="11" class="empty-message">

                                    <?= e(paymentHistoryText(
                                        "no_payment_records",
                                        "No payment records found.",
                                        "কোনো পেমেন্টের রেকর্ড পাওয়া যায়নি।"
                                    )) ?>

                                </td>

                            </tr>

                        <?php else: ?>

                            <?php foreach ($payments as $payment): ?>

                                <?php

                                $paymentStatus = (string)(
                                    $payment["payment_status"] ?? ""
                                );

                                $submissionStatus = (string)(
                                    $payment["submission_status"] ?? ""
                                );

                                $paymentMethod = (string)(
                                    $payment["payment_method"] ?? ""
                                );

                                $orderStatus = (string)(
                                    $payment["status"] ?? ""
                                );

                                $displaySubmissionStatus = $submissionStatus !== ""
                                    ? $submissionStatus
                                    : "Not Submitted";

                                $displayPaymentMethod = $paymentMethod === "Cash on Delivery"
                                    ? paymentHistoryText(
                                        "cash_on_delivery",
                                        "Cash on Delivery",
                                        "ক্যাশ অন ডেলিভারি"
                                    )
                                    : $paymentMethod;

                                ?>

                                <tr>

                                    <td>
                                        <strong>
                                            #<?= (int)$payment["id"] ?>
                                        </strong>
                                    </td>

                                    <td>
                                        ৳<?= number_format(
                                            (float)$payment["total_price"],
                                            2
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e($displayPaymentMethod) ?>
                                    </td>

                                    <td>

                                        <span class="status <?= e(
                                            paymentStatusClass($paymentStatus)
                                        ) ?>">

                                            <?= e(
                                                paymentHistoryStatusText(
                                                    $paymentStatus
                                                )
                                            ) ?>

                                        </span>

                                    </td>

                                    <td>

                                        <span class="status <?= e(
                                            submissionStatusClass($submissionStatus)
                                        ) ?>">

                                            <?= e(
                                                paymentHistoryStatusText(
                                                    $displaySubmissionStatus
                                                )
                                            ) ?>

                                        </span>

                                    </td>

                                    <td>
                                        <?= e(
                                            $payment["sender_number"] ?: "-"
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $payment["transaction_id"] ?: "-"
                                        ) ?>
                                    </td>

                                    <td class="admin-note">
                                        <?= e(
                                            $payment["admin_note"] ?: "-"
                                        ) ?>
                                    </td>

                                    <td class="order-status">

                                        <?= e(
                                            paymentHistoryStatusText(
                                                $orderStatus
                                            )
                                        ) ?>

                                    </td>

                                    <td>
                                        <?= e(
                                            formatPaymentDate(
                                                $payment["created_at"]
                                            )
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            formatPaymentDate(
                                                $payment["submitted_at"]
                                            )
                                        ) ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    </main>

</div>

<footer>

    &copy; <?= date("Y") ?>

    <?= e(paymentHistoryText(
        "solarman_all_rights_reserved",
        "SolarMan. All Rights Reserved.",
        "SolarMan। সর্বস্বত্ব সংরক্ষিত।"
    )) ?>

</footer>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
