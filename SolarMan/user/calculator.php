<?php
declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
require_once __DIR__ . "/../includes/language.php";

// ---------------------------------------------------------
// Helpers
// ---------------------------------------------------------

if (!function_exists("e")) {
    function e($value): string
    {
        return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
    }
}

function solarCalcText(string $en, string $bn): string
{
    global $lang;
    return $lang === "bn" ? $bn : $en;
}

function solarCalcUrl(string $path): string
{
    global $lang;

    return $path . (str_contains($path, "?") ? "&" : "?")
        . "lang=" . urlencode($lang);
}

function solarCalcNumber($value, float $default = 0): float
{
    if (!is_numeric($value)) {
        return $default;
    }

    $number = (float)$value;

    return is_finite($number) ? $number : $default;
}

// ---------------------------------------------------------
// Navigation
// ---------------------------------------------------------

$isLoggedIn = isLoggedIn();
$userRole = $isLoggedIn ? currentUserRole() : null;
$isCustomer = $isLoggedIn && $userRole === "user";

$homeUrl = "/SolarMan/index.php";
$productsUrl = "/SolarMan/view_products.php";
$loginUrl = "/SolarMan/login.php";
$registerUrl = "/SolarMan/register.php";
$logoutUrl = "/SolarMan/logout.php";

$dashboardUrl = match ($userRole) {
    "user" => "/SolarMan/user/user.php",
    "admin" => "/SolarMan/admin/admin.php",
    "technician" => "/SolarMan/technician/technician.php",
    default => ""
};

$profileUrl = "/SolarMan/user/profile.php";
$cartUrl = "/SolarMan/user/cart.php";

$cartCount = 0;

if ($isCustomer && is_array($_SESSION["cart"] ?? null)) {
    foreach ($_SESSION["cart"] as $item) {
        $quantity = is_array($item)
            ? ($item["quantity"] ?? 1)
            : $item;

        if (is_numeric($quantity) && (int)$quantity > 0) {
            $cartCount += (int)$quantity;
        }
    }
}

// ---------------------------------------------------------
// CSRF
// ---------------------------------------------------------

if (
    empty($_SESSION["calculator_csrf"]) ||
    !is_string($_SESSION["calculator_csrf"])
) {
    $_SESSION["calculator_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["calculator_csrf"];

// ---------------------------------------------------------
// Appliance defaults
// ---------------------------------------------------------

$applianceDefaults = [
    "LED Light" => [
        "bn" => "এলইডি লাইট",
        "watt" => 10,
        "hours" => 5
    ],
    "Ceiling Fan" => [
        "bn" => "সিলিং ফ্যান",
        "watt" => 70,
        "hours" => 8
    ],
    "Television" => [
        "bn" => "টেলিভিশন",
        "watt" => 100,
        "hours" => 4
    ],
    "Refrigerator" => [
        "bn" => "ফ্রিজ",
        "watt" => 150,
        "hours" => 8
    ],
    "Computer / Laptop" => [
        "bn" => "কম্পিউটার / ল্যাপটপ",
        "watt" => 150,
        "hours" => 6
    ],
    "Water Pump" => [
        "bn" => "পানির পাম্প",
        "watt" => 750,
        "hours" => 1
    ],
    "Air Conditioner" => [
        "bn" => "এয়ার কন্ডিশনার",
        "watt" => 1500,
        "hours" => 4
    ],
    "Router" => [
        "bn" => "রাউটার",
        "watt" => 15,
        "hours" => 24
    ]
];

// ---------------------------------------------------------
// Form defaults
// ---------------------------------------------------------

$form = [
    "system_type" => "hybrid",
    "roof_type" => "concrete",
    "roof_length" => "40",
    "roof_width" => "30",
    "monthly_bill" => "",
    "backup" => "yes",
    "backup_hours" => "4"
];

$appliances = [];

foreach ($applianceDefaults as $name => $data) {
    $appliances[$name] = [
        "quantity" => "0",
        "watt" => (string)$data["watt"],
        "hours" => (string)$data["hours"],
        "critical" => "0"
    ];
}

$errorMessage = "";
$result = false;
$calculation = [];

// ---------------------------------------------------------
// Read submitted form values
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    foreach ($form as $key => $default) {
        $value = $_POST[$key] ?? $default;

        if (is_string($value)) {
            $form[$key] = trim($value);
        }
    }

    $submittedAppliances = $_POST["appliances"] ?? [];

    if (is_array($submittedAppliances)) {
        foreach ($applianceDefaults as $name => $defaults) {
            $submitted = $submittedAppliances[$name] ?? [];

            if (!is_array($submitted)) {
                continue;
            }

            foreach (["quantity", "watt", "hours", "critical"] as $field) {
                $value = $submitted[$field] ?? $appliances[$name][$field];

                if (is_string($value) || is_numeric($value)) {
                    $appliances[$name][$field] = (string)$value;
                }
            }
        }
    }

    // -----------------------------------------------------
    // Validate CSRF
    // -----------------------------------------------------

    $submittedToken = $_POST["calculator_csrf"] ?? "";

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $errorMessage = solarCalcText(
            "Your session expired. Please refresh the page and try again.",
            "আপনার সেশন শেষ হয়েছে। পৃষ্ঠাটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );
    }

    // -----------------------------------------------------
    // Validate system and roof selections
    // -----------------------------------------------------

    if ($errorMessage === "") {

        if (!in_array(
            $form["system_type"],
            ["on_grid", "off_grid", "hybrid"],
            true
        )) {
            $errorMessage = solarCalcText(
                "Please select a valid solar system type.",
                "অনুগ্রহ করে সঠিক সোলার সিস্টেম নির্বাচন করুন।"
            );
        }

        if (!in_array(
            $form["roof_type"],
            ["tin", "concrete"],
            true
        )) {
            $errorMessage = solarCalcText(
                "Please select a valid roof type.",
                "অনুগ্রহ করে সঠিক ছাদের ধরন নির্বাচন করুন।"
            );
        }

        if (!in_array($form["backup"], ["yes", "no"], true)) {
            $errorMessage = solarCalcText(
                "Please select a valid backup option.",
                "অনুগ্রহ করে সঠিক ব্যাকআপ অপশন নির্বাচন করুন।"
            );
        }
    }

    // -----------------------------------------------------
    // Enforce system backup rules on the server
    // -----------------------------------------------------

    if ($errorMessage === "") {

        if ($form["system_type"] === "on_grid") {
            $form["backup"] = "no";
        } elseif ($form["system_type"] === "off_grid") {
            $form["backup"] = "yes";
        }
    }

    // -----------------------------------------------------
    // Read numeric inputs
    // -----------------------------------------------------

    $length = solarCalcNumber($form["roof_length"], -1);
    $width = solarCalcNumber($form["roof_width"], -1);
    $monthlyBill = solarCalcNumber($form["monthly_bill"], 0);
    $backupHours = solarCalcNumber($form["backup_hours"], -1);

    if ($errorMessage === "") {

        if (
            $length <= 0 ||
            $width <= 0 ||
            $length > 1000 ||
            $width > 1000 ||
            !is_finite($length * $width)
        ) {
            $errorMessage = solarCalcText(
                "Roof length and width must be greater than zero and not exceed 1,000 feet.",
                "ছাদের দৈর্ঘ্য ও প্রস্থ শূন্যের বেশি এবং ১,০০০ ফুটের মধ্যে হতে হবে।"
            );
        } elseif ($monthlyBill < 0 || $monthlyBill > 100000000) {
            $errorMessage = solarCalcText(
                "Please enter a valid monthly electricity bill.",
                "অনুগ্রহ করে সঠিক মাসিক বিদ্যুৎ বিল লিখুন।"
            );
        } elseif (
            $form["system_type"] !== "on_grid" &&
            $form["backup"] === "yes" &&
            ($backupHours <= 0 || $backupHours > 24)
        ) {
            $errorMessage = solarCalcText(
                "Backup duration must be between 0 and 24 hours.",
                "ব্যাকআপের সময় ০ থেকে ২৪ ঘণ্টার মধ্যে হতে হবে।"
            );
        }
    }

    // -----------------------------------------------------
    // Appliance validation and load calculation
    // -----------------------------------------------------

    $totalDailyWh = 0;
    $connectedLoadW = 0;
    $criticalLoadW = 0;
    $selectedApplianceCount = 0;

    if ($errorMessage === "") {

        foreach ($appliances as $name => $item) {

            $quantity = solarCalcNumber($item["quantity"], -1);
            $watt = solarCalcNumber($item["watt"], -1);
            $hours = solarCalcNumber($item["hours"], -1);
            $critical = $item["critical"];

            if (
                $quantity < 0 ||
                $quantity > 100 ||
                floor($quantity) !== $quantity ||
                $watt <= 0 ||
                $watt > 100000 ||
                $hours < 0 ||
                $hours > 24 ||
                !in_array($critical, ["0", "1"], true)
            ) {
                $errorMessage = solarCalcText(
                    "Please check the appliance quantity, wattage and daily usage hours.",
                    "অনুগ্রহ করে যন্ত্রের সংখ্যা, ওয়াট এবং দৈনিক ব্যবহারের সময় যাচাই করুন।"
                );
                break;
            }

            if ($quantity > 0) {
                $selectedApplianceCount++;

                $load = $quantity * $watt;

                $connectedLoadW += $load;
                $totalDailyWh += $load * $hours;

                if ($critical === "1") {
                    $criticalLoadW += $load;
                }
            }
        }

        if ($errorMessage === "" && $selectedApplianceCount === 0) {
            $errorMessage = solarCalcText(
                "Please add at least one appliance.",
                "অন্তত একটি বৈদ্যুতিক যন্ত্র নির্বাচন করুন।"
            );
        }
    }

    // -----------------------------------------------------
    // Calculate solar system
    // -----------------------------------------------------

    if ($errorMessage === "") {

        $dailyEnergyKwh = $totalDailyWh / 1000;
        $monthlyEnergyKwh = $dailyEnergyKwh * 30;

        // Project design assumptions:
        // 550W panel, 27.5 sq.ft per panel,
        // 4.5 peak sun hours, 75% performance ratio,
        // 20% sizing margin.

        $panelWatt = 550;
        $panelArea = 27.5;
        $peakSunHours = 4.5;
        $performanceRatio = 0.75;
        $sizingMargin = 1.20;

        $roofArea = $length * $width;

        $usablePercentage = $form["roof_type"] === "tin"
            ? 0.80
            : 0.70;

        $usableRoofArea = $roofArea * $usablePercentage;

        $maximumPanels = (int)floor(
            $usableRoofArea / $panelArea
        );

        $requiredPvKw = (
            ($dailyEnergyKwh * $sizingMargin) /
            ($peakSunHours * $performanceRatio)
        );

        $requiredPanels = (int)ceil(
            ($requiredPvKw * 1000) / $panelWatt
        );

        $recommendedPanels = min(
            $requiredPanels,
            $maximumPanels
        );

        $solarCapacityKw = (
            $recommendedPanels * $panelWatt
        ) / 1000;

        $dailyGeneration = (
            $solarCapacityKw *
            $peakSunHours *
            $performanceRatio
        );

        $monthlyGeneration = $dailyGeneration * 30;

        $roofCanSupportRequired = (
            $maximumPanels >= $requiredPanels
        );

        // -------------------------------------------------
        // Battery sizing
        // -------------------------------------------------

        $batteryRequired = false;
        $batteryEnergyKwh = 0;
        $batteryAh = 0;

        if ($form["system_type"] === "off_grid") {
            $batteryRequired = true;
        } elseif (
            $form["system_type"] === "hybrid" &&
            $form["backup"] === "yes"
        ) {
            $batteryRequired = true;
        }

        if ($batteryRequired) {

            if ($criticalLoadW <= 0) {
                $errorMessage = solarCalcText(
                    "Select at least one appliance as a critical backup load.",
                    "ব্যাকআপের জন্য অন্তত একটি গুরুত্বপূর্ণ যন্ত্র নির্বাচন করুন।"
                );
            } else {

                // 50% depth of discharge and 90% efficiency.
                $usableBatteryFactor = 0.50 * 0.90;

                $batteryEnergyKwh = (
                    $criticalLoadW * $backupHours / 1000
                ) / $usableBatteryFactor;

                // 24V nominal battery-bank estimate.
                $batteryAh = (
                    $batteryEnergyKwh * 1000
                ) / 24;
            }
        }

        // -------------------------------------------------
        // Inverter sizing
        // -------------------------------------------------

        $inverterKw = (
            $connectedLoadW * 1.25
        ) / 1000;

        // -------------------------------------------------
        // Final result
        // -------------------------------------------------

        if ($errorMessage === "") {

            $calculation = [
                "system_type" => $form["system_type"],
                "roof_type" => $form["roof_type"],
                "roof_area" => $roofArea,
                "usable_area" => $usableRoofArea,
                "maximum_panels" => $maximumPanels,
                "required_panels" => $requiredPanels,
                "recommended_panels" => $recommendedPanels,
                "solar_capacity" => $solarCapacityKw,
                "daily_energy" => $dailyEnergyKwh,
                "monthly_energy" => $monthlyEnergyKwh,
                "daily_generation" => $dailyGeneration,
                "monthly_generation" => $monthlyGeneration,
                "connected_load" => $connectedLoadW,
                "critical_load" => $criticalLoadW,
                "inverter_kw" => $inverterKw,
                "battery_required" => $batteryRequired,
                "battery_kwh" => $batteryEnergyKwh,
                "battery_ah" => $batteryAh,
                "backup_hours" => $backupHours,
                "roof_sufficient" => $roofCanSupportRequired
            ];

            $result = true;
        }
    }
}

// ---------------------------------------------------------
// Translation shortcuts
// ---------------------------------------------------------

$systemLabels = [
    "on_grid" => solarCalcText("On-grid", "অন-গ্রিড"),
    "off_grid" => solarCalcText("Off-grid", "অফ-গ্রিড"),
    "hybrid" => solarCalcText("Hybrid", "হাইব্রিড")
];

$roofLabels = [
    "tin" => solarCalcText("Tin shed", "টিনের ছাদ"),
    "concrete" => solarCalcText("Concrete roof", "কংক্রিটের ছাদ")
];

?>
<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>
        <?= e(solarCalcText(
            "Solar & Backup Calculator",
            "সোলার ও ব্যাকআপ ক্যালকুলেটর"
        )) ?> | SolarMan
    </title>

    <link rel="icon" href="/SolarMan/assets/images/solarman-logo.png">

    <style>
        :root {
            --green: #176b43;
            --green-dark: #105333;
            --green-hover: #267447;
            --green-light: #e8f3ec;
            --background: #f3f6f4;
            --border: #dce6df;
            --text: #24352c;
            --muted: #718078;
            --white: #ffffff;
            --orange: #e99b36;
            --shadow: 0 12px 35px rgba(22, 64, 39, .08);
        }

        * {
            box-sizing: border-box;
        }

        [hidden] {
            display: none !important;
        }

        body {
            margin: 0;
            padding: 24px;
            background: var(--background);
            color: var(--text);
            font-family: Arial, "Noto Sans Bengali", sans-serif;
        }

        button,
        input,
        select {
            font: inherit;
        }

        button {
            cursor: pointer;
        }

        .page {
            max-width: 1500px;
            margin: auto;
        }

        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 24px;
        }

        .logo img {
            display: block;
            width: 230px;
            height: 65px;
            object-fit: contain;
        }

        .top-nav {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 17px;
        }

        .top-nav a {
            color: var(--green);
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
        }

        .top-nav a:hover {
            text-decoration: underline;
        }

        .top-nav .logout {
            color: #b42318;
        }

        .cart-count {
            display: inline-block;
            min-width: 19px;
            padding: 2px 5px;
            border-radius: 20px;
            background: var(--green);
            color: white;
            text-align: center;
            font-size: 11px;
        }

        .language-switcher {
            position: relative;
            display: inline-flex;
            width: 150px;
            height: 40px;
            padding: 4px;
            border: 1px solid #cbd9ce;
            border-radius: 30px;
            background: #e4ece6;
            overflow: hidden;
            flex-shrink: 0;
        }

        .language-switcher a {
            position: relative;
            z-index: 2;
            display: flex;
            width: 50%;
            align-items: center;
            justify-content: center;
            border-radius: 25px;
            color: var(--green);
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
        }

        .language-switcher a.active {
            color: white;
        }

        .language-switcher::before {
            content: "";
            position: absolute;
            top: 4px;
            left: 4px;
            width: calc(50% - 4px);
            height: 30px;
            border-radius: 25px;
            background: var(--green);
            transition: transform .25s ease;
        }

        .language-switcher.english::before {
            transform: translateX(100%);
        }

        .wizard {
            display: grid;
            grid-template-columns: 210px minmax(0, 1fr) 350px;
            gap: 16px;
            align-items: stretch;
        }

        .brand-panel,
        .calculator-panel,
        .side-panel {
            min-width: 0;
            border: 1px solid var(--border);
            border-radius: 18px;
            background: white;
            box-shadow: var(--shadow);
        }

        .brand-panel {
            padding: 25px 18px;
            background: linear-gradient(160deg, #176b43, #0e4c30);
            color: white;
        }

        .brand-icon {
            display: flex;
            width: 65px;
            height: 65px;
            align-items: center;
            justify-content: center;
            margin-bottom: 25px;
            border: 1px solid #ffffff50;
            border-radius: 18px;
            background: #ffffff18;
            font-size: 34px;
        }

        .brand-panel .eyebrow {
            color: #c8e8d3;
            font-size: 11px;
            font-weight: bold;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .brand-panel h2 {
            margin: 8px 0 12px;
            font-size: 24px;
            line-height: 1.35;
        }

        .brand-panel p {
            color: #e0eee5;
            font-size: 13px;
            line-height: 1.8;
        }

        .brand-features {
            display: grid;
            gap: 13px;
            margin-top: 35px;
        }

        .brand-feature {
            display: flex;
            align-items: center;
            gap: 9px;
            color: #e8f4ec;
            font-size: 12px;
        }

        .brand-feature span:first-child {
            display: flex;
            width: 26px;
            height: 26px;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            background: #ffffff20;
        }

        .calculator-panel {
            padding: 25px;
        }

        .wizard-tools {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 25px;
        }

        .reset-button {
            padding: 9px 13px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: white;
            color: var(--green);
            font-size: 12px;
            font-weight: bold;
        }

        .reset-button:hover {
            background: var(--green-light);
        }

        .step-count {
            color: var(--muted);
            font-size: 12px;
            font-weight: bold;
        }

        .progress-track {
            height: 7px;
            margin-bottom: 28px;
            border-radius: 20px;
            background: #e9efeb;
            overflow: hidden;
        }

        .progress-fill {
            width: 16.66%;
            height: 100%;
            border-radius: 20px;
            background: linear-gradient(90deg, var(--green), #69ad7e);
            transition: width .25s ease;
        }

        .step-dots {
            display: flex;
            justify-content: space-between;
            gap: 5px;
            margin-bottom: 28px;
        }

        .step-dot {
            display: flex;
            flex: 1;
            align-items: center;
            gap: 5px;
            color: #9aa79f;
            font-size: 10px;
            font-weight: bold;
        }

        .step-dot span {
            display: flex;
            width: 24px;
            height: 24px;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            border-radius: 50%;
            background: #edf1ee;
        }

        .step-dot.active {
            color: var(--green);
        }

        .step-dot.active span,
        .step-dot.done span {
            background: var(--green);
            color: white;
        }

        .step-heading {
            margin-bottom: 24px;
        }

        .step-heading h1 {
            margin: 0 0 8px;
            color: #173e2a;
            font-size: 23px;
            line-height: 1.4;
        }

        .step-heading p {
            margin: 0;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
        }

        .choice-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }

        .choice-grid.three {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }

        .choice-card {
            position: relative;
            display: flex;
            min-height: 125px;
            flex-direction: column;
            align-items: flex-start;
            justify-content: center;
            gap: 8px;
            padding: 17px;
            border: 1.5px solid var(--border);
            border-radius: 13px;
            background: white;
            color: var(--text);
            text-align: left;
            transition: .2s ease;
        }

        .choice-card:hover {
            border-color: #80b797;
            transform: translateY(-2px);
        }

        .choice-card.selected {
            border-color: var(--green);
            background: #f0f8f2;
            box-shadow: 0 0 0 2px #176b4312;
        }

        .choice-card.selected::after {
            content: "✓";
            position: absolute;
            top: 10px;
            right: 12px;
            display: flex;
            width: 22px;
            height: 22px;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: var(--green);
            color: white;
            font-size: 12px;
            font-weight: bold;
        }

        .choice-icon {
            font-size: 29px;
        }

        .choice-card strong {
            font-size: 14px;
        }

        .choice-card small {
            color: var(--muted);
            font-size: 11px;
            line-height: 1.5;
        }

        .field-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 15px;
        }

        .field {
            min-width: 0;
            margin-bottom: 15px;
        }

        .field label {
            display: block;
            margin-bottom: 7px;
            color: #405248;
            font-size: 12px;
            font-weight: bold;
        }

        .field input,
        .field select {
            width: 100%;
            min-width: 0;
            padding: 12px;
            border: 1px solid #d4ded7;
            border-radius: 9px;
            background: white;
            color: var(--text);
            font-size: 14px;
        }

        .field input:focus,
        .field select:focus {
            outline: none;
            border-color: var(--green);
            box-shadow: 0 0 0 3px #176b4315;
        }

        .input-unit {
            position: relative;
        }

        .input-unit input {
            padding-right: 55px;
        }

        .input-unit span {
            position: absolute;
            top: 50%;
            right: 12px;
            color: var(--muted);
            font-size: 11px;
            transform: translateY(-50%);
        }

        .quick-values {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
            margin-top: 9px;
        }

        .quick-values button {
            padding: 7px 10px;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: white;
            color: var(--green);
            font-size: 11px;
        }

        .quick-values button:hover {
            background: var(--green-light);
        }

        .info-box {
            padding: 13px;
            border: 1px solid #dcebe0;
            border-radius: 10px;
            background: #f5faf6;
            color: #587063;
            font-size: 12px;
            line-height: 1.7;
        }

        .appliance-list {
            display: grid;
            gap: 10px;
        }

        .appliance-row {
            display: grid;
            grid-template-columns: 38px minmax(0, 1fr) 85px;
            align-items: center;
            gap: 10px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: white;
        }

        .appliance-icon {
            display: flex;
            width: 36px;
            height: 36px;
            align-items: center;
            justify-content: center;
            border-radius: 10px;
            background: var(--green-light);
            font-size: 19px;
        }

        .appliance-main {
            min-width: 0;
        }

        .appliance-main strong {
            display: block;
            font-size: 12px;
        }

        .appliance-main small {
            display: block;
            margin-top: 4px;
            color: var(--muted);
            font-size: 10px;
        }

        .appliance-controls {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 5px;
        }

        .appliance-controls button {
            width: 25px;
            height: 27px;
            padding: 0;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #f6f8f6;
            color: var(--green);
            font-weight: bold;
        }

        .appliance-controls output {
            min-width: 18px;
            text-align: center;
            font-size: 12px;
            font-weight: bold;
        }

        .appliance-extra {
            display: grid;
            grid-column: 1 / -1;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 9px;
            padding-top: 10px;
            border-top: 1px solid #edf1ee;
        }

        .appliance-extra label {
            display: block;
            color: var(--muted);
            font-size: 10px;
        }

        .appliance-extra input {
            width: 100%;
            margin-top: 5px;
            padding: 8px;
            border: 1px solid var(--border);
            border-radius: 7px;
            font-size: 12px;
        }

        .critical-option {
            display: flex;
            grid-column: 1 / -1;
            align-items: center;
            gap: 7px;
            color: var(--green);
            font-size: 11px;
            font-weight: bold;
        }

        .critical-option input {
            width: auto;
            margin: 0;
            accent-color: var(--green);
        }

        .wizard-actions {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-top: 28px;
        }

        .wizard-actions button {
            min-width: 115px;
            padding: 13px 18px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: white;
            color: var(--green);
            font-size: 13px;
            font-weight: bold;
        }

        .wizard-actions button.primary {
            border-color: var(--green);
            background: var(--green);
            color: white;
        }

        .wizard-actions button.primary:hover {
            background: var(--green-hover);
        }

        .wizard-actions button:disabled {
            opacity: .45;
            cursor: not-allowed;
        }

        .side-panel {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 20px;
            text-align: center;
        }

        .side-panel h3 {
            margin: 0 0 8px;
            color: var(--green);
            font-size: 16px;
        }

        .side-panel p {
            margin: 0 0 20px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.7;
        }

        .energy-diagram {
            display: grid;
            width: 100%;
            gap: 12px;
        }

        .diagram-home {
            padding: 18px 10px;
            border: 1px solid var(--border);
            border-radius: 13px;
            background: #f6faf7;
        }

        .diagram-home .house {
            font-size: 47px;
        }

        .diagram-home strong {
            display: block;
            margin-top: 6px;
            color: var(--green);
            font-size: 12px;
        }

        .diagram-components {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 9px;
        }

        .diagram-component {
            padding: 12px 5px;
            border: 1px solid var(--border);
            border-radius: 11px;
            background: white;
        }

        .diagram-component span {
            display: block;
            font-size: 24px;
        }

        .diagram-component strong {
            display: block;
            margin-top: 5px;
            color: #405248;
            font-size: 10px;
        }

        .diagram-line {
            color: #82a68d;
            font-size: 20px;
        }

        .result-section {
            margin-top: 5px;
        }

        .result-title {
            margin-bottom: 18px;
        }

        .result-title h2 {
            margin: 0 0 6px;
            color: var(--green);
            font-size: 22px;
        }

        .result-title p {
            margin: 0;
            color: var(--muted);
            font-size: 12px;
        }

        .result-tiles {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px;
            margin-bottom: 15px;
        }

        .result-tile {
            min-width: 0;
            padding: 15px 11px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: #f5faf6;
        }

        .result-tile small {
            display: block;
            color: var(--muted);
            font-size: 10px;
        }

        .result-tile strong {
            display: block;
            margin-top: 7px;
            color: var(--green);
            font-size: 20px;
            overflow-wrap: anywhere;
        }

        .result-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
            margin: 15px 0;
        }

        .result-item {
            padding: 13px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: white;
        }

        .result-item small {
            display: block;
            color: var(--muted);
            font-size: 10px;
        }

        .result-item strong {
            display: block;
            margin-top: 5px;
            color: var(--text);
            font-size: 15px;
        }

        .result-alert {
            padding: 13px;
            margin: 14px 0;
            border-radius: 10px;
            font-size: 12px;
            line-height: 1.7;
        }

        .result-alert.good {
            border: 1px solid #c9e6d1;
            background: #eff9f1;
            color: #176b43;
        }

        .result-alert.warn {
            border: 1px solid #f0dfb9;
            background: #fff8e8;
            color: #825b16;
        }

        .assumptions {
            margin-top: 15px;
            padding: 13px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fafcfb;
        }

        .assumptions summary {
            color: var(--green);
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
        }

        .assumptions p {
            color: var(--muted);
            font-size: 11px;
            line-height: 1.8;
        }

        .error-message {
            padding: 12px 14px;
            margin-bottom: 18px;
            border: 1px solid #f4caca;
            border-radius: 9px;
            background: #fff0f0;
            color: #a51d1d;
            font-size: 12px;
            line-height: 1.7;
        }

        .footer {
            padding: 22px 10px 5px;
            color: var(--muted);
            text-align: center;
            font-size: 11px;
        }

        /* =========================================
        ANIMATED DRS ENERGY FLOW
        ========================================= */

        .energy-animation {
            width: 100%;
            margin-top: 12px;
        }

        .energy-animation .energy-stage {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
            align-items: center;
        }

        .energy-node {
            position: relative;
            display: flex;
            min-height: 105px;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 12px 7px;
            border: 1px solid var(--border);
            border-radius: 13px;
            background: #f8fbf9;
            overflow: hidden;
        }

        .energy-node .energy-icon {
            font-size: 34px;
            line-height: 1.2;
        }

        .energy-node strong {
            color: var(--green);
            font-size: 11px;
        }

        .energy-node small {
            color: var(--muted);
            font-size: 9px;
        }

        .energy-node.solar-node {
            background: #fffaf0;
            border-color: #f0dfb9;
        }

        .energy-node.inverter-node {
            background: #f0f8f2;
            border-color: #cce3d2;
        }

        .energy-node.battery-node {
            background: #f2f6ff;
            border-color: #d5dff3;
        }

        .energy-node.home-node {
            background: #f0f8f2;
            border-color: #cce3d2;
        }

        .energy-node.grid-node {
            background: #f7f4ff;
            border-color: #ded4f2;
        }

        .energy-node[hidden] {
            display: none !important;
        }

        .energy-connector {
            position: relative;
            display: flex;
            min-height: 25px;
            align-items: center;
            justify-content: center;
            color: var(--green);
            font-size: 20px;
            overflow: hidden;
        }

        .energy-connector .flow-line {
            position: absolute;
            width: 4px;
            height: 100%;
            border-radius: 10px;
            background: #d7e8dc;
        }

        .energy-connector .flow-particle {
            position: absolute;
            z-index: 2;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: #45a66a;
            box-shadow: 0 0 10px #45a66a;
            animation: energyFlowDown 1.5s linear infinite;
        }

        @keyframes energyFlowDown {
            0% {
                transform: translateY(-16px);
                opacity: 0;
            }

            20% {
                opacity: 1;
            }

            80% {
                opacity: 1;
            }

            100% {
                transform: translateY(16px);
                opacity: 0;
            }
        }

        .sun-rays {
            animation: sunPulse 2s ease-in-out infinite;
            transform-origin: center;
        }

        @keyframes sunPulse {
            0%, 100% {
                transform: scale(1);
                filter: brightness(1);
            }

            50% {
                transform: scale(1.13);
                filter: brightness(1.2);
            }
        }

        .panel-glow {
            animation: panelGlow 2s ease-in-out infinite;
        }

        @keyframes panelGlow {
            0%, 100% {
                box-shadow: 0 0 0 rgba(65, 160, 96, 0);
            }

            50% {
                box-shadow: 0 0 18px rgba(65, 160, 96, .22);
            }
        }

        .battery-fill {
            position: relative;
            width: 48px;
            height: 25px;
            padding: 3px;
            border: 2px solid #5075ae;
            border-radius: 5px;
        }

        .battery-fill::before {
            content: "";
            position: absolute;
            top: 6px;
            right: -6px;
            width: 4px;
            height: 9px;
            border-radius: 0 3px 3px 0;
            background: #5075ae;
        }

        .battery-level {
            width: 75%;
            height: 100%;
            border-radius: 2px;
            background: #63b77d;
            animation: batteryCharge 3s ease-in-out infinite alternate;
        }

        @keyframes batteryCharge {
            from {
                width: 25%;
            }

            to {
                width: 95%;
            }
        }

        .energy-status {
            margin-top: 14px;
            padding: 11px;
            border: 1px solid #dcebe0;
            border-radius: 10px;
            background: #f5faf6;
            color: var(--green);
            font-size: 11px;
            line-height: 1.7;
            text-align: center;
        }

        .energy-legend {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 12px;
            margin-top: 12px;
        }

        .energy-legend span {
            display: flex;
            align-items: center;
            gap: 5px;
            color: var(--muted);
            font-size: 9px;
        }

        .energy-legend i {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #45a66a;
        }

        .energy-legend span:nth-child(2) i {
            background: #e9a43b;
        }

        .energy-legend span:nth-child(3) i {
            background: #668bc1;
        }

        @media (prefers-reduced-motion: reduce) {
            .energy-animation *,
            .energy-animation *::before,
            .energy-animation *::after {
                animation: none !important;
                transition: none !important;
            }
        }

        @media (max-width: 1150px) {
            .wizard {
                grid-template-columns: 190px minmax(0, 1fr);
            }

            .side-panel {
                grid-column: 1 / -1;
                display: block;
                padding: 25px;
            }

            .energy-diagram {
                grid-template-columns: repeat(3, minmax(0, 1fr));
                align-items: center;
            }

            .diagram-home {
                grid-column: span 1;
            }
        }

        @media (max-width: 760px) {
            body {
                padding: 12px;
            }

            .topbar {
                justify-content: center;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            .top-nav {
                justify-content: center;
                gap: 12px;
            }

            .wizard {
                grid-template-columns: 1fr;
            }

            .brand-panel {
                padding: 18px;
            }

            .brand-icon {
                width: 48px;
                height: 48px;
                margin-bottom: 12px;
                font-size: 25px;
            }

            .brand-panel h2 {
                font-size: 19px;
            }

            .brand-features {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 9px;
                margin-top: 15px;
            }

            .calculator-panel {
                padding: 17px;
            }

            .side-panel {
                grid-column: auto;
            }

            .step-dot {
                justify-content: center;
            }

            .step-dot label {
                display: none;
            }

            .choice-grid.three {
                grid-template-columns: 1fr;
            }

            .choice-grid.three .choice-card {
                min-height: 90px;
            }
        }

        @media (max-width: 480px) {
            .field-grid {
                grid-template-columns: 1fr;
                gap: 0;
            }

            .choice-grid {
                gap: 8px;
            }

            .choice-card {
                min-height: 110px;
                padding: 12px;
            }

            .choice-card strong {
                font-size: 12px;
            }

            .step-heading h1 {
                font-size: 20px;
            }

            .appliance-row {
                grid-template-columns: 32px minmax(0, 1fr) 78px;
                gap: 7px;
                padding: 9px;
            }

            .appliance-icon {
                width: 31px;
                height: 31px;
                font-size: 16px;
            }

            .result-tiles {
                grid-template-columns: 1fr;
            }

            .result-grid {
                grid-template-columns: 1fr;
            }

            .wizard-actions button {
                min-width: 0;
                flex: 1;
                padding: 12px 8px;
            }

            .energy-diagram {
                grid-template-columns: 1fr;
            }
        }
    </style>

</head>

<body>



<div class="page">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <div class="wizard">

        <!-- LEFT BRAND PANEL -->

        <aside class="brand-panel">

            <div class="brand-icon">☀️</div>

            <div class="eyebrow">SOLARMAN ENERGY</div>

            <h2>
                <?= e(solarCalcText(
                    "Solar & Backup Calculator",
                    "সোলার ও ব্যাকআপ ক্যালকুলেটর"
                )) ?>
            </h2>

            <p>
                <?= e(solarCalcText(
                    "Find a preliminary solar solution based on your roof, electricity usage and backup needs.",
                    "আপনার ছাদ, বিদ্যুৎ ব্যবহার এবং ব্যাকআপের চাহিদা অনুযায়ী প্রাথমিক সোলার সমাধান হিসাব করুন।"
                )) ?>
            </p>

            <div class="brand-features">

                <div class="brand-feature">
                    <span>✓</span>
                    <span><?= e(solarCalcText("Easy calculation", "সহজ হিসাব")) ?></span>
                </div>

                <div class="brand-feature">
                    <span>✓</span>
                    <span><?= e(solarCalcText("Three system types", "তিন ধরনের সিস্টেম")) ?></span>
                </div>

                <div class="brand-feature">
                    <span>✓</span>
                    <span><?= e(solarCalcText("Battery estimation", "ব্যাটারি হিসাব")) ?></span>
                </div>

                <div class="brand-feature">
                    <span>✓</span>
                    <span><?= e(solarCalcText("Bangla & English", "বাংলা ও ইংরেজি")) ?></span>
                </div>

            </div>

        </aside>

        <!-- CENTER CALCULATOR -->

        <main class="calculator-panel">

            <div class="wizard-tools">

                <button type="button" class="reset-button" id="resetWizard">
                    ↻
                    <?= e(solarCalcText("Start new estimate", "নতুন হিসাব শুরু করুন")) ?>
                </button>

                <span class="step-count" id="stepCount">
                    <?= e(solarCalcText("Step 1 of 6", "ধাপ ১ / ৬")) ?>
                </span>

            </div>

            <div
                class="progress-track"
                role="progressbar"
                aria-label="Calculator progress"
                aria-valuemin="0"
                aria-valuemax="100"
                aria-valuenow="16"
                id="progressTrack"
            >
                <div class="progress-fill" id="progressFill"></div>
            </div>

            <div class="step-dots" id="stepDots">

                <div class="step-dot active">
                    <span>1</span><label><?= e(solarCalcText("System", "সিস্টেম")) ?></label>
                </div>

                <div class="step-dot">
                    <span>2</span><label><?= e(solarCalcText("Roof", "ছাদ")) ?></label>
                </div>

                <div class="step-dot">
                    <span>3</span><label><?= e(solarCalcText("Usage", "ব্যবহার")) ?></label>
                </div>

                <div class="step-dot">
                    <span>4</span><label><?= e(solarCalcText("Backup", "ব্যাকআপ")) ?></label>
                </div>

                <div class="step-dot">
                    <span>5</span><label><?= e(solarCalcText("Appliances", "যন্ত্রপাতি")) ?></label>
                </div>

                <div class="step-dot">
                    <span>6</span><label><?= e(solarCalcText("Result", "ফলাফল")) ?></label>
                </div>

            </div>

            <?php if ($errorMessage !== ""): ?>
                <div class="error-message" role="alert">
                    <?= e($errorMessage) ?>
                </div>
            <?php endif; ?>

            <form method="POST" id="calculatorForm">

                <input
                    type="hidden"
                    name="calculator_csrf"
                    value="<?= e($csrfToken) ?>"
                >

                <!-- STEP 1: SYSTEM -->

                <section class="wizard-step" data-step="1">

                    <div class="step-heading">
                        <h1>
                            <?= e(solarCalcText(
                                "What type of solar system do you need?",
                                "আপনার কী ধরনের সোলার সিস্টেম প্রয়োজন?"
                            )) ?>
                        </h1>

                        <p>
                            <?= e(solarCalcText(
                                "Choose the system that best matches your electricity needs.",
                                "আপনার বিদ্যুতের চাহিদার সঙ্গে মিল রেখে সিস্টেম নির্বাচন করুন।"
                            )) ?>
                        </p>
                    </div>

                    <div class="choice-grid three">

                        <button
                            type="button"
                            class="choice-card system-choice <?= $form["system_type"] === "on_grid" ? "selected" : "" ?>"
                            data-field="system_type"
                            data-value="on_grid"
                        >
                            <span class="choice-icon">☀️</span>
                            <strong><?= e(solarCalcText("On-grid", "অন-গ্রিড")) ?></strong>
                            <small>
                                <?= e(solarCalcText(
                                    "Connected to the utility grid.",
                                    "বিদ্যুৎ গ্রিডের সঙ্গে সংযুক্ত।"
                                )) ?>
                            </small>
                        </button>

                        <button
                            type="button"
                            class="choice-card system-choice <?= $form["system_type"] === "off_grid" ? "selected" : "" ?>"
                            data-field="system_type"
                            data-value="off_grid"
                        >
                            <span class="choice-icon">🔋</span>
                            <strong><?= e(solarCalcText("Off-grid", "অফ-গ্রিড")) ?></strong>
                            <small>
                                <?= e(solarCalcText(
                                    "Independent system with battery storage.",
                                    "ব্যাটারি সংরক্ষণসহ স্বতন্ত্র সিস্টেম।"
                                )) ?>
                            </small>
                        </button>

                        <button
                            type="button"
                            class="choice-card system-choice <?= $form["system_type"] === "hybrid" ? "selected" : "" ?>"
                            data-field="system_type"
                            data-value="hybrid"
                        >
                            <span class="choice-icon">⚡</span>
                            <strong><?= e(solarCalcText("Hybrid", "হাইব্রিড")) ?></strong>
                            <small>
                                <?= e(solarCalcText(
                                    "Solar, grid and optional battery backup.",
                                    "সোলার, গ্রিড এবং ঐচ্ছিক ব্যাটারি ব্যাকআপ।"
                                )) ?>
                            </small>
                        </button>

                    </div>

                    <input
                        type="hidden"
                        name="system_type"
                        id="system_type"
                        value="<?= e($form["system_type"]) ?>"
                    >

                </section>

                <!-- STEP 2: ROOF -->

                <section class="wizard-step" data-step="2" hidden>

                    <div class="step-heading">
                        <h1>
                            <?= e(solarCalcText(
                                "Tell us about your roof",
                                "আপনার ছাদ সম্পর্কে তথ্য দিন"
                            )) ?>
                        </h1>

                        <p>
                            <?= e(solarCalcText(
                                "Select your roof type and enter its approximate dimensions.",
                                "ছাদের ধরন নির্বাচন করে আনুমানিক দৈর্ঘ্য ও প্রস্থ লিখুন।"
                            )) ?>
                        </p>
                    </div>

                    <div class="choice-grid">

                        <button
                            type="button"
                            class="choice-card roof-choice <?= $form["roof_type"] === "concrete" ? "selected" : "" ?>"
                            data-field="roof_type"
                            data-value="concrete"
                        >
                            <span class="choice-icon">🏢</span>
                            <strong><?= e(solarCalcText("Concrete roof", "কংক্রিটের ছাদ")) ?></strong>
                            <small><?= e(solarCalcText("Usable area assumption: 70%", "ব্যবহারযোগ্য জায়গার ধারণা: ৭০%")) ?></small>
                        </button>

                        <button
                            type="button"
                            class="choice-card roof-choice <?= $form["roof_type"] === "tin" ? "selected" : "" ?>"
                            data-field="roof_type"
                            data-value="tin"
                        >
                            <span class="choice-icon">🏠</span>
                            <strong><?= e(solarCalcText("Tin shed", "টিনের ছাদ")) ?></strong>
                            <small><?= e(solarCalcText("Usable area assumption: 80%", "ব্যবহারযোগ্য জায়গার ধারণা: ৮০%")) ?></small>
                        </button>

                    </div>

                    <input
                        type="hidden"
                        name="roof_type"
                        id="roof_type"
                        value="<?= e($form["roof_type"]) ?>"
                    >

                    <div class="field-grid" style="margin-top:22px">

                        <div class="field">
                            <label for="roof_length">
                                <?= e(solarCalcText("Roof length (feet)", "ছাদের দৈর্ঘ্য (ফুট)")) ?>
                            </label>

                            <div class="input-unit">
                                <input
                                    type="number"
                                    name="roof_length"
                                    id="roof_length"
                                    min="0.01"
                                    max="1000"
                                    step="any"
                                    required
                                    value="<?= e($form["roof_length"]) ?>"
                                >
                                <span>ft</span>
                            </div>
                        </div>

                        <div class="field">
                            <label for="roof_width">
                                <?= e(solarCalcText("Roof width (feet)", "ছাদের প্রস্থ (ফুট)")) ?>
                            </label>

                            <div class="input-unit">
                                <input
                                    type="number"
                                    name="roof_width"
                                    id="roof_width"
                                    min="0.01"
                                    max="1000"
                                    step="any"
                                    required
                                    value="<?= e($form["roof_width"]) ?>"
                                >
                                <span>ft</span>
                            </div>
                        </div>

                    </div>

                    <div class="info-box" id="roofPreview">
                        <?= e(solarCalcText(
                            "Your usable roof area will be estimated after calculation.",
                            "হিসাবের পর আপনার ব্যবহারযোগ্য ছাদের ক্ষেত্রফল নির্ধারণ করা হবে।"
                        )) ?>
                    </div>

                </section>

                <!-- STEP 3: ELECTRICITY USAGE -->

                <section class="wizard-step" data-step="3" hidden>

                    <div class="step-heading">
                        <h1>
                            <?= e(solarCalcText(
                                "What is your electricity usage?",
                                "আপনার বিদ্যুৎ ব্যবহারের পরিমাণ কত?"
                            )) ?>
                        </h1>

                        <p>
                            <?= e(solarCalcText(
                                "Enter your average monthly electricity bill. You will add appliances in the next step.",
                                "আপনার গড় মাসিক বিদ্যুৎ বিল লিখুন। পরের ধাপে বৈদ্যুতিক যন্ত্রপাতি নির্বাচন করবেন।"
                            )) ?>
                        </p>
                    </div>

                    <div class="field">
                        <label for="monthly_bill">
                            <?= e(solarCalcText("Monthly electricity bill (optional)", "মাসিক বিদ্যুৎ বিল (ঐচ্ছিক)")) ?>
                        </label>

                        <div class="input-unit">
                            <input
                                type="number"
                                name="monthly_bill"
                                id="monthly_bill"
                                min="0"
                                max="100000000"
                                step="any"
                                placeholder="8000"
                                value="<?= e($form["monthly_bill"]) ?>"
                            >
                            <span>৳ / month</span>
                        </div>

                        <div class="quick-values">
                            <?php foreach ([2000, 3000, 5000, 8000, 10000, 15000] as $amount): ?>
                                <button
                                    type="button"
                                    class="bill-chip"
                                    data-value="<?= $amount ?>"
                                >
                                    ৳<?= number_format($amount) ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="info-box">
                        <?= e(solarCalcText(
                            "The appliance list is used to estimate your daily energy consumption. Your electricity bill is collected as additional reference information.",
                            "আপনার দৈনিক বিদ্যুৎ ব্যবহার নির্ণয়ে যন্ত্রপাতির তালিকা ব্যবহার করা হবে। বিদ্যুৎ বিল অতিরিক্ত তথ্য হিসেবে রাখা হচ্ছে।"
                        )) ?>
                    </div>

                </section>

                <!-- STEP 4: BACKUP -->

                <section class="wizard-step" data-step="4" hidden>

                    <div class="step-heading">
                        <h1>
                            <?= e(solarCalcText(
                                "Do you need backup during load-shedding?",
                                "লোডশেডিংয়ের সময় কি ব্যাকআপ প্রয়োজন?"
                            )) ?>
                        </h1>

                        <p>
                            <?= e(solarCalcText(
                                "Choose whether you need battery storage.",
                                "আপনার ব্যাটারি ব্যাকআপ প্রয়োজন কি না নির্বাচন করুন।"
                            )) ?>
                        </p>
                    </div>

                    <div class="choice-grid">

                        <button
                            type="button"
                            class="choice-card backup-choice <?= $form["backup"] === "yes" ? "selected" : "" ?>"
                            data-field="backup"
                            data-value="yes"
                        >
                            <span class="choice-icon">🔋</span>
                            <strong><?= e(solarCalcText("Yes, I need backup", "হ্যাঁ, ব্যাকআপ প্রয়োজন")) ?></strong>
                            <small><?= e(solarCalcText("Include battery sizing", "ব্যাটারির ধারণক্ষমতা হিসাব করুন")) ?></small>
                        </button>

                        <button
                            type="button"
                            class="choice-card backup-choice <?= $form["backup"] === "no" ? "selected" : "" ?>"
                            data-field="backup"
                            data-value="no"
                        >
                            <span class="choice-icon">☀️</span>
                            <strong><?= e(solarCalcText("No battery backup", "ব্যাটারি ব্যাকআপ প্রয়োজন নেই")) ?></strong>
                            <small><?= e(solarCalcText("Solar and grid only", "শুধু সোলার ও গ্রিড")) ?></small>
                        </button>

                    </div>

                    <input
                        type="hidden"
                        name="backup"
                        id="backup"
                        value="<?= e($form["backup"]) ?>"
                    >

                    <div class="field" id="backupDurationBox" style="margin-top:20px">
                        <label for="backup_hours">
                            <?= e(solarCalcText("Required backup duration", "প্রয়োজনীয় ব্যাকআপ সময়")) ?>
                        </label>

                        <div class="input-unit">
                            <input
                                type="number"
                                name="backup_hours"
                                id="backup_hours"
                                min="0.5"
                                max="24"
                                step="0.5"
                                value="<?= e($form["backup_hours"]) ?>"
                            >
                            <span><?= e(solarCalcText("hours", "ঘণ্টা")) ?></span>
                        </div>
                    </div>

                    <div class="info-box" id="backupSystemNote">
                        <?= e(solarCalcText(
                            "Off-grid systems require battery storage. On-grid systems do not include battery backup in this calculator.",
                            "অফ-গ্রিড সিস্টেমে ব্যাটারি প্রয়োজন। এই ক্যালকুলেটরে অন-গ্রিড সিস্টেমে ব্যাটারি ব্যাকআপ অন্তর্ভুক্ত করা হয় না।"
                        )) ?>
                    </div>

                </section>

                <!-- STEP 5: APPLIANCES -->

                <section class="wizard-step" data-step="5" hidden>

                    <div class="step-heading">
                        <h1>
                            <?= e(solarCalcText(
                                "Which appliances do you use?",
                                "আপনি কোন কোন বৈদ্যুতিক যন্ত্র ব্যবহার করেন?"
                            )) ?>
                        </h1>

                        <p>
                            <?= e(solarCalcText(
                                "Set the quantity, wattage and daily usage. Mark the appliances that must run during backup.",
                                "যন্ত্রের সংখ্যা, ওয়াট এবং দৈনিক ব্যবহারের সময় নির্ধারণ করুন। ব্যাকআপের সময় চালু রাখতে চান এমন যন্ত্র চিহ্নিত করুন।"
                            )) ?>
                        </p>
                    </div>

                    <div class="appliance-list">

                        <?php
                        $applianceIcons = [
                            "LED Light" => "💡",
                            "Ceiling Fan" => "🌀",
                            "Television" => "📺",
                            "Refrigerator" => "🧊",
                            "Computer / Laptop" => "💻",
                            "Water Pump" => "🚰",
                            "Air Conditioner" => "❄️",
                            "Router" => "📶"
                        ];
                        ?>

                        <?php foreach ($applianceDefaults as $name => $data): ?>

                            <?php $item = $appliances[$name]; ?>

                            <div class="appliance-row">

                                <div class="appliance-icon">
                                    <?= e($applianceIcons[$name]) ?>
                                </div>

                                <div class="appliance-main">
                                    <strong>
                                        <?= e($lang === "bn" ? $data["bn"] : $name) ?>
                                    </strong>

                                    <small>
                                        <?= e($item["watt"]) ?> W ·
                                        <?= e($item["hours"]) ?>
                                        <?= e(solarCalcText("hours/day", "ঘণ্টা/দিন")) ?>
                                    </small>
                                </div>

                                <div class="appliance-controls">

                                    <button
                                        type="button"
                                        class="qty-minus"
                                        aria-label="Decrease quantity"
                                    >−</button>

                                    <output class="quantity-output">
                                        <?= e($item["quantity"]) ?>
                                    </output>

                                    <button
                                        type="button"
                                        class="qty-plus"
                                        aria-label="Increase quantity"
                                    >+</button>

                                    <input
                                        type="hidden"
                                        class="quantity-input"
                                        name="appliances[<?= e($name) ?>][quantity]"
                                        value="<?= e($item["quantity"]) ?>"
                                    >

                                </div>

                                <div class="appliance-extra">

                                    <label>
                                        <?= e(solarCalcText("Watt per unit", "প্রতি যন্ত্রের ওয়াট")) ?>

                                        <input
                                            type="number"
                                            class="appliance-watt"
                                            name="appliances[<?= e($name) ?>][watt]"
                                            min="1"
                                            max="100000"
                                            step="any"
                                            value="<?= e($item["watt"]) ?>"
                                        >
                                    </label>

                                    <label>
                                        <?= e(solarCalcText("Hours per day", "প্রতিদিন ব্যবহারের ঘণ্টা")) ?>

                                        <input
                                            type="number"
                                            class="appliance-hours"
                                            name="appliances[<?= e($name) ?>][hours]"
                                            min="0"
                                            max="24"
                                            step="0.5"
                                            value="<?= e($item["hours"]) ?>"
                                        >
                                    </label>

                                    <label class="critical-option">
                                        <input
                                            type="checkbox"
                                            class="critical-checkbox"
                                            name="appliances[<?= e($name) ?>][critical]"
                                            value="1"
                                            <?= $item["critical"] === "1" ? "checked" : "" ?>
                                        >

                                        <?= e(solarCalcText(
                                            "Keep running during backup",
                                            "ব্যাকআপের সময় চালু থাকবে"
                                        )) ?>
                                    </label>

                                    <input
                                        type="hidden"
                                        name="appliances[<?= e($name) ?>][critical]"
                                        value="0"
                                        class="critical-fallback"
                                    >

                                </div>

                            </div>

                        <?php endforeach; ?>

                    </div>

                    <div class="info-box" style="margin-top:15px">
                        <?= e(solarCalcText(
                            "Choose at least one appliance. Select critical appliances if you need battery backup.",
                            "অন্তত একটি যন্ত্র নির্বাচন করুন। ব্যাটারি ব্যাকআপ প্রয়োজন হলে গুরুত্বপূর্ণ যন্ত্র চিহ্নিত করুন।"
                        )) ?>
                    </div>

                </section>

                <!-- STEP 6: RESULT -->

                <section class="wizard-step" data-step="6" hidden>

                    <?php if ($result): ?>

                        <div class="result-section">

                            <div class="result-title">
                                <h2>
                                    <?= e(solarCalcText(
                                        "Your recommended solar system",
                                        "আপনার জন্য প্রস্তাবিত সোলার সিস্টেম"
                                    )) ?>
                                </h2>

                                <p>
                                    <?= e(solarCalcText(
                                        "Your preliminary system estimate is ready.",
                                        "আপনার প্রাথমিক সিস্টেমের হিসাব প্রস্তুত।"
                                    )) ?>
                                </p>
                            </div>

                            <div class="result-tiles">

                                <div class="result-tile">
                                    <small><?= e(solarCalcText("Solar capacity", "সোলার ক্ষমতা")) ?></small>
                                    <strong><?= number_format($calculation["solar_capacity"], 2) ?> kW</strong>
                                </div>

                                <div class="result-tile">
                                    <small><?= e(solarCalcText("Solar panels", "সোলার প্যানেল")) ?></small>
                                    <strong><?= (int)$calculation["recommended_panels"] ?></strong>
                                </div>

                                <div class="result-tile">
                                    <small><?= e(solarCalcText("Inverter capacity", "ইনভার্টার ক্ষমতা")) ?></small>
                                    <strong><?= number_format($calculation["inverter_kw"], 2) ?> kW</strong>
                                </div>

                            </div>

                            <div class="result-grid">

                                <div class="result-item">
                                    <small><?= e(solarCalcText("System type", "সিস্টেমের ধরন")) ?></small>
                                    <strong><?= e($systemLabels[$calculation["system_type"]]) ?></strong>
                                </div>

                                <div class="result-item">
                                    <small><?= e(solarCalcText("Roof type", "ছাদের ধরন")) ?></small>
                                    <strong><?= e($roofLabels[$calculation["roof_type"]]) ?></strong>
                                </div>

                                <div class="result-item">
                                    <small><?= e(solarCalcText("Daily energy consumption", "দৈনিক বিদ্যুৎ ব্যবহার")) ?></small>
                                    <strong><?= number_format($calculation["daily_energy"], 2) ?> kWh</strong>
                                </div>

                                <div class="result-item">
                                    <small><?= e(solarCalcText("Monthly energy consumption", "মাসিক বিদ্যুৎ ব্যবহার")) ?></small>
                                    <strong><?= number_format($calculation["monthly_energy"], 2) ?> kWh</strong>
                                </div>

                                <div class="result-item">
                                    <small><?= e(solarCalcText("Estimated daily generation", "আনুমানিক দৈনিক উৎপাদন")) ?></small>
                                    <strong><?= number_format($calculation["daily_generation"], 2) ?> kWh</strong>
                                </div>

                                <div class="result-item">
                                    <small><?= e(solarCalcText("Estimated monthly generation", "আনুমানিক মাসিক উৎপাদন")) ?></small>
                                    <strong><?= number_format($calculation["monthly_generation"], 2) ?> kWh</strong>
                                </div>

                                <div class="result-item">
                                    <small><?= e(solarCalcText("Total roof area", "ছাদের মোট ক্ষেত্রফল")) ?></small>
                                    <strong><?= number_format($calculation["roof_area"], 2) ?> sq.ft</strong>
                                </div>

                                <div class="result-item">
                                    <small><?= e(solarCalcText("Usable roof area", "ব্যবহারযোগ্য ছাদের ক্ষেত্রফল")) ?></small>
                                    <strong><?= number_format($calculation["usable_area"], 2) ?> sq.ft</strong>
                                </div>

                            </div>

                            <?php if ($calculation["battery_required"]): ?>

                                <div class="result-grid">

                                    <div class="result-item">
                                        <small><?= e(solarCalcText("Estimated battery energy", "আনুমানিক ব্যাটারি শক্তি")) ?></small>
                                        <strong><?= number_format($calculation["battery_kwh"], 2) ?> kWh</strong>
                                    </div>

                                    <div class="result-item">
                                        <small><?= e(solarCalcText("Estimated battery bank", "আনুমানিক ব্যাটারি ব্যাংক")) ?></small>
                                        <strong><?= number_format($calculation["battery_ah"], 0) ?> Ah / 24V</strong>
                                    </div>

                                </div>

                            <?php else: ?>

                                <div class="result-alert good">
                                    <?= e(solarCalcText(
                                        "Battery storage is not included in this on-grid / no-backup configuration.",
                                        "এই অন-গ্রিড / ব্যাকআপবিহীন কনফিগারেশনে ব্যাটারি অন্তর্ভুক্ত করা হয়নি।"
                                    )) ?>
                                </div>

                            <?php endif; ?>

                            <?php if ($calculation["roof_sufficient"]): ?>

                                <div class="result-alert good">
                                    ✓
                                    <?= e(solarCalcText(
                                        "Your estimated usable roof area can accommodate the calculated panel quantity.",
                                        "আপনার ছাদের ব্যবহারযোগ্য জায়গায় হিসাব করা প্যানেলের সংখ্যা স্থাপন করা সম্ভব বলে অনুমান করা হচ্ছে।"
                                    )) ?>
                                </div>

                            <?php else: ?>

                                <div class="result-alert warn">
                                    ⚠
                                    <?= e(solarCalcText(
                                        "Your roof may not have enough usable area for the full calculated panel quantity. A technician should review the design.",
                                        "হিসাব অনুযায়ী সব প্যানেল স্থাপনের জন্য ছাদের ব্যবহারযোগ্য জায়গা পর্যাপ্ত নাও হতে পারে। একজন টেকনিশিয়ানের পর্যালোচনা প্রয়োজন।"
                                    )) ?>

                                    <br>
                                    <?= e(solarCalcText("Required panels:", "প্রয়োজনীয় প্যানেল:")) ?>
                                    <?= (int)$calculation["required_panels"] ?>

                                    ·

                                    <?= e(solarCalcText("Available panels:", "সম্ভব প্যানেল:")) ?>
                                    <?= (int)$calculation["maximum_panels"] ?>
                                </div>

                            <?php endif; ?>

                            <details class="assumptions">
                                <summary>
                                    <?= e(solarCalcText(
                                        "Calculation assumptions and details",
                                        "হিসাবের ধারণা ও বিস্তারিত"
                                    )) ?>
                                </summary>

                                <p>
                                    <?= e(solarCalcText(
                                        "Solar panel rating: 550W. Approximate panel area: 27.5 sq.ft. Peak sun hours: 4.5 hours/day. Performance ratio: 75%. Solar sizing margin: 20%. Tin roof usable area: 80%. Concrete roof usable area: 70%.",
                                        "সোলার প্যানেলের ক্ষমতা: ৫৫০W। প্রতি প্যানেলের আনুমানিক ক্ষেত্রফল: ২৭.৫ বর্গফুট। পিক সান আওয়ার: দৈনিক ৪.৫ ঘণ্টা। পারফরম্যান্স রেশিও: ৭৫%। সোলার সাইজিং মার্জিন: ২০%। টিনের ছাদের ব্যবহারযোগ্য ক্ষেত্রফল: ৮০%। কংক্রিটের ছাদের ব্যবহারযোগ্য ক্ষেত্রফল: ৭০%।"
                                    )) ?>
                                </p>

                                <p>
                                    <?= e(solarCalcText(
                                        "Battery estimation uses 50% depth of discharge, 90% efficiency and a nominal 24V battery bank. Inverter capacity includes a 25% sizing allowance.",
                                        "ব্যাটারির হিসাব ৫০% ডিসচার্জ, ৯০% দক্ষতা এবং ২৪V ব্যাটারি ব্যাংক ধরে করা হয়েছে। ইনভার্টারের ক্ষমতায় ২৫% অতিরিক্ত মার্জিন রাখা হয়েছে।"
                                    )) ?>
                                </p>
                            </details>

                            <div class="info-box" style="margin-top:15px">
                                <?= e(solarCalcText(
                                    "This is a preliminary estimate, not a certified engineering design or guaranteed generation figure. Actual system sizing depends on site inspection, shading, orientation, surge loads, equipment specifications and installation conditions.",
                                    "এটি একটি প্রাথমিক হিসাব, প্রত্যয়িত ইঞ্জিনিয়ারিং ডিজাইন বা নিশ্চিত বিদ্যুৎ উৎপাদনের প্রতিশ্রুতি নয়। প্রকৃত সিস্টেমের ক্ষমতা নির্ভর করবে সাইট পরিদর্শন, ছায়া, দিক, সার্জ লোড, যন্ত্রের স্পেসিফিকেশন এবং ইনস্টলেশনের অবস্থার ওপর।"
                                )) ?>
                            </div>

                        </div>

                    <?php else: ?>

                        <div class="step-heading">
                            <h1>
                                <?= e(solarCalcText(
                                    "Review your selections",
                                    "আপনার নির্বাচনগুলো যাচাই করুন"
                                )) ?>
                            </h1>

                            <p>
                                <?= e(solarCalcText(
                                    "Submit your information to calculate your preliminary solar system recommendation.",
                                    "আপনার প্রাথমিক সোলার সিস্টেমের হিসাব পেতে তথ্য জমা দিন।"
                                )) ?>
                            </p>
                        </div>

                        <div class="info-box">
                            <?= e(solarCalcText(
                                "Your solar panel, inverter and battery estimates will be calculated using the selections from the previous steps.",
                                "আগের ধাপগুলোতে দেওয়া তথ্য অনুযায়ী সোলার প্যানেল, ইনভার্টার ও ব্যাটারির আনুমানিক ক্ষমতা নির্ধারণ করা হবে।"
                            )) ?>
                        </div>

                    <?php endif; ?>

                </section>

                <!-- NAVIGATION -->

                <div class="wizard-actions" id="wizardActions">

                    <button type="button" id="previousStep" disabled>
                        ‹ <?= e(solarCalcText("Back", "পেছনে")) ?>
                    </button>

                    <button
                        type="button"
                        class="primary"
                        id="nextStep"
                    >
                        <?= e(solarCalcText("Continue", "চালিয়ে যান")) ?> →
                    </button>

                    <button
                        type="submit"
                        class="primary"
                        id="calculateButton"
                        hidden
                    >
                        <?= e(solarCalcText(
                            "Calculate my system",
                            "আমার সিস্টেম হিসাব করুন"
                        )) ?>
                    </button>

                    <button
                        type="button"
                        class="primary"
                        id="editAnswers"
                        hidden
                    >
                        <?= e(solarCalcText("Edit answers", "তথ্য পরিবর্তন করুন")) ?>
                    </button>

                </div>

            </form>

        </main>

        <!-- RIGHT SIDE DIAGRAM -->


        <!-- ANIMATED DRS ENERGY FLOW -->

        <aside class="side-panel">

            <h3>
                <?= e(solarCalcText(
                    "How a DRS system works",
                    "একটি ডিআরএস সিস্টেম কীভাবে কাজ করে"
                )) ?>
            </h3>

            <p>
                <?= e(solarCalcText(
                    "Follow the animated flow of solar electricity from sunlight to your home.",
                    "সূর্যের আলো থেকে আপনার বাড়িতে বিদ্যুৎ পৌঁছানোর অ্যানিমেশন দেখুন।"
                )) ?>
            </p>

            <div
                class="energy-animation"
                id="energyAnimation"
                data-system="<?= e($form["system_type"]) ?>"
            >

                <div class="energy-stage">

                    <!-- SUN -->

                    <div class="energy-node solar-node">

                        <span class="energy-icon sun-rays">☀️</span>

                        <strong>
                            <?= e(solarCalcText("Sunlight", "সূর্যের আলো")) ?>
                        </strong>

                        <small>
                            <?= e(solarCalcText("Solar energy", "সৌরশক্তি")) ?>
                        </small>

                    </div>

                    <!-- SOLAR PANEL -->

                    <div class="energy-node panel-glow">

                        <span class="energy-icon">🔆</span>

                        <strong>
                            <?= e(solarCalcText("Solar Panel", "সোলার প্যানেল")) ?>
                        </strong>

                        <small>
                            <?= e(solarCalcText("DC electricity", "DC বিদ্যুৎ")) ?>
                        </small>

                    </div>

                </div>

                <div class="energy-connector">
                    <span class="flow-line"></span>
                    <span class="flow-particle"></span>
                </div>

                <!-- INVERTER -->

                <div class="energy-node inverter-node">

                    <span class="energy-icon">⚡</span>

                    <strong>
                        <?= e(solarCalcText("Inverter", "ইনভার্টার")) ?>
                    </strong>

                    <small>
                        <?= e(solarCalcText(
                            "Converts DC to AC",
                            "DC থেকে AC বিদ্যুৎ"
                        )) ?>
                    </small>

                </div>

                <div class="energy-connector">
                    <span class="flow-line"></span>
                    <span class="flow-particle"></span>
                </div>

                <!-- ENERGY DESTINATIONS -->

                <div class="energy-stage">

                    <!-- BATTERY -->

                    <div
                        class="energy-node battery-node"
                        id="animationBattery"
                    >

                        <div class="battery-fill">
                            <div class="battery-level"></div>
                        </div>

                        <strong>
                            <?= e(solarCalcText("Battery", "ব্যাটারি")) ?>
                        </strong>

                        <small>
                            <?= e(solarCalcText(
                                "Energy storage",
                                "বিদ্যুৎ সংরক্ষণ"
                            )) ?>
                        </small>

                    </div>

                    <!-- HOME -->

                    <div class="energy-node home-node">

                        <span class="energy-icon">🏡</span>

                        <strong>
                            <?= e(solarCalcText("Your Home", "আপনার বাড়ি")) ?>
                        </strong>

                        <small>
                            <?= e(solarCalcText(
                                "AC electricity",
                                "AC বিদ্যুৎ"
                            )) ?>
                        </small>

                    </div>

                    <!-- GRID -->

                    <div
                        class="energy-node grid-node"
                        id="animationGrid"
                    >

                        <span class="energy-icon">🏙️</span>

                        <strong>
                            <?= e(solarCalcText("Utility Grid", "বিদ্যুৎ গ্রিড")) ?>
                        </strong>

                        <small>
                            <?= e(solarCalcText(
                                "Grid connection",
                                "গ্রিড সংযোগ"
                            )) ?>
                        </small>

                    </div>

                    <!-- APPLIANCES -->

                    <div class="energy-node">

                        <span class="energy-icon">💡</span>

                        <strong>
                            <?= e(solarCalcText(
                                "Home Appliances",
                                "বাড়ির যন্ত্রপাতি"
                            )) ?>
                        </strong>

                        <small>
                            <?= e(solarCalcText(
                                "Lights, fans & more",
                                "লাইট, ফ্যান ও অন্যান্য"
                            )) ?>
                        </small>

                    </div>

                </div>

            </div>

            <div class="energy-status" id="energyStatus" aria-live="polite">

                <?= e(solarCalcText(
                    "Hybrid: Solar power can supply your home, charge the battery and interact with the grid.",
                    "হাইব্রিড: সোলার বিদ্যুৎ বাড়িতে ব্যবহার, ব্যাটারি চার্জ এবং গ্রিডের সঙ্গে আদান-প্রদান করতে পারে।"
                )) ?>

            </div>

            <div class="energy-legend">

                <span><i></i>
                    <?= e(solarCalcText("Solar flow", "সোলার বিদ্যুৎ")) ?>
                </span>

                <span><i></i>
                    <?= e(solarCalcText("Solar energy", "সৌরশক্তি")) ?>
                </span>

                <span><i></i>
                    <?= e(solarCalcText("Stored energy", "সংরক্ষিত শক্তি")) ?>
                </span>

            </div>

        </aside>


    </div>

    <section style="margin-top:24px;background:#fff;border:1px solid #dfe8e2;border-radius:20px;padding:24px 28px;box-shadow:0 6px 18px rgba(13,59,44,.06)">

        <h3 style="margin:0 0 6px;color:#0d3b2c;font-size:20px">
            <?= e(solarCalcText("What would you like to do next?", "এরপর আপনি কী করতে চান?")) ?>
        </h3>

        <p style="margin:0 0 16px;color:#5d6f66">
            <?= e(solarCalcText(
                "Use your estimate to choose the right equipment or ask for expert help.",
                "আপনার হিসাব ব্যবহার করে সঠিক সরঞ্জাম বেছে নিন অথবা বিশেষজ্ঞের সাহায্য নিন।"
            )) ?>
        </p>

        <div style="display:flex;flex-wrap:wrap;gap:12px">
            <a class="sm-tool-link" href="/SolarMan/view_products.php?lang=<?= e($lang) ?>" style="padding:12px 22px;border-radius:12px;background:#0f4b34;color:#fff;font-weight:700;text-decoration:none">
                <?= e(solarCalcText("Browse solar products", "সোলার পণ্য দেখুন")) ?>
            </a>
            <a class="sm-tool-link" href="/SolarMan/user/assessment.php?lang=<?= e($lang) ?>" style="padding:12px 22px;border-radius:12px;border:1px solid #cfe0d6;color:#0d3b2c;font-weight:700;text-decoration:none">
                <?= e(solarCalcText("Request a site assessment", "সাইট মূল্যায়নের অনুরোধ করুন")) ?>
            </a>
            <a class="sm-tool-link" href="/SolarMan/solar_assistant.php?lang=<?= e($lang) ?>" style="padding:12px 22px;border-radius:12px;border:1px solid #cfe0d6;color:#0d3b2c;font-weight:700;text-decoration:none">
                <?= e(solarCalcText("Ask the AI assistant", "এআই সহায়ককে জিজ্ঞাসা করুন")) ?>
            </a>
        </div>

    </section>

    <footer class="footer">
        © <?= date("Y") ?> SolarMan.
        <?= e(solarCalcText(
            "Solar energy made easier.",
            "সোলার বিদ্যুৎ এখন আরও সহজ।"
        )) ?>
    </footer>

</div>

<script>
"use strict";

document.addEventListener("DOMContentLoaded", function () {

    const form = document.getElementById("calculatorForm");

    const steps = Array.from(
        document.querySelectorAll(".wizard-step")
    );

    const dots = Array.from(
        document.querySelectorAll(".step-dot")
    );

    const previousButton = document.getElementById("previousStep");
    const nextButton = document.getElementById("nextStep");
    const calculateButton = document.getElementById("calculateButton");
    const editButton = document.getElementById("editAnswers");

    const progressFill = document.getElementById("progressFill");
    const progressTrack = document.getElementById("progressTrack");
    const stepCount = document.getElementById("stepCount");

    const resetButton = document.getElementById("resetWizard");

    const systemInput = document.getElementById("system_type");
    const roofInput = document.getElementById("roof_type");
    const backupInput = document.getElementById("backup");

    const backupDurationBox = document.getElementById("backupDurationBox");
    const backupHoursInput = document.getElementById("backup_hours");

    const lang = document.documentElement.lang;

    const storageKey = "solarman_calculator_state_v1";

    const text = {
        step: lang === "bn" ? "ধাপ" : "Step",
        of: lang === "bn" ? " / " : " of ",
        continue: lang === "bn" ? "চালিয়ে যান" : "Continue",
        invalid: lang === "bn"
            ? "অনুগ্রহ করে এই ধাপের প্রয়োজনীয় তথ্য সঠিকভাবে পূরণ করুন।"
            : "Please complete the required fields correctly before continuing."
    };

    let currentStep = 1;
    let savedCalculatorState = null;

    const serverResultExists = <?= $result ? "true" : "false" ?>;
    const serverErrorExists = <?= $errorMessage !== "" ? "true" : "false" ?>;

    // -----------------------------------------------------
    // Save calculator state
    // -----------------------------------------------------

    function saveCalculatorState() {

        const fields = Array.from(
            form.querySelectorAll("input")
        ).filter(function (field) {
            return field.name !== "calculator_csrf";
        });

        const state = {
            step: currentStep,
            fields: fields.map(function (field) {
                return {
                    name: field.name,
                    type: field.type,
                    value: field.value,
                    checked: field.checked
                };
            })
        };

        try {
            sessionStorage.setItem(
                storageKey,
                JSON.stringify(state)
            );
        } catch (error) {
            console.warn("Could not save calculator state.", error);
        }
    }

    // -----------------------------------------------------
    // Restore calculator state
    // -----------------------------------------------------

    function restoreCalculatorState() {

        try {

            const saved = sessionStorage.getItem(storageKey);

            if (!saved) {
                return;
            }

            const state = JSON.parse(saved);

            if (
                !state ||
                !Array.isArray(state.fields) ||
                !Number.isInteger(state.step) ||
                state.step < 1 ||
                state.step > 6
            ) {
                sessionStorage.removeItem(storageKey);
                return;
            }

            const fields = Array.from(
                form.querySelectorAll("input")
            ).filter(function (field) {
                return field.name !== "calculator_csrf";
            });

            state.fields.forEach(function (savedField, index) {

                const field = fields[index];

                if (
                    !field ||
                    field.name !== savedField.name ||
                    field.type !== savedField.type
                ) {
                    return;
                }

                if (field.type === "checkbox") {
                    field.checked = Boolean(savedField.checked);
                } else {
                    field.value = String(savedField.value ?? "");
                }
            });

            savedCalculatorState = state;

        } catch (error) {

            console.warn("Could not restore calculator state.", error);

            try {
                sessionStorage.removeItem(storageKey);
            } catch (storageError) {
                console.warn("Could not clear calculator state.", storageError);
            }
        }
    }

    // Restore saved fields before displaying the wizard.
    restoreCalculatorState();

    // -----------------------------------------------------
    // Preserve calculator state when switching language
    // -----------------------------------------------------

    document.querySelectorAll(".language-switcher a").forEach(
        function (link) {

            link.addEventListener("click", function (event) {

                // The final result is created by a POST request.
                // Re-submit the existing form with the selected language
                // so PHP can calculate and display the result again.
                if (serverResultExists) {
                    event.preventDefault();

                    form.action = link.href;
                    form.submit();

                    return;
                }

                // Earlier wizard stages continue using sessionStorage.
                saveCalculatorState();
            });

        }
    );

    // -----------------------------------------------------
    // Step display
    // -----------------------------------------------------

    function showStep(number) {

        currentStep = Math.max(1, Math.min(6, number));

        steps.forEach(function (step) {
            step.hidden = Number(step.dataset.step) !== currentStep;
        });

        dots.forEach(function (dot, index) {

            dot.classList.toggle(
                "active",
                index + 1 === currentStep
            );

            dot.classList.toggle(
                "done",
                index + 1 < currentStep
            );
        });

        const progress = (currentStep / 6) * 100;

        progressFill.style.width = progress + "%";

        progressTrack.setAttribute(
            "aria-valuenow",
            String(Math.round(progress))
        );

        stepCount.textContent =
            text.step + " " + currentStep + text.of + "6";

        previousButton.disabled = currentStep === 1;

        nextButton.hidden = currentStep === 6;
        calculateButton.hidden = currentStep !== 6 || serverResultExists;
        editButton.hidden = currentStep !== 6 || !serverResultExists;

        if (currentStep === 6 && !serverResultExists) {
            calculateButton.hidden = false;
        }

        if (currentStep !== 6) {
            nextButton.textContent = text.continue + " →";
        }

        window.scrollTo({
            top: 0,
            behavior: "smooth"
        });
    }

    // -----------------------------------------------------
    // Selection cards
    // -----------------------------------------------------

    function selectCard(button) {

        const field = button.dataset.field;
        const value = button.dataset.value;

        const input = document.getElementById(field);

        if (!input) {
            return;
        }

        input.value = value;

        document.querySelectorAll(
            '[data-field="' + field + '"]'
        ).forEach(function (card) {
            card.classList.toggle(
                "selected",
                card.dataset.value === value
            );
        });

        updateBackupVisibility();
    }

    document.querySelectorAll(".choice-card[data-field]").forEach(function (card) {

        card.addEventListener("click", function () {
            selectCard(card);
        });

    });

    // -----------------------------------------------------
    // System and backup rules
    // -----------------------------------------------------

    function updateBackupVisibility() {

        const system = systemInput.value;
        const backup = backupInput.value;

        if (system === "on_grid") {

            backupInput.value = "no";

            document.querySelectorAll(
                '[data-field="backup"]'
            ).forEach(function (card) {
                card.classList.toggle(
                    "selected",
                    card.dataset.value === "no"
                );
            });

            backupDurationBox.hidden = true;
            backupHoursInput.required = false;

        } else if (system === "off_grid") {

            backupInput.value = "yes";

            document.querySelectorAll(
                '[data-field="backup"]'
            ).forEach(function (card) {
                card.classList.toggle(
                    "selected",
                    card.dataset.value === "yes"
                );
            });

            backupDurationBox.hidden = false;
            backupHoursInput.required = true;

        } else {

            backupDurationBox.hidden = backup !== "yes";
            backupHoursInput.required = backup === "yes";
        }
    }


    // -----------------------------------------------------
    // Animated DRS system configuration
    // -----------------------------------------------------

    function updateEnergyAnimation() {

        const animation = document.getElementById("energyAnimation");
        const battery = document.getElementById("animationBattery");
        const grid = document.getElementById("animationGrid");
        const status = document.getElementById("energyStatus");

        if (!animation || !battery || !grid || !status) {
            return;
        }

        const system = systemInput.value;
        const backup = backupInput.value;

        animation.dataset.system = system;

        if (system === "on_grid") {

            battery.hidden = true;
            grid.hidden = false;

            status.textContent = lang === "bn"
                ? "অন-গ্রিড: সোলার প্যানেল থেকে ইনভার্টারের মাধ্যমে বাড়িতে বিদ্যুৎ সরবরাহ হয়। অতিরিক্ত বিদ্যুৎ গ্রিডে যেতে পারে।"
                : "On-grid: Solar panels supply your home through the inverter. Excess electricity may be sent to the utility grid.";

        } else if (system === "off_grid") {

            battery.hidden = false;
            grid.hidden = true;

            status.textContent = lang === "bn"
                ? "অফ-গ্রিড: সোলার প্যানেল বিদ্যুৎ উৎপাদন করে। ব্যাটারিতে শক্তি সংরক্ষণ হয় এবং প্রয়োজনের সময় বাড়িতে বিদ্যুৎ সরবরাহ করে।"
                : "Off-grid: Solar panels generate electricity, the battery stores energy, and stored power can supply your home when needed.";

        } else {

            grid.hidden = false;
            battery.hidden = backup !== "yes";

            status.textContent = backup === "yes"
                ? (
                    lang === "bn"
                        ? "হাইব্রিড: সোলার বিদ্যুৎ বাড়িতে ব্যবহার হয়, ব্যাটারি চার্জ হতে পারে এবং প্রয়োজন অনুযায়ী গ্রিডের সঙ্গে সংযোগ থাকে।"
                        : "Hybrid: Solar power supplies your home, can charge the battery and works with the utility grid."
                )
                : (
                    lang === "bn"
                        ? "হাইব্রিড: সোলার বিদ্যুৎ বাড়িতে ব্যবহার হয় এবং গ্রিডের সঙ্গে সংযোগ থাকে। বর্তমানে ব্যাটারি ব্যাকআপ নির্বাচন করা হয়নি।"
                        : "Hybrid: Solar power supplies your home and works with the utility grid. Battery backup is currently disabled."
                );
        }
    }


    // -----------------------------------------------------
    // Roof preview
    // -----------------------------------------------------

    function updateRoofPreview() {

        const length = Number(
            document.getElementById("roof_length").value
        );

        const width = Number(
            document.getElementById("roof_width").value
        );

        const percentage = roofInput.value === "tin" ? 0.80 : 0.70;

        const area = length * width;
        const usable = area * percentage;

        const preview = document.getElementById("roofPreview");

        if (
            Number.isFinite(area) &&
            Number.isFinite(usable) &&
            area > 0
        ) {

            preview.textContent = lang === "bn"
                ? "মোট ছাদের ক্ষেত্রফল: " + area.toFixed(2) +
                  " বর্গফুট · আনুমানিক ব্যবহারযোগ্য ক্ষেত্রফল: " +
                  usable.toFixed(2) + " বর্গফুট"
                : "Total roof area: " + area.toFixed(2) +
                  " sq.ft · Estimated usable area: " +
                  usable.toFixed(2) + " sq.ft";

        } else {

            preview.textContent = lang === "bn"
                ? "হিসাবের পর আপনার ব্যবহারযোগ্য ছাদের ক্ষেত্রফল নির্ধারণ করা হবে।"
                : "Your usable roof area will be estimated after calculation.";
        }
    }

    document.getElementById("roof_length").addEventListener(
        "input",
        updateRoofPreview
    );

    document.getElementById("roof_width").addEventListener(
        "input",
        updateRoofPreview
    );

    // -----------------------------------------------------
    // Refresh restored visual selections
    // -----------------------------------------------------

    function refreshRestoredInterface() {

        document.querySelectorAll(".choice-card[data-field]").forEach(
            function (card) {

                const field = document.getElementById(
                    card.dataset.field
                );

                if (field) {
                    card.classList.toggle(
                        "selected",
                        field.value === card.dataset.value
                    );
                }
            }
        );

        document.querySelectorAll(".appliance-row").forEach(
            function (row) {

                const quantityInput = row.querySelector(".quantity-input");
                const quantityOutput = row.querySelector(".quantity-output");

                const wattInput = row.querySelector(".appliance-watt");
                const hoursInput = row.querySelector(".appliance-hours");

                const summary = row.querySelector(".appliance-main small");

                quantityOutput.textContent = quantityInput.value;

                summary.textContent =
                    wattInput.value + " W · " +
                    hoursInput.value +
                    (lang === "bn" ? " ঘণ্টা/দিন" : " hours/day");

                const checkbox = row.querySelector(".critical-checkbox");
                const fallback = row.querySelector(".critical-fallback");

                fallback.disabled = checkbox.checked;
            }
        );

        updateBackupVisibility();
        updateRoofPreview();
        updateEnergyAnimation();
    }

    // -----------------------------------------------------
    // Bill quick selection
    // -----------------------------------------------------

    document.querySelectorAll(".bill-chip").forEach(function (button) {

        button.addEventListener("click", function () {

            document.getElementById("monthly_bill").value =
                button.dataset.value;

        });

    });

    // -----------------------------------------------------
    // Appliance quantity controls
    // -----------------------------------------------------

    document.querySelectorAll(".appliance-row").forEach(function (row) {

        const quantityInput = row.querySelector(".quantity-input");
        const quantityOutput = row.querySelector(".quantity-output");

        function changeQuantity(amount) {

            let value = Number(quantityInput.value) || 0;

            value = Math.max(0, Math.min(100, value + amount));

            quantityInput.value = String(value);
            quantityOutput.textContent = String(value);
        }

        row.querySelector(".qty-minus").addEventListener(
            "click",
            function () {
                changeQuantity(-1);
            }
        );

        row.querySelector(".qty-plus").addEventListener(
            "click",
            function () {
                changeQuantity(1);
            }
        );

        const wattInput = row.querySelector(".appliance-watt");
        const hoursInput = row.querySelector(".appliance-hours");

        function updateSummary() {

            const watt = wattInput.value;
            const hours = hoursInput.value;

            const small = row.querySelector(".appliance-main small");

            small.textContent =
                watt + " W · " + hours +
                (lang === "bn" ? " ঘণ্টা/দিন" : " hours/day");
        }

        wattInput.addEventListener("input", updateSummary);
        hoursInput.addEventListener("input", updateSummary);

    });

    // -----------------------------------------------------
    // Critical appliance checkbox fallback
    // -----------------------------------------------------

    document.querySelectorAll(".appliance-row").forEach(function (row) {

        const checkbox = row.querySelector(".critical-checkbox");
        const fallback = row.querySelector(".critical-fallback");

        checkbox.addEventListener("change", function () {
            fallback.disabled = checkbox.checked;
        });

        fallback.disabled = checkbox.checked;

    });

    // -----------------------------------------------------
    // Step validation
    // -----------------------------------------------------

    function validateCurrentStep() {

        const activeStep = document.querySelector(
            '.wizard-step[data-step="' + currentStep + '"]'
        );

        if (!activeStep) {
            return true;
        }

        const requiredFields = Array.from(
            activeStep.querySelectorAll(
                "input[required], select[required]"
            )
        );

        for (const field of requiredFields) {

            if (!field.checkValidity()) {

                field.reportValidity();
                return false;
            }
        }

        if (currentStep === 5) {

            let selected = 0;

            document.querySelectorAll(".quantity-input").forEach(
                function (input) {
                    if (Number(input.value) > 0) {
                        selected++;
                    }
                }
            );

            if (selected === 0) {
                alert(lang === "bn"
                    ? "অন্তত একটি বৈদ্যুতিক যন্ত্র নির্বাচন করুন।"
                    : "Please select at least one appliance.");

                return false;
            }
        }

        return true;
    }

    // -----------------------------------------------------
    // Navigation
    // -----------------------------------------------------

    nextButton.addEventListener("click", function () {

        if (!validateCurrentStep()) {
            return;
        }

        if (currentStep === 4) {
            updateBackupVisibility();
        }

        showStep(currentStep + 1);
    });

    previousButton.addEventListener("click", function () {

        showStep(currentStep - 1);
    });

    editButton.addEventListener("click", function () {

        showStep(1);
    });

    // -----------------------------------------------------
    // Reset
    // -----------------------------------------------------

    resetButton.addEventListener("click", function () {

        try {
            sessionStorage.removeItem(storageKey);
        } catch (error) {
            console.warn("Could not clear calculator state.", error);
        }

        window.location.href =
            window.location.pathname + "?lang=" + encodeURIComponent(lang);

    });

    // -----------------------------------------------------
    // Final submit validation
    // -----------------------------------------------------

    form.addEventListener("submit", function (event) {

        updateBackupVisibility();

        const length = Number(
            document.getElementById("roof_length").value
        );

        const width = Number(
            document.getElementById("roof_width").value
        );

        if (
            !Number.isFinite(length) ||
            !Number.isFinite(width) ||
            length <= 0 ||
            width <= 0
        ) {

            event.preventDefault();
            showStep(2);

            alert(text.invalid);
            return;
        }

        let selectedAppliances = 0;

        document.querySelectorAll(".quantity-input").forEach(
            function (input) {
                if (Number(input.value) > 0) {
                    selectedAppliances++;
                }
            }
        );

        if (selectedAppliances === 0) {

            event.preventDefault();
            showStep(5);

            alert(lang === "bn"
                ? "অন্তত একটি বৈদ্যুতিক যন্ত্র নির্বাচন করুন।"
                : "Please select at least one appliance.");

            return;
        }

        if (
            systemInput.value !== "on_grid" &&
            backupInput.value === "yes" &&
            (
                !Number.isFinite(Number(backupHoursInput.value)) ||
                Number(backupHoursInput.value) <= 0 ||
                Number(backupHoursInput.value) > 24
            )
        ) {

            event.preventDefault();
            showStep(4);

            backupHoursInput.focus();
            return;
        }

        // Clear the temporary language-switch state.
        // The submitted POST will calculate a fresh result.
        try {
            sessionStorage.removeItem(storageKey);
        } catch (error) {
            console.warn("Could not clear calculator state.", error);
        }
    });

    // -----------------------------------------------------
    // Initial state
    // -----------------------------------------------------

    refreshRestoredInterface();
    updateEnergyAnimation();

    if (serverResultExists) {

        showStep(6);

        try {
            sessionStorage.removeItem(storageKey);
        } catch (error) {
            console.warn("Could not clear calculator state.", error);
        }

    } else if (serverErrorExists) {

        showStep(5);

    } else if (savedCalculatorState !== null) {

        showStep(savedCalculatorState.step);

    } else {

        showStep(1);
    }

});
</script>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
