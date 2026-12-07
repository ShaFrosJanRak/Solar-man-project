<?php
declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function complaintFormText(string $key, string $english, string $bangla): string
{
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Validate customer session
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if ($userId === false || $userId === null) {
    http_response_code(403);
    exit(complaintFormText(
        "invalid_session",
        "Invalid user session.",
        "ব্যবহারকারীর সেশন সঠিক নয়।"
    ));
}

$userId = (int)$userId;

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

// Unicode-safe character length
function complaintLength(string $value): int
{
    if (function_exists("mb_strlen")) {
        return mb_strlen($value, "UTF-8");
    }

    $count = preg_match_all('/./us', $value, $matches);

    return $count !== false ? $count : strlen($value);
}

// ---------------------------------------------------------
// Navigation
// ---------------------------------------------------------

$languageQuery = "?lang=" . rawurlencode($lang);

$homeUrl = "/SolarMan/index.php" . $languageQuery;
$dashboardUrl = "/SolarMan/user/user.php" . $languageQuery;
$cartUrl = "/SolarMan/user/cart.php" . $languageQuery;
$profileUrl = "/SolarMan/user/profile.php" . $languageQuery;
$logoutUrl = "/SolarMan/logout.php" . $languageQuery;

$submitComplaintUrl = "/SolarMan/user/submit_complaint.php" . $languageQuery;

$htmlLang = $lang === "en" ? "en" : "bn";

// ---------------------------------------------------------
// Cart quantity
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

        if (
            $quantity !== false &&
            $quantity !== null &&
            $quantity > 0
        ) {
            $cartCount += $quantity;
        }
    }
}

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["complaint_csrf"]) ||
    !is_string($_SESSION["complaint_csrf"])
) {
    $_SESSION["complaint_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["complaint_csrf"];

// ---------------------------------------------------------
// Form variables
// ---------------------------------------------------------

$errors = [];
$success = "";

$installationId = "";
$subject = "";
$message = "";

$installations = [];
$installationLoadError = false;

// ---------------------------------------------------------
// Load eligible customer installations
// ---------------------------------------------------------

try {

    $installationStmt = $pdo->prepare("
        SELECT
            i.id,
            i.order_id,
            i.technician_id,
            i.status
        FROM installations i
        INNER JOIN orders o
            ON o.id = i.order_id
        WHERE o.user_id = ?
          AND i.technician_id IS NOT NULL
        ORDER BY i.id DESC
    ");

    $installationStmt->execute([$userId]);

    $installations = $installationStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {

    error_log(
        "SolarMan Complaint Installation Error: " .
        $exception->getMessage()
    );

    $installationLoadError = true;
}

// ---------------------------------------------------------
// Handle complaint submission
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $installationId = (
        isset($_POST["installation_id"]) &&
        is_string($_POST["installation_id"])
    )
        ? trim($_POST["installation_id"])
        : "";

    $subject = (
        isset($_POST["subject"]) &&
        is_string($_POST["subject"])
    )
        ? trim($_POST["subject"])
        : "";

    $message = (
        isset($_POST["complaint_message"]) &&
        is_string($_POST["complaint_message"])
    )
        ? trim($_POST["complaint_message"])
        : "";

    $submittedToken = $_POST["csrf_token"] ?? "";

    // -----------------------------------------------------
    // Validate CSRF token
    // -----------------------------------------------------

    $validCsrf = (
        is_string($submittedToken) &&
        hash_equals($csrfToken, $submittedToken)
    );

    if (!$validCsrf) {

        $errors[] = complaintFormText(
            "invalid_request",
            "Invalid request. Please refresh the page and try again.",
            "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

    } else {

        // -------------------------------------------------
        // Validate installation ID
        // -------------------------------------------------

        $validatedInstallationId = filter_var(
            $installationId,
            FILTER_VALIDATE_INT,
            ["options" => ["min_range" => 1]]
        );

        if (
            $installationId === "" ||
            $validatedInstallationId === false
        ) {

            $errors[] = complaintFormText(
                "select_valid_installation",
                "Please select a valid installation.",
                "অনুগ্রহ করে একটি সঠিক ইনস্টলেশন নির্বাচন করুন।"
            );

        }

        // -------------------------------------------------
        // Validate subject
        // -------------------------------------------------

        if ($subject === "") {

            $errors[] = complaintFormText(
                "enter_complaint_subject",
                "Please enter a complaint subject.",
                "অনুগ্রহ করে অভিযোগের বিষয় লিখুন।"
            );

        } elseif (complaintLength($subject) > 255) {

            $errors[] = complaintFormText(
                "subject_limit",
                "Complaint subject cannot exceed 255 characters.",
                "অভিযোগের বিষয় ২৫৫ অক্ষরের বেশি হতে পারবে না।"
            );

        }

        // -------------------------------------------------
        // Validate complaint message
        // -------------------------------------------------

        if ($message === "") {

            $errors[] = complaintFormText(
                "describe_complaint",
                "Please describe your complaint.",
                "অনুগ্রহ করে আপনার অভিযোগের বিবরণ লিখুন।"
            );

        } elseif (complaintLength($message) > 10000) {

            $errors[] = complaintFormText(
                "message_limit",
                "Complaint message cannot exceed 10,000 characters.",
                "অভিযোগের বিবরণ ১০,০০০ অক্ষরের বেশি হতে পারবে না।"
            );

        }

        // -------------------------------------------------
        // Verify installation loading
        // -------------------------------------------------

        if ($installationLoadError) {

            $errors[] = complaintFormText(
                "installation_verification_error",
                "Your installations could not be verified. Please try again later.",
                "আপনার ইনস্টলেশন যাচাই করা যায়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
            );

        }

        // -------------------------------------------------
        // Insert complaint
        // -------------------------------------------------

        if (empty($errors)) {

            try {

                $pdo->beginTransaction();

                // Lock and verify the installation and its order.
                // This prevents submitting complaints for another customer.

                $verifyStmt = $pdo->prepare("
                    SELECT
                        i.id,
                        i.technician_id
                    FROM installations i
                    INNER JOIN orders o
                        ON o.id = i.order_id
                    WHERE i.id = ?
                      AND o.user_id = ?
                      AND i.technician_id IS NOT NULL
                    LIMIT 1
                    FOR UPDATE
                ");

                $verifyStmt->execute([
                    (int)$validatedInstallationId,
                    $userId
                ]);

                $selectedInstallation = $verifyStmt->fetch(
                    PDO::FETCH_ASSOC
                );

                if (!$selectedInstallation) {

                    $pdo->rollBack();

                    $errors[] = complaintFormText(
                        "installation_not_available",
                        "The selected installation does not belong to your account or does not have an assigned technician.",
                        "নির্বাচিত ইনস্টলেশনটি আপনার অ্যাকাউন্টের অন্তর্ভুক্ত নয় অথবা এতে কোনো টেকনিশিয়ান নির্ধারিত নেই।"
                    );

                } else {

                    // Insert complaint using the assigned technician.

                    $insertStmt = $pdo->prepare("
                        INSERT INTO complaints (
                            user_id,
                            technician_id,
                            installation_id,
                            subject,
                            complaint_message
                        )
                        VALUES (?, ?, ?, ?, ?)
                    ");

                    $insertStmt->execute([
                        $userId,
                        (int)$selectedInstallation["technician_id"],
                        (int)$selectedInstallation["id"],
                        $subject,
                        $message
                    ]);

                    $pdo->commit();

                    // Rotate CSRF token after successful submission.

                    $_SESSION["complaint_csrf"] = bin2hex(random_bytes(32));

                    header(
                        "Location: " . $submitComplaintUrl . "&submitted=1",
                        true,
                        303
                    );

                    exit;
                }

            } catch (PDOException $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "SolarMan Complaint Submission Error: " .
                    $exception->getMessage()
                );

                $errors[] = complaintFormText(
                    "complaint_submission_failed",
                    "Complaint submission failed. Please try again later.",
                    "অভিযোগ জমা দেওয়া যায়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
                );

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "SolarMan Complaint Error: " .
                    $exception->getMessage()
                );

                $errors[] = complaintFormText(
                    "unexpected_error",
                    "An unexpected error occurred. Please try again.",
                    "একটি অনাকাঙ্ক্ষিত সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );
            }
        }

        // -------------------------------------------------
        // Rotate token after every valid-CSRF POST attempt
        // -------------------------------------------------

        $_SESSION["complaint_csrf"] = bin2hex(random_bytes(32));
    }

    $csrfToken = $_SESSION["complaint_csrf"];
}

// ---------------------------------------------------------
// Success message
// ---------------------------------------------------------

if (
    isset($_GET["submitted"]) &&
    is_string($_GET["submitted"]) &&
    $_GET["submitted"] === "1"
) {
    $success = complaintFormText(
        "complaint_submitted_success",
        "Your complaint has been submitted successfully. The administrator will review it.",
        "আপনার অভিযোগ সফলভাবে জমা হয়েছে। অ্যাডমিন আপনার অভিযোগটি পর্যালোচনা করবেন।"
    );
}

?>

<!DOCTYPE html>
<html lang="<?= e($htmlLang) ?>">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(complaintFormText(
            "submit_complaint_title",
            "Submit Technician Complaint | SolarMan",
            "টেকনিশিয়ানের বিরুদ্ধে অভিযোগ জমা দিন | SolarMan"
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
        }

        /* CUSTOMER HEADER */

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
            color: #ffffff;
            font-size: 11px;
            border-radius: 20px;
            text-align: center;
        }

        /* LANGUAGE SWITCHER */

        .language-switcher {
            position: relative;
            display: inline-flex;
            align-items: center;
            width: 150px;
            height: 40px;
            padding: 4px;
            margin: 0;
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

        /* PAGE CONTENT */

        .form-card {
            max-width: 850px;
            margin: auto;
            background: #ffffff;
            padding: 30px;
            border: 1px solid #e1e9e3;
            border-radius: 10px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        h1 {
            color: #176b43;
            margin-top: 0;
            margin-bottom: 8px;
            font-size: 27px;
        }

        .description {
            color: #64746b;
            margin-bottom: 25px;
            font-size: 14px;
        }

        /* FORM ELEMENTS */

        .form-group {
            margin-bottom: 20px;
        }

        label {
            display: block;
            font-weight: bold;
            margin-bottom: 8px;
            color: #304638;
            font-size: 14px;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #cbd8ce;
            border-radius: 7px;
            font-size: 14px;
            font-family: Arial, sans-serif;
            color: #24352c;
            background: #ffffff;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: 2px solid #bbdcca;
            border-color: #176b43;
        }

        textarea {
            min-height: 160px;
            resize: vertical;
        }

        .note {
            font-size: 13px;
            color: #64746b;
            margin-top: 8px;
            margin-bottom: 0;
        }

        /* SUBMIT BUTTON */

        .submit-btn {
            background: #176b43;
            color: #ffffff;
            border: none;
            padding: 13px 22px;
            border-radius: 7px;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
        }

        .submit-btn:hover {
            background: #267447;
        }

        .submit-btn:disabled {
            background: #999999;
            cursor: not-allowed;
        }

        /* MESSAGES */

        .message {
            padding: 13px 15px;
            border-radius: 7px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
            border: 1px solid #b8ddc2;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
            border: 1px solid #f2c4c4;
        }

        .empty {
            background: #fff8e6;
            color: #805b12;
            border: 1px solid #f0dfad;
            padding: 17px;
            border-radius: 8px;
        }

        .empty p {
            margin-bottom: 0;
        }

        /* FOOTER */

        footer {
            text-align: center;
            padding: 25px 10px;
            color: #64746b;
            font-size: 13px;
            margin-top: 25px;
        }

        /* RESPONSIVE */

        @media (max-width: 700px) {

            body {
                padding: 15px;
            }

            .topbar {
                justify-content: center;
                text-align: center;
            }

            .header-right {
                justify-content: center;
                gap: 14px;
            }

            .header-right a {
                font-size: 13px;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            .language-switcher {
                width: 150px;
                margin: 0;
            }

            .form-card {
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

    <main class="form-card">



        <?php if ($success !== ""): ?>

            <div class="message success" role="status">
                <?= e($success) ?>
            </div>

        <?php endif; ?>

        <?php if (!empty($errors)): ?>

            <div class="message error" role="alert">

                <?php foreach ($errors as $error): ?>

                    <div>&bull; <?= e($error) ?></div>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

        <?php if ($installationLoadError): ?>

            <div class="message error">
                <?= e(complaintFormText(
                    "installations_load_error",
                    "Your installations could not be loaded. Please try again later.",
                    "আপনার ইনস্টলেশনগুলো লোড করা যায়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
                )) ?>
            </div>

        <?php elseif (empty($installations)): ?>

            <div class="empty">

                <strong>
                    <?= e(complaintFormText(
                        "no_eligible_installation",
                        "No eligible installation found.",
                        "কোনো উপযুক্ত ইনস্টলেশন পাওয়া যায়নি।"
                    )) ?>
                </strong>

                <p>
                    <?= e(complaintFormText(
                        "no_eligible_installation_description",
                        "You can submit a complaint after a technician has been assigned to an installation linked to one of your orders.",
                        "আপনার কোনো অর্ডারের সঙ্গে যুক্ত ইনস্টলেশনে টেকনিশিয়ান নির্ধারণ করা হলে আপনি অভিযোগ জমা দিতে পারবেন।"
                    )) ?>
                </p>

            </div>

        <?php else: ?>

            <form
                method="POST"
                action="<?= e($submitComplaintUrl) ?>"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <div class="form-group">

                    <label for="installation_id">
                        <?= e(complaintFormText(
                            "select_installation",
                            "Select Installation",
                            "ইনস্টলেশন নির্বাচন করুন"
                        )) ?>
                    </label>

                    <select
                        name="installation_id"
                        id="installation_id"
                        required
                    >

                        <option value="">
                            <?= e(complaintFormText(
                                "select_your_installation",
                                "Select your installation",
                                "আপনার ইনস্টলেশন নির্বাচন করুন"
                            )) ?>
                        </option>

                        <?php foreach ($installations as $installation): ?>

                            <option
                                value="<?= (int)$installation["id"] ?>"
                                <?= (
                                    $installationId !== "" &&
                                    (int)$installationId === (int)$installation["id"]
                                ) ? "selected" : "" ?>
                            >
                                <?= e(complaintFormText(
                                    "installation_number",
                                    "Installation #",
                                    "ইনস্টলেশন #"
                                )) ?>
                                <?= (int)$installation["id"] ?>

                                —
                                <?= e(complaintFormText(
                                    "order_number",
                                    "Order #",
                                    "অর্ডার #"
                                )) ?>
                                <?= (int)$installation["order_id"] ?>

                                —
                                <?= e(complaintFormText(
                                    "technician_number",
                                    "Technician #",
                                    "টেকনিশিয়ান #"
                                )) ?>
                                <?= (int)$installation["technician_id"] ?>

                                —
                                <?= e($installation["status"]) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <p class="note">
                        <?= e(complaintFormText(
                            "installation_selection_note",
                            "Only installations belonging to your account with an assigned technician are displayed.",
                            "শুধুমাত্র আপনার অ্যাকাউন্টের অন্তর্ভুক্ত এবং টেকনিশিয়ান নির্ধারিত ইনস্টলেশনগুলো এখানে দেখানো হচ্ছে।"
                        )) ?>
                    </p>

                </div>

                <div class="form-group">

                    <label for="subject">
                        <?= e(complaintFormText(
                            "complaint_subject",
                            "Complaint Subject",
                            "অভিযোগের বিষয়"
                        )) ?>
                    </label>

                    <input
                        type="text"
                        id="subject"
                        name="subject"
                        maxlength="255"
                        placeholder="<?= e(complaintFormText(
                            "subject_placeholder",
                            "Enter your complaint subject",
                            "আপনার অভিযোগের বিষয় লিখুন"
                        )) ?>"
                        value="<?= e($subject) ?>"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="complaint_message">
                        <?= e(complaintFormText(
                            "complaint_details",
                            "Complaint Details",
                            "অভিযোগের বিস্তারিত"
                        )) ?>
                    </label>

                    <textarea
                        id="complaint_message"
                        name="complaint_message"
                        maxlength="10000"
                        placeholder="<?= e(complaintFormText(
                            "complaint_placeholder",
                            "Describe your experience or issue with the technician...",
                            "টেকনিশিয়ানের সঙ্গে আপনার অভিজ্ঞতা বা সমস্যার বিস্তারিত লিখুন..."
                        )) ?>"
                        required
                    ><?= e($message) ?></textarea>

                </div>

                <button
                    type="submit"
                    class="submit-btn"
                >
                    <?= e(complaintFormText(
                        "submit_complaint",
                        "Submit Complaint",
                        "অভিযোগ জমা দিন"
                    )) ?>
                </button>

            </form>

        <?php endif; ?>

    </main>

</div>

<footer>
    &copy; <?= date("Y") ?> SolarMan.
    <?= e(complaintFormText(
        "solar_system_footer",
        "Solar Plant Installation and Management System.",
        "সোলার প্ল্যান্ট ইনস্টলেশন ও ব্যবস্থাপনা সিস্টেম।"
    )) ?>
</footer>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>