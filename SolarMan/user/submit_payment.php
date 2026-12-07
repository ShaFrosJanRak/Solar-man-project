<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/notifications.php";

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
    exit(languageText(
        "Invalid user session.",
        "ব্যবহারকারীর সেশন সঠিক নয়।"
    ));
}

$userId = (int)$userId;

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function paymentText(
    string $key,
    string $english,
    string $bangla
): string {
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Translate payment errors
// ---------------------------------------------------------

function paymentErrorText(string $message): string
{
    $translations = [
        "Invalid security token. Please refresh the page and try again." =>
            "নিরাপত্তা টোকেন সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।",

        "Please select a valid order." =>
            "অনুগ্রহ করে একটি সঠিক অর্ডার নির্বাচন করুন।",

        "Please enter a valid sender mobile number." =>
            "অনুগ্রহ করে একটি সঠিক প্রেরকের মোবাইল নম্বর লিখুন।",

        "Please enter a valid sender account or bank name." =>
            "অনুগ্রহ করে সঠিক প্রেরকের নম্বর অথবা ব্যাংক/অ্যাকাউন্টের নাম লিখুন।",

        "Please enter a valid Transaction ID." =>
            "অনুগ্রহ করে একটি সঠিক ট্রানজেকশন আইডি লিখুন।",

        "Order not found or you do not have permission to access it." =>
            "অর্ডারটি পাওয়া যায়নি অথবা এটি দেখার অনুমতি আপনার নেই।",

        "This order does not support mobile payment." =>
            "এই অর্ডারের জন্য মোবাইল পেমেন্ট সুবিধা নেই।",

        "This order has been rejected and cannot receive payment." =>
            "এই অর্ডারটি বাতিল করা হয়েছে এবং এতে পেমেন্ট জমা দেওয়া যাবে না।",

        "This order is not eligible for payment submission." =>
            "এই অর্ডারে পেমেন্ট তথ্য জমা দেওয়া যাবে না।",

        "This payment method is not currently enabled for manual payments. Please contact the administrator." =>
            "এই পেমেন্ট পদ্ধতিটি বর্তমানে ম্যানুয়াল পেমেন্টের জন্য চালু নেই। অনুগ্রহ করে অ্যাডমিনের সাথে যোগাযোগ করুন।",

        "The order amount is invalid. Please contact the administrator." =>
            "অর্ডারের টাকার পরিমাণ সঠিক নয়। অনুগ্রহ করে অ্যাডমিনের সাথে যোগাযোগ করুন।",

        "Payment information has already been submitted for this order. Please wait for admin verification." =>
            "এই অর্ডারের পেমেন্ট তথ্য ইতোমধ্যে জমা দেওয়া হয়েছে। অ্যাডমিনের যাচাইয়ের জন্য অপেক্ষা করুন।",

        "This Transaction ID has already been submitted. Please check your TrxID." =>
            "এই ট্রানজেকশন আইডি ইতোমধ্যে জমা দেওয়া হয়েছে। অনুগ্রহ করে আপনার TrxID যাচাই করুন।",

        "A database error occurred. Please try again." =>
            "ডেটাবেজে সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।",

        "Unable to submit payment information. Please try again." =>
            "পেমেন্ট তথ্য জমা দেওয়া সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।",

        "Unable to load your eligible orders. Please try again later." =>
            "আপনার যোগ্য অর্ডারগুলো লোড করা সম্ভব হয়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।",

        "Unable to load the selected order. Please try again." =>
            "নির্বাচিত অর্ডারটি লোড করা সম্ভব হয়নি। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
    ];

    if (isset($translations[$message])) {
        return languageText($message, $translations[$message]);
    }

    return $message;
}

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

function paymentPositiveId($value): int
{
    if (!is_string($value) && !is_int($value)) {
        return 0;
    }

    $value = (string)$value;

    if ($value === "" || !ctype_digit($value)) {
        return 0;
    }

    $validated = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ["options" => ["min_range" => 1]]
    );

    return $validated === false ? 0 : (int)$validated;
}

function paymentMoney($value): string
{
    if (!is_numeric($value)) {
        return "0.00";
    }

    $amount = (float)$value;

    if (!is_finite($amount) || $amount < 0) {
        return "0.00";
    }

    return number_format($amount, 2, ".", "");
}

/**
 * Supported manual payment methods only.
 *
 * Card and gateway methods are deliberately excluded.
 */
function paymentAllowedMethods(): array
{
    return [
        "bKash",
        "Nagad",
        "Rocket",
        "upay",
        "Bank Transfer"
    ];
}

/**
 * Map customer-facing payment names to settings codes.
 */
function paymentMethodCode(string $method): string
{
    return match ($method) {
        "bKash" => "bkash",
        "Nagad" => "nagad",
        "Rocket" => "rocket",
        "upay" => "upay",
        "Bank Transfer" => "bank_transfer",
        default => ""
    };
}

/**
 * Validate a sender mobile number or bank/account name.
 *
 * Uses Unicode character length so Bangla names are
 * validated correctly instead of counting UTF-8 bytes.
 */
function paymentValidSender(string $sender): bool
{
    if (preg_match('//u', $sender) !== 1) {
        return false;
    }

    $length = function_exists('mb_strlen')
        ? mb_strlen($sender, 'UTF-8')
        : preg_match_all('/./us', $sender);

    if ($length === false || $length < 3 || $length > 120) {
        return false;
    }

    if (preg_match('/[\x00-\x1F\x7F]/', $sender)) {
        return false;
    }

    return preg_match('/[\p{L}\p{N}]/u', $sender) === 1;
}

// ---------------------------------------------------------
// Navigation
// ---------------------------------------------------------

$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$dashboardUrl = "/SolarMan/user/user.php?lang=" . rawurlencode($lang);
$cartUrl = "/SolarMan/user/cart.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/user/profile.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);

$ordersUrl = "/SolarMan/user/my_orders.php?lang=" . rawurlencode($lang);

$exploreUrl = "/SolarMan/view_products.php?lang=" . rawurlencode($lang);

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

        if ($quantity !== false && $quantity > 0) {
            $cartCount += $quantity;
        }
    }
}

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["payment_submit_csrf"]) ||
    !is_string($_SESSION["payment_submit_csrf"])
) {
    $_SESSION["payment_submit_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["payment_submit_csrf"];

// ---------------------------------------------------------
// Page variables
// ---------------------------------------------------------

$success = "";
$error = "";

$alreadySubmitted = false;
$submittedStatus = "";

$selectedOrderId = paymentPositiveId($_GET["order_id"] ?? null);

$senderNumber = "";
$transactionId = "";

$orders = [];
$selectedOrder = null;
$selectedPaymentSettings = null;

$orderLoadError = false;

// ---------------------------------------------------------
// Success message after redirect
// ---------------------------------------------------------

if (
    isset($_GET["success"]) &&
    is_string($_GET["success"]) &&
    $_GET["success"] === "1"
) {
    $success = paymentText(
        "payment_submission_success",
        "Your payment information has been submitted successfully. It is waiting for admin verification.",
        "আপনার পেমেন্ট তথ্য সফলভাবে জমা হয়েছে। এটি অ্যাডমিনের যাচাইয়ের অপেক্ষায় রয়েছে।"
    );
}

// ---------------------------------------------------------
// Handle payment submission
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postedOrderId = $_POST["order_id"] ?? "";
    $postedToken = $_POST["csrf_token"] ?? "";

    $orderId = paymentPositiveId($postedOrderId);

    $senderNumber = (
        isset($_POST["sender_number"]) &&
        is_string($_POST["sender_number"])
    )
        ? trim($_POST["sender_number"])
        : "";

    $transactionId = (
        isset($_POST["transaction_id"]) &&
        is_string($_POST["transaction_id"])
    )
        ? trim($_POST["transaction_id"])
        : "";

    $selectedOrderId = $orderId;

    // -----------------------------------------------------
    // Validate CSRF
    // -----------------------------------------------------

    if (
        !is_string($postedToken) ||
        !hash_equals($csrfToken, $postedToken)
    ) {
        $error = paymentErrorText(
            "Invalid security token. Please refresh the page and try again."
        );
    } else {
        // -------------------------------------------------
        // Validate submitted values
        // -------------------------------------------------

        if ($orderId <= 0) {
            $error = paymentErrorText(
                "Please select a valid order."
            );
        } elseif (!paymentValidSender($senderNumber)) {
            $error = paymentErrorText(
                "Please enter a valid sender account or bank name."
            );
        } elseif (
            strlen($transactionId) < 4 ||
            strlen($transactionId) > 100 ||
            preg_match('/[\x00-\x1F\x7F]/', $transactionId)
        ) {
            $error = paymentErrorText(
                "Please enter a valid Transaction ID."
            );
        } else {
            // -------------------------------------------------
            // Verify order and insert payment submission
            // -------------------------------------------------

            try {
                $pdo->beginTransaction();

                // Lock the customer's order first.
                // This follows the order-first locking convention
                // used by the SolarMan payment workflow.

                $stmt = $pdo->prepare("
                    SELECT
                        id,
                        user_id,
                        status,
                        payment_method,
                        payment_status,
                        total_price
                    FROM orders
                    WHERE id = ?
                      AND user_id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute([
                    $orderId,
                    $userId
                ]);

                $order = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$order) {
                    throw new RuntimeException(
                        "Order not found or you do not have permission to access it."
                    );
                }

                // Only supported manual payment methods.

                $allowedMethods = paymentAllowedMethods();

                $paymentMethod = (string)$order["payment_method"];

                if (!in_array($paymentMethod, $allowedMethods, true)) {
                    throw new RuntimeException(
                        "This order does not support mobile payment."
                    );
                }

                // Rejected orders must never accept payment submissions.

                if ((string)$order["status"] === "Rejected") {
                    throw new RuntimeException(
                        "This order has been rejected and cannot receive payment."
                    );
                }

                // Only Pending payment orders can receive submissions.

                if ((string)$order["payment_status"] !== "Pending") {
                    throw new RuntimeException(
                        "This order is not eligible for payment submission."
                    );
                }

                // -------------------------------------------------
                // Verify current manual payment configuration
                // -------------------------------------------------

                $methodCode = paymentMethodCode($paymentMethod);

                if ($methodCode === "") {
                    throw new RuntimeException(
                        "This order does not support mobile payment."
                    );
                }

                $methodStmt = $pdo->prepare("
                    SELECT
                        method_code,
                        enabled,
                        mode
                    FROM payment_method_settings
                    WHERE method_code = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $methodStmt->execute([$methodCode]);

                $methodSettings = $methodStmt->fetch(PDO::FETCH_ASSOC);

                // bKash, Nagad, Rocket and upay are always accepted;
                // only Bank Transfer depends on the admin settings.
                $isAlwaysAvailableWallet = in_array(
                    $methodCode,
                    ["bkash", "nagad", "rocket", "upay"],
                    true
                );

                if (
                    !$isAlwaysAvailableWallet &&
                    (
                        !$methodSettings ||
                        (int)$methodSettings["enabled"] !== 1 ||
                        (string)$methodSettings["mode"] !== "manual"
                    )
                ) {
                    throw new RuntimeException(
                        "This payment method is not currently enabled for manual payments. Please contact the administrator."
                    );
                }

                // -------------------------------------------------
                // Validate the database amount
                // -------------------------------------------------

                $amount = (float)$order["total_price"];

                if (
                    !is_finite($amount) ||
                    $amount <= 0
                ) {
                    throw new RuntimeException(
                        "The order amount is invalid. Please contact the administrator."
                    );
                }

                // -------------------------------------------------
                // Prevent another Pending or Approved submission
                // -------------------------------------------------

                $check = $pdo->prepare("
                    SELECT id
                    FROM payment_submissions
                    WHERE order_id = ?
                      AND user_id = ?
                      AND payment_status IN ('Pending', 'Approved')
                    LIMIT 1
                    FOR UPDATE
                ");

                $check->execute([
                    $orderId,
                    $userId
                ]);

                if ($check->fetchColumn()) {
                    throw new RuntimeException(
                        "Payment information has already been submitted for this order. Please wait for admin verification."
                    );
                }

                // -------------------------------------------------
                // Insert explicitly as a Manual payment submission
                // -------------------------------------------------

                $insert = $pdo->prepare("
                    INSERT INTO payment_submissions (
                        order_id,
                        user_id,
                        payment_method,
                        sender_number,
                        transaction_id,
                        amount,
                        payment_status,
                        payment_source
                    )
                    VALUES (?, ?, ?, ?, ?, ?, 'Pending', 'Manual')
                ");

                $insert->execute([
                    $orderId,
                    $userId,
                    $paymentMethod,
                    $senderNumber,
                    $transactionId,
                    paymentMoney($amount)
                ]);

                // -------------------------------------------------
                // Notifications
                // -------------------------------------------------

                solarmanNotifyAdmins(
                    $pdo,
                    "manual_payment_submitted",
                    "Manual payment submitted",
                    "A customer submitted a " . $paymentMethod .
                    " transfer for order #" . $orderId .
                    ". Please verify the actual transfer before marking the order Paid.",
                    "/SolarMan/admin/payment_verification.php"
                );

                solarmanCreateNotification(
                    $pdo,
                    $userId,
                    "manual_payment_submitted",
                    "Payment information submitted",
                    "Your transfer information for order #" . $orderId .
                    " has been submitted. The order will remain unpaid until the transfer is verified.",
                    "/SolarMan/user/payment_history.php"
                );

                $pdo->commit();

                // Rotate CSRF token after successful submission.

                $_SESSION["payment_submit_csrf"] = bin2hex(
                    random_bytes(32)
                );

                header(
                    "Location: submit_payment.php?success=1&order_id=" .
                    $orderId .
                    "&lang=" . rawurlencode($lang),
                    true,
                    303
                );

                exit;

            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                // MySQL duplicate-key error.
                // Do not classify every integrity error as a duplicate.

                $mysqlErrorCode = $exception->errorInfo[1] ?? null;

                if ((int)$mysqlErrorCode === 1062) {
                    $error = paymentErrorText(
                        "This Transaction ID has already been submitted. Please check your TrxID."
                    );
                } else {
                    error_log(
                        "SolarMan Payment Submission Error: " .
                        $exception->getMessage()
                    );

                    $error = paymentErrorText(
                        "A database error occurred. Please try again."
                    );
                }

            } catch (RuntimeException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = paymentErrorText(
                    $exception->getMessage()
                );

            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "SolarMan Payment Submission Error: " .
                    $exception->getMessage()
                );

                $error = paymentErrorText(
                    "Unable to submit payment information. Please try again."
                );
            }
        }

        // Rotate token after every valid-CSRF POST attempt.

        $_SESSION["payment_submit_csrf"] = bin2hex(
            random_bytes(32)
        );
    }
}

// Refresh CSRF token variable.

$csrfToken = $_SESSION["payment_submit_csrf"];

// ---------------------------------------------------------
// Load eligible manual-payment orders
// ---------------------------------------------------------

try {
    $stmt = $pdo->prepare("
        SELECT
            o.id,
            o.payment_method,
            o.total_price,
            o.created_at
        FROM orders o
        WHERE o.user_id = ?
          AND o.status <> 'Rejected'
          AND o.payment_method IN (
              'bKash',
              'Nagad',
              'Rocket',
              'upay',
              'Bank Transfer'
          )
          AND o.payment_status = 'Pending'
          AND (
            o.payment_method IN ('bKash', 'Nagad', 'Rocket', 'upay')
            OR EXISTS (
              SELECT 1
              FROM payment_method_settings pms
              WHERE pms.method_code = CASE o.payment_method
                  WHEN 'bKash' THEN 'bkash'
                  WHEN 'Nagad' THEN 'nagad'
                  WHEN 'Rocket' THEN 'rocket'
                  WHEN 'upay' THEN 'upay'
                  WHEN 'Bank Transfer' THEN 'bank_transfer'
                  ELSE ''
              END
                AND pms.enabled = 1
                AND pms.mode = 'manual'
            )
          )
          AND NOT EXISTS (
              SELECT 1
              FROM payment_submissions ps
              WHERE ps.order_id = o.id
                AND ps.user_id = o.user_id
                AND ps.payment_status IN ('Pending', 'Approved')
          )
        ORDER BY o.id DESC
    ");

    $stmt->execute([$userId]);

    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log(
        "SolarMan Eligible Payment Orders Error: " .
        $exception->getMessage()
    );

    $orderLoadError = true;

    if ($error === "") {
        $error = paymentErrorText(
            "Unable to load your eligible orders. Please try again later."
        );
    }
}

// ---------------------------------------------------------
// Load selected order details
// ---------------------------------------------------------

if ($selectedOrderId > 0) {
    try {
        $stmt = $pdo->prepare("
            SELECT
                id,
                payment_method,
                total_price,
                payment_status,
                status
            FROM orders
            WHERE id = ?
              AND user_id = ?
              AND payment_method IN (
                  'bKash',
                  'Nagad',
                  'Rocket',
                  'upay',
                  'Bank Transfer'
              )
            LIMIT 1
        ");

        $stmt->execute([
            $selectedOrderId,
            $userId
        ]);

        $selectedOrder = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($selectedOrder) {
            $stmt = $pdo->prepare("
                SELECT payment_status
                FROM payment_submissions
                WHERE order_id = ?
                  AND user_id = ?
                  AND payment_status IN ('Pending', 'Approved')
                ORDER BY id DESC
                LIMIT 1
            ");

            $stmt->execute([
                $selectedOrderId,
                $userId
            ]);

            $submission = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($submission) {
                $alreadySubmitted = true;
                $submittedStatus = $submission["payment_status"];
            }
        }

    } catch (PDOException $exception) {
        error_log(
            "SolarMan Selected Payment Order Error: " .
            $exception->getMessage()
        );

        $selectedOrder = null;

        if ($error === "") {
            $error = paymentErrorText(
                "Unable to load the selected order. Please try again."
            );
        }
    }
}

// ---------------------------------------------------------
// Load selected manual payment destination
// ---------------------------------------------------------

if (
    $selectedOrder &&
    isset($selectedOrder["payment_method"])
) {
    $methodCode = paymentMethodCode(
        (string)$selectedOrder["payment_method"]
    );

    if ($methodCode !== "") {
        try {
            $settingsStmt = $pdo->prepare("
                SELECT
                    display_name,
                    merchant_account,
                    bank_name,
                    account_name,
                    branch_name,
                    account_number,
                    instructions
                FROM payment_method_settings
                WHERE method_code = ?
                  AND (
                      enabled = 1
                      OR method_code IN ('bkash', 'nagad', 'rocket', 'upay')
                  )
                  AND mode = 'manual'
                LIMIT 1
            ");

            $settingsStmt->execute([$methodCode]);

            $selectedPaymentSettings =
                $settingsStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        } catch (PDOException $exception) {
            error_log(
                "SolarMan Payment Destination Error: " .
                $exception->getMessage()
            );

            $selectedPaymentSettings = null;
        }
    }
}

// ---------------------------------------------------------
// Translate visible payment status
// ---------------------------------------------------------

function paymentStatusLabel(string $status): string
{
    return match ($status) {
        "Pending" => paymentText(
            "payment_status_pending",
            "Pending",
            "অপেক্ষমাণ"
        ),
        "Approved" => paymentText(
            "payment_status_approved",
            "Approved",
            "অনুমোদিত"
        ),
        "Rejected" => paymentText(
            "payment_status_rejected",
            "Rejected",
            "বাতিল"
        ),
        default => $status
    };
}

?>

<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(paymentText(
            "submit_payment_title",
            "Submit Payment | SolarMan",
            "পেমেন্ট জমা দিন | SolarMan"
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

        /* EXPLORE PRODUCTS */

        .explore-link {
            display: inline-block;
            margin: 0 0 20px;
            color: #176b43;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .explore-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        /* PAYMENT CARD */

        .payment-card {
            max-width: 750px;
            margin: 0 auto;
            background: #ffffff;
            padding: 30px;
            border: 1px solid #e1e9e3;
            border-radius: 10px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .header {
            text-align: center;
            margin-bottom: 25px;
        }

        .header h1 {
            color: #176b43;
            font-size: 27px;
            margin: 0 0 8px;
        }

        .header p {
            color: #64746b;
            font-size: 14px;
        }

        /* NOTICES */

        .notice {
            background: #fff8e1;
            color: #79551b;
            border-left: 4px solid #e5a72b;
            padding: 13px;
            margin-bottom: 20px;
            border-radius: 7px;
            font-size: 14px;
            line-height: 1.7;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
            padding: 13px;
            border: 1px solid #b8ddc2;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
            padding: 13px;
            border: 1px solid #f2c4c4;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        /* FORM FIELDS */

        label {
            display: block;
            margin-top: 18px;
            margin-bottom: 7px;
            font-weight: bold;
            color: #24352c;
            font-size: 14px;
        }

        input,
        select {
            width: 100%;
            padding: 12px;
            border: 1px solid #cbd8ce;
            border-radius: 7px;
            font-size: 15px;
            font-family: Arial, sans-serif;
            background: #ffffff;
            color: #24352c;
        }

        input:focus,
        select:focus {
            outline: 2px solid #bbdcca;
            border-color: #176b43;
        }

        /* ORDER INFORMATION */

        .order-info {
            margin-top: 18px;
            padding: 16px;
            background: #e0f4e8;
            border-radius: 8px;
            color: #176b43;
            line-height: 1.8;
            overflow-wrap: anywhere;
        }

        .order-info strong {
            color: #176b43;
        }

        /* BUTTON */

        .submit-btn {
            width: 100%;
            margin-top: 25px;
            padding: 14px;
            background: #176b43;
            color: #ffffff;
            border: none;
            border-radius: 7px;
            font-size: 15px;
            font-weight: bold;
            cursor: pointer;
        }

        .submit-btn:hover {
            background: #267447;
        }

        /* EMPTY AND STATUS STATES */

        .empty {
            background: #f3f6f4;
            padding: 22px;
            text-align: center;
            border-radius: 8px;
            line-height: 1.8;
            color: #526158;
        }

        .pending-info {
            background: #fff8e1;
            color: #79551b;
            padding: 17px;
            border-radius: 8px;
            margin-top: 15px;
            line-height: 1.8;
            overflow-wrap: anywhere;
        }

        .approved-info {
            background: #e0f4e8;
            color: #176b43;
            padding: 17px;
            border-radius: 8px;
            margin-top: 15px;
            line-height: 1.8;
        }

        .helper-text {
            margin-top: 18px;
            color: #64746b;
            font-size: 13px;
        }

        /* FOOTER LINKS */

        .footer-link {
            display: block;
            text-align: center;
            margin-top: 22px;
            color: #176b43;
            text-decoration: none;
            font-weight: bold;
            font-size: 14px;
        }

        .footer-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        .page-footer {
            text-align: center;
            margin-top: 25px;
            color: #64746b;
            font-size: 13px;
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

            .payment-card {
                padding: 20px;
            }

            .header h1 {
                font-size: 23px;
            }

        }

    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <!-- EXPLORE PRODUCTS -->

    <a href="<?= e($exploreUrl) ?>" class="explore-link">
        <?= e(paymentText(
            "explore_solar_products",
            "Explore Solar Products →",
            "সোলার পণ্য দেখুন →"
        )) ?>
    </a>

    <section class="payment-card">



        <?php if ($success !== ""): ?>

            <div class="success" role="status">

                <?= e($success) ?>

                <br><br>

                <?= e(paymentText(
                    "payment_status_label",
                    "Payment Status:",
                    "পেমেন্টের অবস্থা:"
                )) ?>

                <strong>
                    <?= e(paymentText(
                        "pending_verification",
                        "Pending Verification",
                        "যাচাইয়ের অপেক্ষায়"
                    )) ?>
                </strong>

            </div>

        <?php endif; ?>

        <?php if ($error !== ""): ?>

            <div class="error" role="alert">
                <?= e($error) ?>
            </div>

        <?php endif; ?>

        <div class="notice">

            <strong>
                <?= e(paymentText(
                    "important",
                    "Important:",
                    "গুরুত্বপূর্ণ:"
                )) ?>
            </strong>

            <?= e(paymentText(
                "payment_notice_1",
                "Make your payment using the correct SolarMan merchant or personal wallet number provided by the seller.",
                "বিক্রেতার দেওয়া সঠিক SolarMan মার্চেন্ট অথবা ব্যক্তিগত ওয়ালেট নম্বরে পেমেন্ট করুন।"
            )) ?>

            <br><br>

            <?= e(paymentText(
                "payment_notice_2",
                "Enter the sender number and Transaction ID exactly as shown in your mobile payment confirmation.",
                "আপনার মোবাইল পেমেন্টের কনফার্মেশনে যেভাবে দেওয়া আছে, ঠিক সেভাবে প্রেরকের নম্বর এবং ট্রানজেকশন আইডি লিখুন।"
            )) ?>

            <br><br>

            <?= e(paymentText(
                "payment_notice_3",
                "Never enter your wallet PIN or OTP here.",
                "এখানে কখনো আপনার ওয়ালেটের PIN বা OTP লিখবেন না।"
            )) ?>

        </div>

        <?php if ($orderLoadError): ?>

            <div class="empty">

                <?= e(paymentText(
                    "orders_load_failed",
                    "Your orders could not be loaded right now.",
                    "এই মুহূর্তে আপনার অর্ডারগুলো লোড করা সম্ভব হয়নি।"
                )) ?>

                <br><br>

                <?= e(paymentText(
                    "refresh_try_later",
                    "Please refresh the page or try again later.",
                    "অনুগ্রহ করে পেজটি রিফ্রেশ করুন অথবা পরে আবার চেষ্টা করুন।"
                )) ?>

            </div>

        <?php elseif (
            $selectedOrder &&
            $selectedOrder["status"] !== "Rejected" &&
            $alreadySubmitted
        ): ?>

            <div class="empty">

                <strong>
                    <?= e(paymentText(
                        "payment_already_submitted",
                        "Payment information already submitted.",
                        "পেমেন্ট তথ্য ইতোমধ্যে জমা দেওয়া হয়েছে।"
                    )) ?>
                </strong>

                <br>

                <?= e(paymentText("order_number", "Order #", "অর্ডার #")) ?><?= (int)$selectedOrder["id"] ?>

                <div class="<?= $submittedStatus === "Approved" ? "approved-info" : "pending-info" ?>">

                    <?= e(paymentText(
                        "submission_status",
                        "Payment Submission Status:",
                        "পেমেন্ট জমার অবস্থা:"
                    )) ?>

                    <strong>
                        <?= e(paymentStatusLabel($submittedStatus)) ?>
                    </strong>

                    <br><br>

                    <?= e(paymentText(
                        "payment_received",
                        "Your payment information has already been received.",
                        "আপনার পেমেন্ট তথ্য ইতোমধ্যে গ্রহণ করা হয়েছে।"
                    )) ?>

                    <br>

                    <?= e(paymentText(
                        "wait_admin_verification",
                        "Please wait for the administrator to verify your payment.",
                        "অ্যাডমিন আপনার পেমেন্ট যাচাই না করা পর্যন্ত অপেক্ষা করুন।"
                    )) ?>

                </div>

            </div>

        <?php elseif (
            $selectedOrder &&
            (
                $selectedOrder["payment_status"] !== "Pending" ||
                $selectedOrder["status"] === "Rejected"
            )
        ): ?>

            <div class="empty">

                <?= e(paymentText(
                    "order_not_eligible",
                    "This order is not eligible for a new payment submission.",
                    "এই অর্ডারে নতুন করে পেমেন্ট তথ্য জমা দেওয়া যাবে না।"
                )) ?>

                <br><br>

                <?= e(paymentText(
                    "current_payment_status",
                    "Current Payment Status:",
                    "বর্তমান পেমেন্টের অবস্থা:"
                )) ?>

                <strong>
                    <?= e(paymentStatusLabel((string)$selectedOrder["payment_status"])) ?>
                </strong>

            </div>

        <?php elseif (
            $selectedOrder &&
            !$selectedPaymentSettings
        ): ?>

            <div class="empty">

                <?= e(paymentText(
                    "payment_method_unavailable",
                    "This payment method is currently unavailable. Please contact the administrator.",
                    "এই পেমেন্ট পদ্ধতিটি বর্তমানে চালু নেই। অনুগ্রহ করে অ্যাডমিনের সাথে যোগাযোগ করুন।"
                )) ?>

            </div>

        <?php elseif (!$orders && !$selectedOrder): ?>

            <div class="empty">

                <?= e(paymentText(
                    "no_eligible_orders",
                    "You currently have no eligible mobile payment orders.",
                    "বর্তমানে আপনার কোনো যোগ্য মোবাইল পেমেন্ট অর্ডার নেই।"
                )) ?>

                <br><br>

                <?= e(paymentText(
                    "already_submitted_wait",
                    "If you have already submitted payment information, please wait for admin verification.",
                    "আপনি যদি ইতোমধ্যে পেমেন্ট তথ্য জমা দিয়ে থাকেন, তাহলে অ্যাডমিনের যাচাইয়ের জন্য অপেক্ষা করুন।"
                )) ?>

            </div>

        <?php else: ?>

            <form method="POST" action="submit_payment.php?lang=<?= e(rawurlencode($lang)) ?>">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <label for="order_id">
                    <?= e(paymentText(
                        "select_order",
                        "Select Order",
                        "অর্ডার নির্বাচন করুন"
                    )) ?>
                </label>

                <select
                    name="order_id"
                    id="order_id"
                    required
                    onchange="if(this.value){window.location.href='submit_payment.php?order_id=' + encodeURIComponent(this.value) + '&lang=<?= e(rawurlencode($lang)) ?>'}"
                >

                    <option value="">
                        <?= e(paymentText(
                            "select_your_order",
                            "-- Select Your Order --",
                            "-- আপনার অর্ডার নির্বাচন করুন --"
                        )) ?>
                    </option>

                    <?php foreach ($orders as $order): ?>

                        <option
                            value="<?= (int)$order["id"] ?>"
                            <?= (
                                $selectedOrderId === (int)$order["id"]
                            ) ? "selected" : "" ?>
                        >

                            <?= e(paymentText("order_number", "Order #", "অর্ডার #")) ?><?= (int)$order["id"] ?>

                            -
                            <?= e($order["payment_method"]) ?>

                            -
                            ৳<?= number_format(
                                (float)$order["total_price"],
                                2
                            ) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

                <?php if ($selectedOrder): ?>

                    <div class="order-info">

                        <strong>
                            <?= e(paymentText("order_number", "Order #", "অর্ডার #")) ?><?= (int)$selectedOrder["id"] ?>
                        </strong>

                        <br>

                        <?= e(paymentText(
                            "payment_method",
                            "Payment Method:",
                            "পেমেন্ট পদ্ধতি:"
                        )) ?>

                        <strong>
                            <?= e($selectedOrder["payment_method"]) ?>
                        </strong>

                        <br>

                        <?= e(paymentText(
                            "order_amount",
                            "Order Amount:",
                            "অর্ডারের পরিমাণ:"
                        )) ?>

                        <strong>
                            ৳<?= number_format(
                                (float)$selectedOrder["total_price"],
                                2
                            ) ?>
                        </strong>

                    </div>

                    <?php if ($selectedPaymentSettings): ?>

                        <div class="order-info">

                            <strong>
                                <?= e(paymentText(
                                    "merchant_payment_details",
                                    "Payment destination",
                                    "পেমেন্টের গন্তব্য"
                                )) ?>
                            </strong>

                            <br>

                            <?php if (!empty($selectedPaymentSettings["merchant_account"])): ?>
                                Merchant / Wallet:
                                <strong><?= e($selectedPaymentSettings["merchant_account"]) ?></strong>
                                <br>
                            <?php endif; ?>

                            <?php if (!empty($selectedPaymentSettings["bank_name"])): ?>
                                Bank:
                                <strong><?= e($selectedPaymentSettings["bank_name"]) ?></strong>
                                <br>
                            <?php endif; ?>

                            <?php if (!empty($selectedPaymentSettings["account_name"])): ?>
                                Account Name:
                                <strong><?= e($selectedPaymentSettings["account_name"]) ?></strong>
                                <br>
                            <?php endif; ?>

                            <?php if (!empty($selectedPaymentSettings["account_number"])): ?>
                                Account Number:
                                <strong><?= e($selectedPaymentSettings["account_number"]) ?></strong>
                                <br>
                            <?php endif; ?>

                            <?php if (!empty($selectedPaymentSettings["branch_name"])): ?>
                                Branch:
                                <strong><?= e($selectedPaymentSettings["branch_name"]) ?></strong>
                                <br>
                            <?php endif; ?>

                            <?php if (!empty($selectedPaymentSettings["instructions"])): ?>
                                <p><?= nl2br(e($selectedPaymentSettings["instructions"])) ?></p>
                            <?php endif; ?>

                        </div>

                    <?php else: ?>

                        <div class="order-info">
                            Merchant details have not been configured yet. Please contact the administrator before transferring money.
                        </div>

                    <?php endif; ?>

                    <label for="sender_number">
                        <?= e(paymentText(
                            "sender_mobile_number",
                            "Sender Mobile / Bank Name",
                            "প্রেরকের মোবাইল / ব্যাংকের নাম"
                        )) ?>
                    </label>

                    <input
                        type="text"
                        name="sender_number"
                        id="sender_number"
                        placeholder="<?= e(paymentText(
                            "sender_number_placeholder",
                            "Mobile number or bank/account name",
                            "মোবাইল নম্বর অথবা ব্যাংক/অ্যাকাউন্টের নাম"
                        )) ?>"
                        minlength="3"
                        maxlength="120"
                        autocomplete="off"
                        value="<?= e($senderNumber) ?>"
                        required
                    >

                    <label for="transaction_id">
                        <?= e(paymentText(
                            "transaction_id",
                            "Transaction ID (TrxID)",
                            "ট্রানজেকশন আইডি (TrxID)"
                        )) ?>
                    </label>

                    <input
                        type="text"
                        name="transaction_id"
                        id="transaction_id"
                        placeholder="<?= e(paymentText(
                            "transaction_placeholder",
                            "Enter your Transaction ID",
                            "আপনার ট্রানজেকশন আইডি লিখুন"
                        )) ?>"
                        minlength="4"
                        maxlength="100"
                        autocomplete="off"
                        value="<?= e($transactionId) ?>"
                        required
                    >

                    <button
                        type="submit"
                        class="submit-btn"
                    >
                        <?= e(paymentText(
                            "submit_payment_information",
                            "Submit Payment Information",
                            "পেমেন্ট তথ্য জমা দিন"
                        )) ?>
                    </button>

                    <p class="helper-text">

                        <?= e(paymentText(
                            "check_payment_details",
                            "Please check your sender number and Transaction ID carefully before submitting.",
                            "জমা দেওয়ার আগে আপনার প্রেরকের নম্বর এবং ট্রানজেকশন আইডি ভালোভাবে যাচাই করুন।"
                        )) ?>

                    </p>

                <?php else: ?>

                    <p class="helper-text">

                        <?= e(paymentText(
                            "select_order_to_continue",
                            "Select an order to enter your payment information.",
                            "পেমেন্ট তথ্য দেওয়ার জন্য একটি অর্ডার নির্বাচন করুন।"
                        )) ?>

                    </p>

                <?php endif; ?>

            </form>

        <?php endif; ?>

        <a href="<?= e($ordersUrl) ?>" class="footer-link">

            <?= e(paymentText(
                "back_to_orders",
                "Back to My Orders",
                "আমার অর্ডারে ফিরে যান"
            )) ?>

        </a>

    </section>

    <div class="page-footer">

        © <?= date("Y") ?> SolarMan.

        <?= e(paymentText(
            "all_rights_reserved",
            "All rights reserved.",
            "সর্বস্বত্ব সংরক্ষিত।"
        )) ?>

    </div>

</main>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
