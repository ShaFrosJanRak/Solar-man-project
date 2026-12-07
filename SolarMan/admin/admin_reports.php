<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation and helper functions
// ---------------------------------------------------------

function smReportText(string $english, string $bangla): string
{
    return languageText($english, $bangla);
}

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

function smReportMoney($value): string
{
    return "৳" . number_format((float)$value, 2);
}

function smReportCsvSafe($value): string
{
    $value = (string)($value ?? "");

    if (preg_match('/^[\s]*[=+\-@]/u', $value)) {
        return "'" . $value;
    }

    return $value;
}

function smReportValidDate($date): bool
{
    if (!is_string($date)) {
        return false;
    }

    if ($date === "") {
        return true;
    }

    $parsed = DateTime::createFromFormat("!Y-m-d", $date);
    $errors = DateTime::getLastErrors();

    return $parsed !== false
        && (
            $errors === false ||
            (
                $errors["warning_count"] === 0 &&
                $errors["error_count"] === 0
            )
        )
        && $parsed->format("Y-m-d") === $date;
}

function smReportStatusText(string $status): string
{
    $translations = [
        "Paid" => "পরিশোধিত",
        "Pending" => "অপেক্ষমাণ",
        "Refunded" => "ফেরত দেওয়া হয়েছে",
        "Failed" => "ব্যর্থ",
        "Approved" => "অনুমোদিত",
        "Processing" => "প্রক্রিয়াধীন",
        "Completed" => "সম্পন্ন",
        "Rejected" => "বাতিল"
    ];

    return languageText(
        $status,
        $translations[$status] ?? $status
    );
}

// ---------------------------------------------------------
// Date filters
// ---------------------------------------------------------

$startDateInput = $_GET["start_date"] ?? "";
$endDateInput = $_GET["end_date"] ?? "";
$exportInput = $_GET["export"] ?? "";

$startDate = is_string($startDateInput)
    ? trim($startDateInput)
    : "";

$endDate = is_string($endDateInput)
    ? trim($endDateInput)
    : "";

$export = is_string($exportInput)
    ? $exportInput
    : "";

$filterError = "";

if (!smReportValidDate($startDate)) {
    $filterError = smReportText(
        "Please enter a valid start date.",
        "অনুগ্রহ করে একটি সঠিক শুরুর তারিখ দিন।"
    );
}

if (!$filterError && !smReportValidDate($endDate)) {
    $filterError = smReportText(
        "Please enter a valid end date.",
        "অনুগ্রহ করে একটি সঠিক শেষের তারিখ দিন।"
    );
}

if (
    !$filterError &&
    $startDate !== "" &&
    $endDate !== "" &&
    $startDate > $endDate
) {
    $filterError = smReportText(
        "Start date cannot be later than end date.",
        "শুরুর তারিখ শেষের তারিখের পরে হতে পারে না।"
    );
}

// ---------------------------------------------------------
// Reusable date conditions
// ---------------------------------------------------------

$dateConditions = [];
$dateParams = [];

if ($startDate !== "") {
    $dateConditions[] = "created_at >= ?";
    $dateParams[] = $startDate . " 00:00:00";
}

if ($endDate !== "") {
    $endExclusive = (new DateTime($endDate))
        ->modify("+1 day")
        ->format("Y-m-d");

    $dateConditions[] = "created_at < ?";
    $dateParams[] = $endExclusive . " 00:00:00";
}

$dateWhere = "";

if ($dateConditions !== []) {
    $dateWhere = " AND " . implode(" AND ", $dateConditions);
}

// ---------------------------------------------------------
// CSV export
// ---------------------------------------------------------

if ($export === "csv" && !$filterError) {
    try {
        $sql = "
            SELECT
                id,
                customer_name,
                phone,
                address,
                total_price,
                payment_method,
                payment_status,
                status,
                created_at
            FROM orders
            WHERE 1 = 1
            $dateWhere
            ORDER BY created_at DESC, id DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($dateParams);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $filename = "solarman_sales_report";

        if ($startDate !== "") {
            $filename .= "_from_" . $startDate;
        }

        if ($endDate !== "") {
            $filename .= "_to_" . $endDate;
        }

        $filename .= ".csv";

        header("Content-Type: text/csv; charset=UTF-8");
        header(
            'Content-Disposition: attachment; filename="' .
            $filename . '"'
        );
        header("Pragma: no-cache");
        header("Expires: 0");
        header("X-Content-Type-Options: nosniff");

        $output = fopen("php://output", "w");

        if ($output === false) {
            throw new RuntimeException("Unable to create CSV output.");
        }

        fwrite($output, "\xEF\xBB\xBF");

        fputcsv($output, [
            smReportText("Order ID", "অর্ডার আইডি"),
            smReportText("Customer Name", "গ্রাহকের নাম"),
            smReportText("Phone", "ফোন"),
            smReportText("Address", "ঠিকানা"),
            smReportText("Order Amount", "অর্ডারের পরিমাণ"),
            smReportText("Payment Method", "পেমেন্ট পদ্ধতি"),
            smReportText("Payment Status", "পেমেন্টের অবস্থা"),
            smReportText("Order Status", "অর্ডারের অবস্থা"),
            smReportText("Order Date", "অর্ডারের তারিখ")
        ]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($output, [
                (int)$row["id"],
                smReportCsvSafe($row["customer_name"]),
                smReportCsvSafe($row["phone"]),
                smReportCsvSafe($row["address"]),
                number_format(
                    (float)$row["total_price"],
                    2,
                    ".",
                    ""
                ),
                smReportCsvSafe($row["payment_method"]),
                smReportCsvSafe($row["payment_status"]),
                smReportCsvSafe($row["status"]),
                smReportCsvSafe($row["created_at"])
            ]);
        }

        fclose($output);
        exit;

    } catch (Throwable $exception) {
        error_log(
            "SolarMan CSV Export Error: " .
            $exception->getMessage()
        );

        $filterError = smReportText(
            "Unable to export the report. Please try again.",
            "রিপোর্ট এক্সপোর্ট করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
        );
    }
}

// ---------------------------------------------------------
// Default report values
// ---------------------------------------------------------

$totalOrders = 0;
$rejectedOrders = 0;
$activeOrderValue = 0.0;

$paidAmount = 0.0;
$pendingAmount = 0.0;
$refundedAmount = 0.0;
$failedAmount = 0.0;

$monthlySales = [];
$recentPayments = [];

$reportError = $filterError;

// ---------------------------------------------------------
// Load report data
// ---------------------------------------------------------

try {
    if (!$reportError) {

        // Order statistics

        $sql = "
            SELECT
                COUNT(*) AS total_orders,

                COALESCE(
                    SUM(
                        CASE
                            WHEN status = 'Rejected' THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS rejected_orders,

                COALESCE(
                    SUM(
                        CASE
                            WHEN status <> 'Rejected' THEN total_price
                            ELSE 0
                        END
                    ),
                    0
                ) AS active_order_value

            FROM orders
            WHERE 1 = 1
            $dateWhere
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($dateParams);

        $orderStats = $stmt->fetch(PDO::FETCH_ASSOC);

        $totalOrders = (int)($orderStats["total_orders"] ?? 0);
        $rejectedOrders = (int)($orderStats["rejected_orders"] ?? 0);
        $activeOrderValue = (float)($orderStats["active_order_value"] ?? 0);

        // Payment statistics

        $sql = "
            SELECT
                COALESCE(
                    SUM(
                        CASE
                            WHEN status <> 'Rejected'
                            AND payment_status = 'Paid'
                            THEN total_price
                            ELSE 0
                        END
                    ),
                    0
                ) AS paid_amount,

                COALESCE(
                    SUM(
                        CASE
                            WHEN status <> 'Rejected'
                            AND payment_status = 'Pending'
                            THEN total_price
                            ELSE 0
                        END
                    ),
                    0
                ) AS pending_amount,

                COALESCE(
                    SUM(
                        CASE
                            WHEN status <> 'Rejected'
                            AND payment_status = 'Refunded'
                            THEN total_price
                            ELSE 0
                        END
                    ),
                    0
                ) AS refunded_amount,

                COALESCE(
                    SUM(
                        CASE
                            WHEN status <> 'Rejected'
                            AND payment_status = 'Failed'
                            THEN total_price
                            ELSE 0
                        END
                    ),
                    0
                ) AS failed_amount

            FROM orders
            WHERE 1 = 1
            $dateWhere
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($dateParams);

        $paymentStats = $stmt->fetch(PDO::FETCH_ASSOC);

        $paidAmount = (float)($paymentStats["paid_amount"] ?? 0);
        $pendingAmount = (float)($paymentStats["pending_amount"] ?? 0);
        $refundedAmount = (float)($paymentStats["refunded_amount"] ?? 0);
        $failedAmount = (float)($paymentStats["failed_amount"] ?? 0);

        // Monthly chart range

        if ($startDate === "" && $endDate === "") {
            $chartLastMonth = new DateTime("first day of this month");

            $chartFirstMonth = clone $chartLastMonth;
            $chartFirstMonth->modify("-11 months");

            $chartConditions = "created_at >= ?";
            $chartParams = [
                $chartFirstMonth->format("Y-m-d") . " 00:00:00"
            ];

        } else {
            if ($startDate !== "") {
                $chartFirstMonth = new DateTime(
                    date("Y-m-01", strtotime($startDate))
                );
            } elseif ($endDate !== "") {
                $chartFirstMonth = new DateTime(
                    date("Y-m-01", strtotime($endDate))
                );
                $chartFirstMonth->modify("-11 months");
            } else {
                $chartFirstMonth = new DateTime("first day of this month");
                $chartFirstMonth->modify("-11 months");
            }

            if ($endDate !== "") {
                $chartLastMonth = new DateTime(
                    date("Y-m-01", strtotime($endDate))
                );
            } else {
                $chartLastMonth = new DateTime("first day of this month");
            }

            $chartConditions = $dateConditions !== []
                ? implode(" AND ", $dateConditions)
                : "created_at >= ?";

            $chartParams = $dateParams;

            if ($dateConditions === []) {
                $chartParams[] = $chartFirstMonth->format("Y-m-d") . " 00:00:00";
            }
        }

        // Monthly sales query

        $sql = "
            SELECT
                DATE_FORMAT(created_at, '%Y-%m') AS month_key,
                SUM(total_price) AS monthly_sales,
                COUNT(*) AS order_count

            FROM orders

            WHERE status <> 'Rejected'
            AND $chartConditions

            GROUP BY DATE_FORMAT(created_at, '%Y-%m')

            ORDER BY month_key ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($chartParams);

        $salesRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $salesByMonth = [];

        foreach ($salesRows as $row) {
            $salesByMonth[$row["month_key"]] = [
                "sales" => (float)$row["monthly_sales"],
                "orders" => (int)$row["order_count"]
            ];
        }

        $monthDate = clone $chartFirstMonth;

        while ($monthDate <= $chartLastMonth) {
            $monthKey = $monthDate->format("Y-m");

            $monthlySales[] = [
                "month" => $monthDate->format("M Y"),
                "sales" => $salesByMonth[$monthKey]["sales"] ?? 0,
                "orders" => $salesByMonth[$monthKey]["orders"] ?? 0
            ];

            $monthDate->modify("+1 month");
        }

        // Recent payment records

        $sql = "
            SELECT
                o.id,
                o.customer_name,
                o.phone,
                o.total_price,
                o.payment_method,
                o.payment_status,
                o.status AS order_status,
                o.created_at

            FROM orders o

            WHERE 1 = 1
            $dateWhere

            ORDER BY o.created_at DESC, o.id DESC

            LIMIT 10
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($dateParams);

        $recentPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

} catch (Throwable $exception) {
    error_log(
        "Admin Reports Error: " .
        $exception->getMessage()
    );

    $reportError = smReportText(
        "Unable to load sales reports. Please check the database and try again.",
        "সেলস রিপোর্ট লোড করা সম্ভব হয়নি। অনুগ্রহ করে ডেটাবেস পরীক্ষা করে আবার চেষ্টা করুন।"
    );
}

// ---------------------------------------------------------
// Admin and chart information
// ---------------------------------------------------------

$adminName = $_SESSION["full_name"] ?? "Admin";

$maxMonthlySales = 0.0;

foreach ($monthlySales as $month) {
    if ($month["sales"] > $maxMonthlySales) {
        $maxMonthlySales = $month["sales"];
    }
}

// ---------------------------------------------------------
// Export URL
// ---------------------------------------------------------

$exportParams = [
    "lang" => $lang
];

if ($startDate !== "") {
    $exportParams["start_date"] = $startDate;
}

if ($endDate !== "") {
    $exportParams["end_date"] = $endDate;
}

$exportParams["export"] = "csv";

$exportUrl = "admin_reports.php?" . http_build_query($exportParams);

// Language URLs

$banglaUrl = languageUrl("bn");
$englishUrl = languageUrl("en");

?>

<!DOCTYPE html>
<html lang="<?= e($lang === "en" ? "en" : "bn") ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e(smReportText("Sales & Reports | SolarMan", "সেলস ও রিপোর্ট | SolarMan")) ?></title>


    <style>
        .sm-report-page {
            --sm-green: #176b43;
            --sm-green-dark: #105536;
            --sm-green-soft: #eaf4ed;
            --sm-text: #20352a;
            --sm-muted: #718078;
            --sm-border: #e5ebe6;
            --sm-surface: #ffffff;
            --sm-background: #f4f7f5;

            max-width: 1440px;
            margin: 0 auto;
            padding: 28px 30px 45px;
            color: var(--sm-text);
        }

        .sm-report-page *,
        .sm-report-page *::before,
        .sm-report-page *::after {
            box-sizing: border-box;
        }

        .sm-report-hero {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 24px;
            margin: 24px 0 30px;
        }

        .sm-report-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 12px;
            color: var(--sm-green);
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 1.4px;
            text-transform: uppercase;
        }

        .sm-report-eyebrow::before {
            content: "";
            width: 22px;
            height: 2px;
            background: var(--sm-green);
            border-radius: 5px;
        }

        .sm-report-title {
            margin: 0;
            color: var(--sm-text);
            font-size: clamp(27px, 3vw, 36px);
            line-height: 1.2;
            font-weight: 800;
            letter-spacing: -1px;
        }

        .sm-report-intro {
            max-width: 720px;
            margin: 12px 0 0;
            color: var(--sm-muted);
            font-size: 14px;
            line-height: 1.8;
        }

        .sm-report-hero-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            flex-shrink: 0;
        }

        .sm-report-btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            min-height: 43px;
            padding: 11px 17px;
            border: 1px solid transparent;
            border-radius: 9px;
            font-family: inherit;
            font-size: 13px;
            font-weight: 750;
            text-decoration: none;
            cursor: pointer;
            transition: background .2s ease, border-color .2s ease, transform .2s ease;
        }

        .sm-report-btn:hover {
            transform: translateY(-1px);
        }

        .sm-report-btn-primary {
            background: var(--sm-green);
            color: #ffffff;
        }

        .sm-report-btn-primary:hover {
            background: var(--sm-green-dark);
            color: #ffffff;
        }

        .sm-report-btn-secondary {
            background: #ffffff;
            color: var(--sm-text);
            border-color: var(--sm-border);
        }

        .sm-report-btn-secondary:hover {
            background: #f6faf7;
            border-color: #b9d1c0;
        }

        .sm-report-btn-export {
            background: #edf5ef;
            color: var(--sm-green);
            border-color: #d6e8da;
        }

        .sm-report-btn-export:hover {
            background: #e1f0e5;
        }

        .sm-report-panel {
            margin: 22px 0;
            padding: 25px;
            background: var(--sm-surface);
            border: 1px solid var(--sm-border);
            border-radius: 15px;
            box-shadow: 0 5px 20px rgba(24, 54, 36, .035);
        }

        .sm-report-panel-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            margin-bottom: 20px;
        }

        .sm-report-panel-title {
            margin: 0;
            color: var(--sm-text);
            font-size: 18px;
            font-weight: 800;
        }

        .sm-report-panel-description {
            margin: 7px 0 0;
            color: var(--sm-muted);
            font-size: 13px;
            line-height: 1.65;
        }

        .sm-report-section-tag {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 10px;
            border-radius: 20px;
            background: var(--sm-green-soft);
            color: var(--sm-green);
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        .sm-report-filter-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr)) auto auto;
            align-items: end;
            gap: 14px;
        }

        .sm-report-field {
            display: flex;
            flex-direction: column;
            gap: 8px;
            min-width: 0;
        }

        .sm-report-field label {
            color: var(--sm-text);
            font-size: 12px;
            font-weight: 750;
        }

        .sm-report-field input {
            width: 100%;
            min-height: 45px;
            padding: 10px 12px;
            border: 1px solid #dce5de;
            border-radius: 8px;
            outline: none;
            background: #ffffff;
            color: var(--sm-text);
            font: inherit;
            font-size: 13px;
        }

        .sm-report-field input:focus {
            border-color: var(--sm-green);
            box-shadow: 0 0 0 3px rgba(23, 107, 67, .10);
        }

        .sm-report-filter-actions {
            display: flex;
            gap: 9px;
        }

        .sm-report-filter-note {
            margin: 15px 0 0;
            color: var(--sm-muted);
            font-size: 12px;
            line-height: 1.65;
        }

        .sm-report-error {
            margin: 20px 0;
            padding: 15px 17px;
            border: 1px solid #f0caca;
            border-radius: 10px;
            background: #fff1f1;
            color: #a12626;
            font-size: 13px;
            line-height: 1.6;
        }

        .sm-report-summary-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
        }

        .sm-report-summary-grid.sm-report-payment-grid {
            grid-template-columns: repeat(4, minmax(0, 1fr));
        }

        .sm-report-stat {
            position: relative;
            min-width: 0;
            padding: 20px;
            overflow: hidden;
            border: 1px solid var(--sm-border);
            border-radius: 12px;
            background: #ffffff;
        }

        .sm-report-stat::after {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: var(--sm-green);
        }

        .sm-report-stat.paid::after {
            background: #218653;
        }

        .sm-report-stat.pending::after {
            background: #d79a22;
        }

        .sm-report-stat.refunded::after {
            background: #718096;
        }

        .sm-report-stat.failed::after {
            background: #d94b4b;
        }

        .sm-report-stat-label {
            margin: 0 0 12px;
            color: var(--sm-muted);
            font-size: 12px;
            font-weight: 750;
        }

        .sm-report-stat-value {
            margin: 0;
            color: var(--sm-text);
            font-size: clamp(22px, 2.4vw, 29px);
            line-height: 1.25;
            font-weight: 850;
            overflow-wrap: anywhere;
            letter-spacing: -.5px;
        }

        .sm-report-stat.paid .sm-report-stat-value {
            color: #218653;
        }

        .sm-report-stat.pending .sm-report-stat-value {
            color: #ad7611;
        }

        .sm-report-stat.refunded .sm-report-stat-value {
            color: #667085;
        }

        .sm-report-stat.failed .sm-report-stat-value {
            color: #c63f3f;
        }

        .sm-report-stat-note {
            margin-top: 9px;
            color: #8a968e;
            font-size: 11px;
        }

        .sm-report-chart {
            display: flex;
            flex-direction: column;
            gap: 18px;
            margin-top: 24px;
        }

        .sm-report-chart-row {
            display: grid;
            grid-template-columns: 85px minmax(0, 1fr) 175px;
            align-items: center;
            gap: 15px;
        }

        .sm-report-chart-month {
            color: #52645a;
            font-size: 12px;
            font-weight: 750;
        }

        .sm-report-chart-track {
            height: 13px;
            overflow: hidden;
            border-radius: 20px;
            background: #edf1ee;
        }

        .sm-report-chart-fill {
            height: 100%;
            min-width: 0;
            border-radius: 20px;
            background: linear-gradient(90deg, #176b43, #45a36e);
            transition: width .35s ease;
        }

        .sm-report-chart-value {
            color: #52645a;
            font-size: 11px;
            text-align: right;
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .sm-report-chart-value small {
            display: block;
            margin-top: 3px;
            color: #929e96;
            font-size: 10px;
            font-weight: 500;
        }

        .sm-report-table-wrap {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--sm-border);
            border-radius: 11px;
        }

        .sm-report-table {
            width: 100%;
            min-width: 850px;
            margin: 0;
            border-collapse: collapse;
            background: #ffffff;
        }

        .sm-report-table th {
            padding: 14px 13px;
            background: #f3f7f4;
            color: #52645a;
            border-bottom: 1px solid var(--sm-border);
            text-align: left;
            font-size: 11px;
            font-weight: 850;
            letter-spacing: .35px;
            white-space: nowrap;
        }

        .sm-report-table td {
            padding: 14px 13px;
            border-bottom: 1px solid #edf1ee;
            color: #34483c;
            font-size: 12px;
            vertical-align: middle;
        }

        .sm-report-table tbody tr:last-child td {
            border-bottom: none;
        }

        .sm-report-table tbody tr:hover td {
            background: #fafcfb;
        }

        .sm-report-order-id {
            color: var(--sm-green);
            font-weight: 850;
        }

        .sm-report-customer {
            font-weight: 750;
            color: var(--sm-text);
        }

        .sm-report-customer-phone {
            display: block;
            margin-top: 4px;
            color: var(--sm-muted);
            font-size: 11px;
        }

        .sm-report-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 9px;
            border-radius: 30px;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .sm-report-status::before {
            content: "";
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        .sm-report-status.paid {
            background: #e8f5ec;
            color: #197344;
        }

        .sm-report-status.pending {
            background: #fff4d9;
            color: #946500;
        }

        .sm-report-status.refunded {
            background: #edf0f2;
            color: #5f6972;
        }

        .sm-report-status.failed,
        .sm-report-status.rejected {
            background: #ffeded;
            color: #b52c2c;
        }

        .sm-report-status.approved {
            background: #e9f1ff;
            color: #315f9c;
        }

        .sm-report-status.neutral {
            background: #f0f2f1;
            color: #5f6b64;
        }

        .sm-report-empty {
            padding: 25px 18px;
            border: 1px dashed #d6e1d9;
            border-radius: 10px;
            background: #f8faf8;
            color: var(--sm-muted);
            font-size: 13px;
            text-align: center;
            line-height: 1.7;
        }

        .sm-report-footer {
            margin-top: 30px;
            padding: 18px 0 0;
            border-top: 1px solid var(--sm-border);
            color: #87938b;
            font-size: 11px;
            text-align: center;
        }

        @media (max-width: 1050px) {
            .sm-report-summary-grid.sm-report-payment-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .sm-report-filter-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .sm-report-filter-actions {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 700px) {
            .sm-report-page {
                padding: 18px 14px 30px;
            }

            .sm-report-hero {
                flex-direction: column;
                margin-top: 20px;
            }

            .sm-report-hero-actions {
                width: 100%;
            }

            .sm-report-hero-actions .sm-report-btn {
                flex: 1;
            }

            .sm-report-panel {
                padding: 18px 15px;
            }

            .sm-report-summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .sm-report-chart-row {
                grid-template-columns: 65px minmax(0, 1fr);
                gap: 10px;
            }

            .sm-report-chart-value {
                grid-column: 2;
                text-align: left;
            }

            .sm-report-filter-actions {
                flex-direction: column;
            }

            .sm-report-filter-actions .sm-report-btn {
                width: 100%;
            }
        }

        @media (max-width: 430px) {
            .sm-report-summary-grid,
            .sm-report-summary-grid.sm-report-payment-grid,
            .sm-report-filter-grid {
                grid-template-columns: 1fr;
            }

            .sm-report-filter-actions {
                grid-column: auto;
            }

            .sm-report-stat {
                padding: 17px;
            }

            .sm-report-panel-heading {
                flex-direction: column;
            }
        }

        @media print {
            @page {
                size: A4;
                margin: 12mm;
            }

            body {
                background: #ffffff !important;
            }

            .sm-report-page {
                max-width: 100%;
                padding: 0;
            }

            .sm-report-hero-actions,
            .sm-report-filter-panel,
            .sm-report-footer {
                display: none !important;
            }

            .sm-report-panel {
                margin: 12px 0;
                padding: 15px;
                box-shadow: none;
                border: 1px solid #dddddd;
                break-inside: avoid;
            }

            .sm-report-stat {
                box-shadow: none;
                break-inside: avoid;
            }

            .sm-report-table-wrap {
                overflow: visible;
            }

            .sm-report-table {
                min-width: 0;
                font-size: 9px;
            }

            .sm-report-table th,
            .sm-report-table td {
                padding: 7px 5px;
                font-size: 9px;
            }

            .sm-report-status {
                padding: 3px 5px;
            }

            .sm-report-chart-row {
                break-inside: avoid;
            }
        }
    </style>
</head>

<body>



<?php require_once __DIR__ . "/../includes/navigation.php"; ?>

<main class="sm-report-page">

    <!-- Page heading -->

    <section class="sm-report-toolbar" style="display:flex;justify-content:flex-end;margin-bottom:20px">

        <div class="sm-report-hero-actions">

            <button
                type="button"
                class="sm-report-btn sm-report-btn-secondary"
                onclick="window.print()"
            >
                <span aria-hidden="true">▤</span>
                <?= e(smReportText("Print / Save PDF", "প্রিন্ট / PDF সংরক্ষণ")) ?>
            </button>

            <?php if (!$reportError): ?>

                <a
                    href="<?= e($exportUrl) ?>"
                    class="sm-report-btn sm-report-btn-primary"
                >
                    <span aria-hidden="true">↓</span>
                    <?= e(smReportText("Export CSV", "CSV এক্সপোর্ট")) ?>
                </a>

            <?php endif; ?>

        </div>

    </section>

    <!-- Date filter -->

    <section class="sm-report-panel sm-report-filter-panel">

        <div class="sm-report-panel-heading">

            <div>
                <h2 class="sm-report-panel-title">
                    <?= e(smReportText("Report Filters", "রিপোর্ট ফিল্টার")) ?>
                </h2>

                <p class="sm-report-panel-description">
                    <?= e(smReportText(
                        "Choose a date range to analyze sales and payment activity.",
                        "বিক্রয় ও পেমেন্টের কার্যক্রম বিশ্লেষণ করতে তারিখের সীমা নির্বাচন করুন।"
                    )) ?>
                </p>
            </div>

            <span class="sm-report-section-tag">
                <?= e(smReportText("Date Range", "তারিখের সীমা")) ?>
            </span>

        </div>

        <form method="GET" action="admin_reports.php">

            <input type="hidden" name="lang" value="<?= e($lang) ?>">

            <div class="sm-report-filter-grid">

                <div class="sm-report-field">
                    <label for="start_date">
                        <?= e(smReportText("Start Date", "শুরুর তারিখ")) ?>
                    </label>

                    <input
                        type="date"
                        id="start_date"
                        name="start_date"
                        value="<?= e($startDate) ?>"
                        max="9999-12-31"
                    >
                </div>

                <div class="sm-report-field">
                    <label for="end_date">
                        <?= e(smReportText("End Date", "শেষের তারিখ")) ?>
                    </label>

                    <input
                        type="date"
                        id="end_date"
                        name="end_date"
                        value="<?= e($endDate) ?>"
                        max="9999-12-31"
                    >
                </div>

                <div class="sm-report-filter-actions">

                    <button
                        type="submit"
                        class="sm-report-btn sm-report-btn-primary"
                    >
                        <?= e(smReportText("Apply Filter", "ফিল্টার প্রয়োগ")) ?>
                    </button>

                    <a
                        href="admin_reports.php?lang=<?= e(rawurlencode($lang)) ?>"
                        class="sm-report-btn sm-report-btn-secondary"
                    >
                        <?= e(smReportText("Reset", "রিসেট")) ?>
                    </a>

                </div>

            </div>

        </form>

        <p class="sm-report-filter-note">
            <?= e(smReportText(
                "Leave both dates empty to view all-time order and payment summaries. The chart will show the last 12 months.",
                "সব সময়ের অর্ডার ও পেমেন্টের সারাংশ দেখতে দুটি তারিখই খালি রাখুন। চার্টে সর্বশেষ ১২ মাসের তথ্য দেখানো হবে।"
            )) ?>
        </p>

    </section>

    <?php if ($reportError): ?>

        <div class="sm-report-error">
            <?= e($reportError) ?>
        </div>

    <?php else: ?>

        <!-- Order overview -->

        <section class="sm-report-panel">

            <div class="sm-report-panel-heading">
                <div>
                    <h2 class="sm-report-panel-title">
                        <?= e(smReportText("Order Overview", "অর্ডারের সারসংক্ষেপ")) ?>
                    </h2>

                    <p class="sm-report-panel-description">
                        <?= e(smReportText(
                            "An overview of customer orders and their total value.",
                            "গ্রাহকের অর্ডার এবং মোট অর্ডার মূল্যের সারসংক্ষেপ।"
                        )) ?>
                    </p>
                </div>

                <span class="sm-report-section-tag">
                    <?= e(smReportText("Orders", "অর্ডার")) ?>
                </span>
            </div>

            <div class="sm-report-summary-grid">

                <article class="sm-report-stat">
                    <p class="sm-report-stat-label">
                        <?= e(smReportText("Total Orders", "মোট অর্ডার")) ?>
                    </p>

                    <p class="sm-report-stat-value">
                        <?= number_format($totalOrders) ?>
                    </p>
                </article>

                <article class="sm-report-stat">
                    <p class="sm-report-stat-label">
                        <?= e(smReportText("Rejected Orders", "বাতিলকৃত অর্ডার")) ?>
                    </p>

                    <p class="sm-report-stat-value">
                        <?= number_format($rejectedOrders) ?>
                    </p>
                </article>

                <article class="sm-report-stat">
                    <p class="sm-report-stat-label">
                        <?= e(smReportText("Total Order Value", "মোট অর্ডারের মূল্য")) ?>
                    </p>

                    <p class="sm-report-stat-value">
                        <?= smReportMoney($activeOrderValue) ?>
                    </p>

                    <div class="sm-report-stat-note">
                        <?= e(smReportText("Excluding rejected orders", "বাতিলকৃত অর্ডার বাদে")) ?>
                    </div>
                </article>

            </div>

        </section>

        <!-- Payment summary -->

        <section class="sm-report-panel">

            <div class="sm-report-panel-heading">
                <div>
                    <h2 class="sm-report-panel-title">
                        <?= e(smReportText("Payment Summary", "পেমেন্টের সারসংক্ষেপ")) ?>
                    </h2>

                    <p class="sm-report-panel-description">
                        <?= e(smReportText(
                            "Track the financial status of customer orders.",
                            "গ্রাহকের অর্ডারের আর্থিক অবস্থা পর্যবেক্ষণ করুন।"
                        )) ?>
                    </p>
                </div>

                <span class="sm-report-section-tag">
                    <?= e(smReportText("Payments", "পেমেন্ট")) ?>
                </span>
            </div>

            <div class="sm-report-summary-grid sm-report-payment-grid">

                <article class="sm-report-stat paid">
                    <p class="sm-report-stat-label">
                        <?= e(smReportText("Total Paid", "মোট পরিশোধিত")) ?>
                    </p>

                    <p class="sm-report-stat-value">
                        <?= smReportMoney($paidAmount) ?>
                    </p>
                </article>

                <article class="sm-report-stat pending">
                    <p class="sm-report-stat-label">
                        <?= e(smReportText("Pending Payment", "অপেক্ষমাণ পেমেন্ট")) ?>
                    </p>

                    <p class="sm-report-stat-value">
                        <?= smReportMoney($pendingAmount) ?>
                    </p>
                </article>

                <article class="sm-report-stat refunded">
                    <p class="sm-report-stat-label">
                        <?= e(smReportText("Total Refunded", "মোট ফেরত")) ?>
                    </p>

                    <p class="sm-report-stat-value">
                        <?= smReportMoney($refundedAmount) ?>
                    </p>
                </article>

                <article class="sm-report-stat failed">
                    <p class="sm-report-stat-label">
                        <?= e(smReportText("Failed Payment", "ব্যর্থ পেমেন্ট")) ?>
                    </p>

                    <p class="sm-report-stat-value">
                        <?= smReportMoney($failedAmount) ?>
                    </p>
                </article>

            </div>

            <p class="sm-report-filter-note">
                <?= e(smReportText(
                    "Rejected orders are excluded from these payment totals.",
                    "এই পেমেন্টের মোট হিসাব থেকে বাতিলকৃত অর্ডার বাদ দেওয়া হয়েছে।"
                )) ?>
            </p>

        </section>

        <!-- Monthly sales -->

        <section class="sm-report-panel">

            <div class="sm-report-panel-heading">
                <div>
                    <h2 class="sm-report-panel-title">
                        <?= e(smReportText("Monthly Sales Performance", "মাসিক বিক্রয়ের কার্যক্রম")) ?>
                    </h2>

                    <p class="sm-report-panel-description">
                        <?php if ($startDate !== "" || $endDate !== ""): ?>
                            <?= e(smReportText(
                                "Monthly sales within the selected date range, excluding rejected orders.",
                                "নির্বাচিত তারিখের মধ্যে মাসিক বিক্রয়ের তথ্য, বাতিলকৃত অর্ডার বাদে।"
                            )) ?>
                        <?php else: ?>
                            <?= e(smReportText(
                                "Sales performance over the last 12 months, excluding rejected orders.",
                                "বাতিলকৃত অর্ডার বাদে সর্বশেষ ১২ মাসের বিক্রয়ের তথ্য।"
                            )) ?>
                        <?php endif; ?>
                    </p>
                </div>

                <span class="sm-report-section-tag">
                    <?= e(smReportText("Sales Analytics", "বিক্রয় বিশ্লেষণ")) ?>
                </span>
            </div>

            <?php if (count($monthlySales) > 0): ?>

                <div class="sm-report-chart">

                    <?php foreach ($monthlySales as $month): ?>

                        <?php
                        $barWidth = 0;

                        if ($maxMonthlySales > 0) {
                            $barWidth = (
                                $month["sales"] / $maxMonthlySales
                            ) * 100;
                        }
                        ?>

                        <div class="sm-report-chart-row">

                            <div class="sm-report-chart-month">
                                <?= e($month["month"]) ?>
                            </div>

                            <div class="sm-report-chart-track">
                                <div
                                    class="sm-report-chart-fill"
                                    style="width: <?= e(number_format($barWidth, 2, ".", "")) ?>%;"
                                ></div>
                            </div>

                            <div class="sm-report-chart-value">
                                <?= smReportMoney($month["sales"]) ?>

                                <small>
                                    <?= (int)$month["orders"] ?>
                                    <?= e(smReportText("orders", "টি অর্ডার")) ?>
                                </small>
                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php else: ?>

                <div class="sm-report-empty">
                    <?= e(smReportText(
                        "No monthly sales information available.",
                        "মাসিক বিক্রয়ের কোনো তথ্য পাওয়া যায়নি।"
                    )) ?>
                </div>

            <?php endif; ?>

        </section>

        <!-- Recent payments -->

        <section class="sm-report-panel">

            <div class="sm-report-panel-heading">
                <div>
                    <h2 class="sm-report-panel-title">
                        <?= e(smReportText("Recent Orders & Payments", "সাম্প্রতিক অর্ডার ও পেমেন্ট")) ?>
                    </h2>

                    <p class="sm-report-panel-description">
                        <?= e(smReportText(
                            "The latest 10 customer orders within the selected date range.",
                            "নির্বাচিত তারিখের মধ্যে সর্বশেষ ১০টি গ্রাহকের অর্ডার।"
                        )) ?>
                    </p>
                </div>

                <span class="sm-report-section-tag">
                    <?= e(smReportText("Latest 10", "সর্বশেষ ১০টি")) ?>
                </span>
            </div>

            <?php if (count($recentPayments) > 0): ?>

                <div class="sm-report-table-wrap">

                    <table class="sm-report-table">

                        <thead>
                            <tr>
                                <th><?= e(smReportText("ORDER", "অর্ডার")) ?></th>
                                <th><?= e(smReportText("CUSTOMER", "গ্রাহক")) ?></th>
                                <th><?= e(smReportText("AMOUNT", "পরিমাণ")) ?></th>
                                <th><?= e(smReportText("PAYMENT METHOD", "পেমেন্ট পদ্ধতি")) ?></th>
                                <th><?= e(smReportText("PAYMENT STATUS", "পেমেন্টের অবস্থা")) ?></th>
                                <th><?= e(smReportText("ORDER STATUS", "অর্ডারের অবস্থা")) ?></th>
                                <th><?= e(smReportText("DATE", "তারিখ")) ?></th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($recentPayments as $payment): ?>

                                <?php
                                $paymentStatus = (string)$payment["payment_status"];

                                $paymentClass = "pending";

                                if ($paymentStatus === "Paid") {
                                    $paymentClass = "paid";
                                } elseif ($paymentStatus === "Refunded") {
                                    $paymentClass = "refunded";
                                } elseif ($paymentStatus === "Failed") {
                                    $paymentClass = "failed";
                                }

                                $orderStatus = (string)$payment["order_status"];

                                $orderClass = "pending";

                                if (
                                    $orderStatus === "Approved" ||
                                    $orderStatus === "Processing" ||
                                    $orderStatus === "Completed"
                                ) {
                                    $orderClass = "approved";
                                } elseif ($orderStatus === "Rejected") {
                                    $orderClass = "rejected";
                                } else {
                                    $orderClass = "neutral";
                                }

                                $createdTimestamp = strtotime(
                                    (string)$payment["created_at"]
                                );

                                $formattedDate = $createdTimestamp !== false
                                    ? date("d M Y, h:i A", $createdTimestamp)
                                    : (string)$payment["created_at"];
                                ?>

                                <tr>

                                    <td>
                                        <span class="sm-report-order-id">
                                            #<?= (int)$payment["id"] ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="sm-report-customer">
                                            <?= e($payment["customer_name"]) ?>
                                        </span>

                                        <span class="sm-report-customer-phone">
                                            <?= e($payment["phone"]) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= smReportMoney($payment["total_price"]) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= e($payment["payment_method"]) ?>
                                    </td>

                                    <td>
                                        <span class="sm-report-status <?= e($paymentClass) ?>">
                                            <?= e(smReportStatusText($paymentStatus)) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="sm-report-status <?= e($orderClass) ?>">
                                            <?= e(smReportStatusText($orderStatus)) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= e($formattedDate) ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php else: ?>

                <div class="sm-report-empty">
                    <?= e(smReportText(
                        "No payment records found for this date range.",
                        "এই তারিখের সীমার মধ্যে কোনো পেমেন্টের রেকর্ড পাওয়া যায়নি।"
                    )) ?>
                </div>

            <?php endif; ?>

        </section>

    <?php endif; ?>

    <footer class="sm-report-footer">
        <?= e(smReportText(
            "SolarMan Sales & Payment Report",
            "SolarMan বিক্রয় ও পেমেন্ট রিপোর্ট"
        )) ?>
        &nbsp;·&nbsp;
        <?= date("Y") ?>
    </footer>

</main>

</body>
</html>
