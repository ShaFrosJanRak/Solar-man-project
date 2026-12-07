<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function assessmentText(string $english, string $bangla): string {
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Language-aware URL helper
// ---------------------------------------------------------

function assessmentUrl(string $path): string {
    global $lang;

    return $path . (str_contains($path, "?") ? "&" : "?")
        . "lang=" . urlencode($lang);
}

// ---------------------------------------------------------
// Unicode-safe character length
// ---------------------------------------------------------

function assessmentLength(string $value): int {
    if (function_exists("mb_strlen")) {
        return mb_strlen($value, "UTF-8");
    }

    $count = preg_match_all('/./us', $value, $matches);

    return $count === false ? strlen($value) : $count;
}

// ---------------------------------------------------------
// Secure output
// ---------------------------------------------------------

if (!function_exists("e")) {
    function e($value): string {
        return htmlspecialchars(
            (string)($value ?? ""),
            ENT_QUOTES,
            "UTF-8"
        );
    }
}

// ---------------------------------------------------------
// Validate logged-in user
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if ($userId === false || $userId === null) {
    http_response_code(403);
    exit(e(assessmentText(
        "Invalid user session. Please log in again.",
        "ব্যবহারকারীর সেশন সঠিক নয়। অনুগ্রহ করে আবার লগইন করুন।"
    )));
}

$userId = (int)$userId;

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$homeUrl = "/SolarMan/index.php";
$dashboardUrl = "/SolarMan/user/user.php";
$profileUrl = "/SolarMan/user/profile.php";
$cartUrl = "/SolarMan/user/cart.php";
$logoutUrl = "/SolarMan/logout.php";

// ---------------------------------------------------------
// Calculate cart quantity
// ---------------------------------------------------------

$cartCount = 0;
$cart = $_SESSION["cart"] ?? [];

if (is_array($cart)) {
    foreach ($cart as $item) {

        $quantity = is_array($item)
            ? ($item["quantity"] ?? 1)
            : $item;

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

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["assessment_csrf"]) ||
    !is_string($_SESSION["assessment_csrf"])
) {
    $_SESSION["assessment_csrf"] = bin2hex(random_bytes(32));
}

// ---------------------------------------------------------
// Form values
// ---------------------------------------------------------

$errors = [];
$success = "";

$customerName = "";
$phone = "";
$address = "";
$requirements = "";
$preferredDate = "";

// ---------------------------------------------------------
// Handle assessment submission
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["assessment_csrf"], $token)
    ) {

        $errors[] = assessmentText(
            "Invalid request. Please refresh the page and try again.",
            "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

    } else {

        $customerNameInput = $_POST["customer_name"] ?? "";
        $phoneInput = $_POST["phone"] ?? "";
        $addressInput = $_POST["address"] ?? "";
        $requirementsInput = $_POST["system_requirements"] ?? "";
        $preferredDateInput = $_POST["preferred_date"] ?? "";

        $customerName = is_string($customerNameInput)
            ? trim($customerNameInput) : "";

        $phone = is_string($phoneInput)
            ? trim($phoneInput) : "";

        $address = is_string($addressInput)
            ? trim($addressInput) : "";

        $requirements = is_string($requirementsInput)
            ? trim($requirementsInput) : "";

        $preferredDate = is_string($preferredDateInput)
            ? trim($preferredDateInput) : "";

        // Required fields
        if (
            $customerName === "" ||
            $phone === "" ||
            $address === "" ||
            $requirements === ""
        ) {
            $errors[] = assessmentText(
                "Please fill in all required fields.",
                "অনুগ্রহ করে সকল আবশ্যিক ঘর পূরণ করুন।"
            );
        }

        // Customer name validation
        if (assessmentLength($customerName) > 150) {
            $errors[] = assessmentText(
                "Customer name cannot exceed 150 characters.",
                "গ্রাহকের নাম ১৫০ অক্ষরের বেশি হতে পারবে না।"
            );
        }

        // Phone validation
        if (
            strlen($phone) < 7 ||
            strlen($phone) > 20 ||
            !preg_match('/^[0-9+\-\s().]+$/', $phone)
        ) {
            $errors[] = assessmentText(
                "Please enter a valid phone number.",
                "অনুগ্রহ করে একটি সঠিক ফোন নম্বর লিখুন।"
            );
        }

        // Address validation
        if (assessmentLength($address) > 2000) {
            $errors[] = assessmentText(
                "Installation address cannot exceed 2000 characters.",
                "ইনস্টলেশনের ঠিকানা ২০০০ অক্ষরের বেশি হতে পারবে না।"
            );
        }

        // Requirements validation
        if (assessmentLength($requirements) > 5000) {
            $errors[] = assessmentText(
                "System requirements cannot exceed 5000 characters.",
                "সিস্টেমের চাহিদা ৫০০০ অক্ষরের বেশি হতে পারবে না।"
            );
        }

        // Preferred date validation
        if ($preferredDate !== "") {

            $date = DateTime::createFromFormat(
                "!Y-m-d",
                $preferredDate
            );

            $dateErrors = DateTime::getLastErrors();

            if (
                !$date ||
                ($dateErrors !== false &&
                    (
                        $dateErrors["warning_count"] > 0 ||
                        $dateErrors["error_count"] > 0
                    )
                ) ||
                $date->format("Y-m-d") !== $preferredDate
            ) {

                $errors[] = assessmentText(
                    "Please select a valid preferred date.",
                    "অনুগ্রহ করে একটি সঠিক পছন্দের তারিখ নির্বাচন করুন।"
                );

            } elseif ($preferredDate < date("Y-m-d")) {

                $errors[] = assessmentText(
                    "Preferred assessment date cannot be in the past.",
                    "পছন্দের অ্যাসেসমেন্টের তারিখ অতীতের হতে পারবে না।"
                );
            }
        }

        // -------------------------------------------------
        // Insert assessment request
        // -------------------------------------------------

        if (!$errors) {

            try {

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    INSERT INTO assessment_requests
                    (
                        user_id,
                        customer_name,
                        phone,
                        address,
                        system_requirements,
                        preferred_date
                    )
                    VALUES (?, ?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $userId,
                    $customerName,
                    $phone,
                    $address,
                    $requirements,
                    $preferredDate !== "" ? $preferredDate : null
                ]);

                $pdo->commit();

                $success = assessmentText(
                    "Your assessment request has been submitted successfully!",
                    "আপনার অ্যাসেসমেন্টের অনুরোধ সফলভাবে জমা হয়েছে!"
                );

                // Clear values after successful submission
                $customerName = "";
                $phone = "";
                $address = "";
                $requirements = "";
                $preferredDate = "";

                // Rotate CSRF token after successful submission
                $_SESSION["assessment_csrf"] = bin2hex(random_bytes(32));

            } catch (PDOException $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Assessment submission database error: " .
                    $exception->getMessage()
                );

                $errors[] = assessmentText(
                    "Unable to submit your request. Please try again.",
                    "আপনার অনুরোধ জমা দেওয়া সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Assessment submission error: " .
                    $exception->getMessage()
                );

                $errors[] = assessmentText(
                    "An unexpected error occurred. Please try again.",
                    "একটি অপ্রত্যাশিত সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title><?= e(assessmentText(
        "Technician Assessment Request | SolarMan",
        "টেকনিশিয়ান অ্যাসেসমেন্ট অনুরোধ | SolarMan"
    )) ?></title>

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
        }

        /* -------------------------------------------------
           STANDARD CUSTOMER HEADER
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
            flex-wrap: wrap;
            gap: 18px;
        }

        .header-right a {
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
            font-size: 14px;
            white-space: nowrap;
            transition: color 0.2s;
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
            color: #ffffff;
            font-size: 11px;
            border-radius: 20px;
            text-align: center;
        }

        /* -------------------------------------------------
           STANDARD SLIDING LANGUAGE SWITCHER
        ------------------------------------------------- */

        .header-language {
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
            margin-top: 12px;
        }

        .header-language a {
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

        .header-language a:hover {
            text-decoration: none;
        }

        .header-language a.active {
            color: #ffffff;
        }

        .header-language::before {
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

        .header-language.english::before {
            transform: translateX(100%);
        }

        /* -------------------------------------------------
           FORM
        ------------------------------------------------- */

        .form-container {
            max-width: 750px;
            margin: 0 auto;
        }

        .form-box {
            background: white;
            padding: 30px;
            border-radius: 12px;
            margin: 0 0 25px;
            box-shadow: 0 3px 12px #0000000d;
        }

        h1 {
            color: #176b43;
            text-align: center;
            margin: 0 0 10px;
            font-size: 25px;
        }

        .description {
            text-align: center;
            color: #64746a;
            margin: 0 0 25px;
            line-height: 1.6;
            font-size: 14px;
        }

        label {
            display: block;
            margin: 16px 0 7px;
            font-weight: bold;
            color: #24352c;
            font-size: 14px;
        }

        .required {
            color: #b42318;
        }

        input,
        textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccc;
            border-radius: 7px;
            font-size: 15px;
            font-family: Arial, sans-serif;
            background: white;
            color: #24352c;
        }

        textarea {
            resize: vertical;
            line-height: 1.5;
            min-height: 90px;
        }

        input:focus,
        textarea:focus {
            outline: none;
            border-color: #176b43;
            box-shadow: 0 0 0 2px #176b4320;
        }

        .submit-btn {
            width: 100%;
            margin-top: 24px;
            padding: 13px;
            border: none;
            border-radius: 7px;
            background: #176b43;
            color: white;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
            transition: background 0.2s;
        }

        .submit-btn:hover {
            background: #267447;
        }

        /* -------------------------------------------------
           NOTICES
        ------------------------------------------------- */

        .notice {
            padding: 12px 15px;
            border-radius: 8px;
            margin-bottom: 18px;
            line-height: 1.5;
            font-size: 14px;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
        }

        .error p {
            margin: 5px 0;
        }

        .required-note {
            color: #64746a;
            font-size: 13px;
            margin-top: 18px;
            line-height: 1.5;
        }

        /* -------------------------------------------------
           RESPONSIVE
        ------------------------------------------------- */

        @media (max-width: 1000px) {

            .topbar {
                flex-direction: column;
                justify-content: center;
                text-align: center;
            }

            .header-right {
                justify-content: center;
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

            .header-language {
                width: 150px;
                margin: 12px auto 0;
            }

            .form-box {
                padding: 20px;
            }

            h1 {
                font-size: 23px;
            }
        }

    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <!-- ASSESSMENT FORM -->

    <div class="form-container">

        <section class="form-box">



            <?php if ($success !== ""): ?>

                <div class="notice success" role="status">
                    <?= e($success) ?>
                </div>

            <?php endif; ?>

            <?php if ($errors): ?>

                <div class="notice error" role="alert">

                    <?php foreach ($errors as $error): ?>

                        <p><?= e($error) ?></p>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

            <form
                method="POST"
                action="<?= e(assessmentUrl($_SERVER["PHP_SELF"])) ?>"
                accept-charset="UTF-8"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION["assessment_csrf"]) ?>"
                >

                <label for="customer_name">
                    <?= e(assessmentText("Customer Name", "গ্রাহকের নাম")) ?>
                    <span class="required">*</span>
                </label>

                <input
                    type="text"
                    id="customer_name"
                    name="customer_name"
                    maxlength="150"
                    value="<?= e($customerName) ?>"
                    autocomplete="name"
                    required
                >

                <label for="phone">
                    <?= e(assessmentText("Phone Number", "ফোন নম্বর")) ?>
                    <span class="required">*</span>
                </label>

                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    maxlength="20"
                    value="<?= e($phone) ?>"
                    autocomplete="tel"
                    placeholder="<?= e(assessmentText(
                        "Example: 01XXXXXXXXX",
                        "উদাহরণ: 01XXXXXXXXX"
                    )) ?>"
                    required
                >

                <label for="address">
                    <?= e(assessmentText("Installation Address", "ইনস্টলেশনের ঠিকানা")) ?>
                    <span class="required">*</span>
                </label>

                <textarea
                    id="address"
                    name="address"
                    rows="3"
                    maxlength="2000"
                    autocomplete="street-address"
                    required
                ><?= e($address) ?></textarea>

                <label for="system_requirements">
                    <?= e(assessmentText(
                        "Solar System Requirements",
                        "সোলার সিস্টেমের চাহিদা"
                    )) ?>
                    <span class="required">*</span>
                </label>

                <textarea
                    id="system_requirements"
                    name="system_requirements"
                    rows="5"
                    maxlength="5000"
                    placeholder="<?= e(assessmentText(
                        "Example: I need a solar system for a 2-bedroom house. Please assess my electricity usage and recommend a suitable system.",
                        "উদাহরণ: আমার দুই বেডরুমের বাড়ির জন্য একটি সোলার সিস্টেম প্রয়োজন। অনুগ্রহ করে আমার বিদ্যুৎ ব্যবহারের পরিমাণ যাচাই করে উপযুক্ত সিস্টেমের পরামর্শ দিন।"
                    )) ?>"
                    required
                ><?= e($requirements) ?></textarea>

                <label for="preferred_date">
                    <?= e(assessmentText(
                        "Preferred Assessment Date (Optional)",
                        "পছন্দের অ্যাসেসমেন্টের তারিখ (ঐচ্ছিক)"
                    )) ?>
                </label>

                <input
                    type="date"
                    id="preferred_date"
                    name="preferred_date"
                    min="<?= e(date("Y-m-d")) ?>"
                    value="<?= e($preferredDate) ?>"
                >

                <p class="required-note">
                    <?= e(assessmentText(
                        "Fields marked with",
                        "চিহ্নিত ঘরগুলো"
                    )) ?>
                    <span class="required">*</span>
                    <?= e(assessmentText(
                        "are required. Please provide accurate contact information so our technician can reach you.",
                        "আবশ্যিক। অনুগ্রহ করে সঠিক যোগাযোগের তথ্য দিন, যাতে আমাদের টেকনিশিয়ান আপনার সঙ্গে যোগাযোগ করতে পারেন।"
                    )) ?>
                </p>

                <button type="submit" class="submit-btn">
                    <?= e(assessmentText(
                        "Submit Assessment Request",
                        "অ্যাসেসমেন্টের অনুরোধ জমা দিন"
                    )) ?>
                </button>

            </form>

        </section>

    </div>

</div>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
