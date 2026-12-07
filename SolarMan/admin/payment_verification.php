<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/technician_commission.php";

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

function paymentVerificationUrl(string $path): string
{
    global $lang;

    return $path . (str_contains($path, "?") ? "&" : "?")
        . http_build_query(["lang" => $lang]);
}

$adminDashboard = paymentVerificationUrl("/SolarMan/admin/admin.php");
$profileUrl = paymentVerificationUrl("/SolarMan/admin/admin_profile.php");
$homeUrl = paymentVerificationUrl("/SolarMan/index.php");
$logoutUrl = paymentVerificationUrl("/SolarMan/logout.php");
$currentPageUrl = paymentVerificationUrl("/SolarMan/admin/payment_verification.php");

// ---------------------------------------------------------
// Language helper
// ---------------------------------------------------------

function paymentVerificationText(string $english, string $bangla): string
{
    return languageText($english, $bangla);
}

function paymentVerificationStatus(string $status): string
{
    return match ($status) {
        "Pending" => paymentVerificationText("Pending", "অপেক্ষমাণ"),
        "Approved" => paymentVerificationText("Approved", "অনুমোদিত"),
        "Rejected" => paymentVerificationText("Rejected", "প্রত্যাখ্যাত"),
        "Paid" => paymentVerificationText("Paid", "পরিশোধিত"),
        "Processing" => paymentVerificationText("Processing", "প্রক্রিয়াধীন"),
        "Cancelled" => paymentVerificationText("Cancelled", "বাতিল"),
        default => $status
    };
}

function paymentVerificationError(string $message): string
{
    $translations = [
        "Invalid security token. Please refresh the page."
            => "অকার্যকর নিরাপত্তা টোকেন। অনুগ্রহ করে পৃষ্ঠাটি রিফ্রেশ করুন।",

        "Invalid payment submission."
            => "পেমেন্ট জমাদানের তথ্য সঠিক নয়।",

        "Invalid verification action."
            => "ভেরিফিকেশনের কার্যক্রম সঠিক নয়।",

        "Admin note cannot exceed 2000 characters."
            => "অ্যাডমিনের নোট ২০০০ অক্ষরের বেশি হতে পারবে না।",

        "Admin session is invalid. Please log in again."
            => "অ্যাডমিন সেশন সঠিক নয়। অনুগ্রহ করে আবার লগইন করুন।",

        "Payment submission not found."
            => "পেমেন্ট জমাদানের তথ্য পাওয়া যায়নি।",

        "This payment has already been reviewed."
            => "এই পেমেন্টটি ইতোমধ্যে যাচাই করা হয়েছে।",

        "Invalid payment submission information."
            => "পেমেন্ট জমাদানের তথ্য সঠিক নয়।",

        "Related order was not found."
            => "সংশ্লিষ্ট অর্ডারটি পাওয়া যায়নি।",

        "Payment submission does not match the order customer."
            => "পেমেন্ট জমাদানের তথ্য অর্ডারের গ্রাহকের সঙ্গে মিলছে না।",

        "Payment verification is not allowed for rejected orders."
            => "প্রত্যাখ্যাত অর্ডারের পেমেন্ট যাচাই করা যাবে না।",

        "This order is not eligible for payment approval."
            => "এই অর্ডারটি পেমেন্ট অনুমোদনের যোগ্য নয়।",

        "Payment could not be approved."
            => "পেমেন্ট অনুমোদন করা যায়নি।",

        "Order payment status could not be updated."
            => "অর্ডারের পেমেন্টের অবস্থা আপডেট করা যায়নি।",

        "Payment could not be rejected."
            => "পেমেন্ট প্রত্যাখ্যান করা যায়নি।",

        "Only manual transfer submissions can be reviewed here."
            => "এখানে শুধুমাত্র ম্যানুয়াল ট্রান্সফার যাচাই করা যাবে।",

        "This transfer exceeds the remaining order balance. Reject it and ask the customer to submit the exact remaining amount."
            => "এই ট্রান্সফারের পরিমাণ অর্ডারের বাকি টাকার চেয়ে বেশি। এটি প্রত্যাখ্যান করে গ্রাহককে সঠিক বাকি টাকা জমা দিতে বলুন।",

        "The order already has an inconsistent verified payment total. Please investigate before approving another transfer."
            => "অর্ডারের যাচাইকৃত পেমেন্টের মোট পরিমাণে অসঙ্গতি রয়েছে। নতুন ট্রান্সফার অনুমোদনের আগে বিষয়টি পরীক্ষা করুন।",

        "A database error occurred. Please try again."
            => "ডেটাবেজে সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।",

        "Something went wrong. Please try again."
            => "কোনো সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।",

        "Unable to load payment submissions. Please try again."
            => "পেমেন্ট জমাদানের তথ্য লোড করা যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
    ];

    return isset($translations[$message])
        ? paymentVerificationText($message, $translations[$message])
        : $message;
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
// Unicode-safe length
// ---------------------------------------------------------

if (!function_exists("paymentVerificationLength")) {
    function paymentVerificationLength(string $value): int
    {
        if (function_exists("mb_strlen")) {
            return mb_strlen($value, "UTF-8");
        }

        $count = preg_match_all('/./us', $value);

        return $count === false ? strlen($value) : $count;
    }
}

// ---------------------------------------------------------
// Date formatting
// ---------------------------------------------------------

function formatPaymentDate($date): string
{
    if (!is_string($date) || trim($date) === "") {
        return paymentVerificationText("Not available", "পাওয়া যায়নি");
    }

    $timestamp = strtotime($date);

    return $timestamp !== false
        ? date("d M Y, h:i A", $timestamp)
        : paymentVerificationText("Not available", "পাওয়া যায়নি");
}

// ---------------------------------------------------------
// Money helpers: database amounts use DECIMAL(12,2)
// ---------------------------------------------------------

function paymentVerificationToCents($value): int
{
    $amount = trim((string)$value);

    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
        throw new RuntimeException("Invalid payment submission information.");
    }

    $parts = explode(".", $amount, 2);
    $whole = (int)$parts[0];
    $fraction = isset($parts[1])
        ? (int)str_pad($parts[1], 2, "0")
        : 0;

    if ($whole > intdiv(PHP_INT_MAX - $fraction, 100)) {
        throw new RuntimeException("Invalid payment submission information.");
    }

    return ($whole * 100) + $fraction;
}

function paymentVerificationCentsToDecimal(int $cents): string
{
    return intdiv($cents, 100) . "." . str_pad(
        (string)($cents % 100),
        2,
        "0",
        STR_PAD_LEFT
    );
}

// ---------------------------------------------------------
// Create or update technician earning after full payment
// ---------------------------------------------------------

function updateVerifiedInstallationEarning(PDO $pdo, int $orderId): void
{
    $stmt = $pdo->prepare("
        SELECT id
        FROM installations
        WHERE order_id = ?
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([$orderId]);

    $installationId = (int)($stmt->fetchColumn() ?: 0);

    if ($installationId > 0) {
        solarmanSyncTechnicianCommission($pdo, $installationId);
    }
}

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["payment_verify_csrf"]) ||
    !is_string($_SESSION["payment_verify_csrf"])
) {
    $_SESSION["payment_verify_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["payment_verify_csrf"];

// ---------------------------------------------------------
// Messages
// ---------------------------------------------------------

$success = "";
$error = "";

// ---------------------------------------------------------
// Handle admin verification
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($postedToken) ||
        !hash_equals($csrfToken, $postedToken)
    ) {
        $error = "Invalid security token. Please refresh the page.";
    } else {
        $submissionIdRaw = $_POST["submission_id"] ?? "";
        $decision = $_POST["decision"] ?? "";
        $adminNote = $_POST["admin_note"] ?? "";

        $submissionId = (
            is_string($submissionIdRaw) &&
            ctype_digit($submissionIdRaw)
        ) ? (int)$submissionIdRaw : 0;

        if (!is_string($adminNote)) {
            $adminNote = "";
        }

        $adminNote = trim($adminNote);

        if ($submissionId <= 0) {
            $error = "Invalid payment submission.";
        } elseif (
            !is_string($decision) ||
            !in_array($decision, ["Approve", "Reject"], true)
        ) {
            $error = "Invalid verification action.";
        } elseif (paymentVerificationLength($adminNote) > 2000) {
            $error = "Admin note cannot exceed 2000 characters.";
        } elseif (
            !isset($_SESSION["user_id"]) ||
            !is_scalar($_SESSION["user_id"]) ||
            (int)$_SESSION["user_id"] <= 0
        ) {
            $error = "Admin session is invalid. Please log in again.";
        } else {
            $adminId = (int)$_SESSION["user_id"];

            try {
                $pdo->beginTransaction();

                /*
                 * Lock order first, then submission.
                 * This keeps the lock order consistent for all approvals
                 * belonging to the same order and reduces deadlock risk.
                 */
                $lookup = $pdo->prepare("
                    SELECT order_id
                    FROM payment_submissions
                    WHERE id = ?
                    LIMIT 1
                ");
                $lookup->execute([$submissionId]);
                $orderId = (int)($lookup->fetchColumn() ?: 0);

                if ($orderId <= 0) {
                    throw new RuntimeException("Payment submission not found.");
                }

                $orderStmt = $pdo->prepare("
                    SELECT
                        id,
                        user_id,
                        payment_status,
                        status,
                        total_price,
                        payment_method
                    FROM orders
                    WHERE id = ?
                    FOR UPDATE
                ");
                $orderStmt->execute([$orderId]);
                $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

                if (!$order) {
                    throw new RuntimeException("Related order was not found.");
                }

                $submissionStmt = $pdo->prepare("
                    SELECT
                        id,
                        order_id,
                        user_id,
                        amount,
                        payment_status,
                        payment_source
                    FROM payment_submissions
                    WHERE id = ?
                    FOR UPDATE
                ");
                $submissionStmt->execute([$submissionId]);
                $submission = $submissionStmt->fetch(PDO::FETCH_ASSOC);

                if (!$submission) {
                    throw new RuntimeException("Payment submission not found.");
                }

                if ((int)$submission["order_id"] !== $orderId) {
                    throw new RuntimeException("Invalid payment submission information.");
                }

                if (($submission["payment_source"] ?? "") !== "Manual") {
                    throw new RuntimeException(
                        "Only manual transfer submissions can be reviewed here."
                    );
                }

                if ($submission["payment_status"] !== "Pending") {
                    throw new RuntimeException(
                        "This payment has already been reviewed."
                    );
                }

                $submissionUserId = (int)$submission["user_id"];

                if (
                    $orderId <= 0 ||
                    $submissionUserId <= 0 ||
                    (int)$order["user_id"] !== $submissionUserId
                ) {
                    throw new RuntimeException(
                        "Payment submission does not match the order customer."
                    );
                }

                if ($order["status"] === "Rejected") {
                    throw new RuntimeException(
                        "Payment verification is not allowed for rejected orders."
                    );
                }

                // -------------------------------------------------
                // APPROVE MANUAL TRANSFER
                // -------------------------------------------------

                if ($decision === "Approve") {
                    if ($order["payment_status"] !== "Pending") {
                        throw new RuntimeException(
                            "This order is not eligible for payment approval."
                        );
                    }

                    $submissionCents = paymentVerificationToCents(
                        $submission["amount"]
                    );
                    $orderTotalCents = paymentVerificationToCents(
                        $order["total_price"]
                    );

                    if ($submissionCents <= 0 || $orderTotalCents <= 0) {
                        throw new RuntimeException(
                            "Invalid payment submission information."
                        );
                    }

                    /*
                     * Count only previously approved MANUAL transfers.
                     * Gateway payments must be confirmed by their own
                     * server-side callback workflow, not by this page.
                     */
                    $sumStmt = $pdo->prepare("
                        SELECT COALESCE(SUM(amount), 0)
                        FROM payment_submissions
                        WHERE order_id = ?
                          AND payment_source = 'Manual'
                          AND payment_status = 'Approved'
                    ");
                    $sumStmt->execute([$orderId]);

                    $previouslyVerifiedCents = paymentVerificationToCents(
                        $sumStmt->fetchColumn()
                    );

                    if ($previouslyVerifiedCents > $orderTotalCents) {
                        throw new RuntimeException(
                            "The order already has an inconsistent verified payment total. Please investigate before approving another transfer."
                        );
                    }

                    $remainingCents = $orderTotalCents - $previouslyVerifiedCents;

                    /*
                     * Do not silently cap an overpayment.
                     * Reject this approval and ask the customer to submit
                     * the exact remaining balance as a new transfer.
                     */
                    if ($submissionCents > $remainingCents) {
                        throw new RuntimeException(
                            "This transfer exceeds the remaining order balance. Reject it and ask the customer to submit the exact remaining amount."
                        );
                    }

                    $approveStmt = $pdo->prepare("
                        UPDATE payment_submissions
                        SET
                            payment_status = 'Approved',
                            admin_note = ?,
                            verified_by = ?,
                            verified_at = NOW()
                        WHERE id = ?
                          AND payment_status = 'Pending'
                          AND payment_source = 'Manual'
                    ");
                    $approveStmt->execute([
                        $adminNote,
                        $adminId,
                        $submissionId
                    ]);

                    if ($approveStmt->rowCount() !== 1) {
                        throw new RuntimeException("Payment could not be approved.");
                    }

                    $verifiedTotalCents = $previouslyVerifiedCents + $submissionCents;
                    $verifiedTotal = paymentVerificationCentsToDecimal(
                        $verifiedTotalCents
                    );

                    if ($verifiedTotalCents === $orderTotalCents) {
                        $paidUpdate = $pdo->prepare("
                            UPDATE orders
                            SET
                                payment_status = 'Paid',
                                verified_paid_amount = ?,
                                paid_at = NOW()
                            WHERE id = ?
                              AND payment_status = 'Pending'
                        ");
                        $paidUpdate->execute([$verifiedTotal, $orderId]);

                        if ($paidUpdate->rowCount() !== 1) {
                            throw new RuntimeException(
                                "Order payment status could not be updated."
                            );
                        }

                        /*
                         * Commission helper checks all eligibility gates:
                         * full product payment, technician completion,
                         * and customer confirmation.
                         */
                        updateVerifiedInstallationEarning($pdo, $orderId);

                        solarmanNotifyOrderParties(
                            $pdo,
                            $orderId,
                            "payment_verified",
                            "Product payment fully verified",
                            "The full product payment for order #" . $orderId . " has been verified.",
                            "/SolarMan/user/my_orders.php",
                            "/SolarMan/technician/installations.php",
                            "order_" . $orderId . "_payment_fully_verified"
                        );

                        solarmanCreateNotification(
                            $pdo,
                            $submissionUserId,
                            "payment_transfer_approved",
                            "Payment transfer approved",
                            "Your submitted transfer for order #" . $orderId . " was approved. The full product payment is now verified.",
                            "/SolarMan/user/payment_history.php",
                            "manual_payment_submission_" . $submissionId . "_approved"
                        );

                        $success = paymentVerificationText(
                            "Payment verified. Order #",
                            "পেমেন্ট যাচাই হয়েছে। অর্ডার #"
                        ) . $orderId . paymentVerificationText(
                            " is fully Paid.",
                            " সম্পূর্ণ পরিশোধিত।"
                        );
                    } else {
                        // Partial progress: keep the order Pending.
                        $partialUpdate = $pdo->prepare("
                            UPDATE orders
                            SET verified_paid_amount = ?
                            WHERE id = ?
                              AND payment_status = 'Pending'
                        ");
                        $partialUpdate->execute([$verifiedTotal, $orderId]);

                        if ($partialUpdate->rowCount() !== 1) {
                            throw new RuntimeException(
                                "Order payment status could not be updated."
                            );
                        }

                        $remainingAfterApproval = paymentVerificationCentsToDecimal(
                            $orderTotalCents - $verifiedTotalCents
                        );

                        solarmanCreateNotification(
                            $pdo,
                            $submissionUserId,
                            "payment_partially_verified",
                            "Payment transfer verified",
                            "Your transfer for order #" . $orderId .
                            " was verified. Verified so far: ৳" . $verifiedTotal .
                            ". Remaining balance: ৳" . $remainingAfterApproval .
                            ". The order will remain Pending until the full amount is received.",
                            "/SolarMan/user/payment_history.php",
                            "manual_payment_submission_" . $submissionId . "_approved"
                        );

                        $success = paymentVerificationText(
                            "Transfer verified. Order #",
                            "ট্রান্সফার যাচাই হয়েছে। অর্ডার #"
                        ) . $orderId . paymentVerificationText(
                            " remains Pending. Remaining balance: ৳",
                            " এখনো অপেক্ষমাণ। বাকি টাকা: ৳"
                        ) . $remainingAfterApproval;
                    }
                }

                // -------------------------------------------------
                // REJECT MANUAL TRANSFER
                // -------------------------------------------------

                else {
                    $rejectStmt = $pdo->prepare("
                        UPDATE payment_submissions
                        SET
                            payment_status = 'Rejected',
                            admin_note = ?,
                            verified_by = ?,
                            verified_at = NOW()
                        WHERE id = ?
                          AND payment_status = 'Pending'
                          AND payment_source = 'Manual'
                    ");
                    $rejectStmt->execute([
                        $adminNote,
                        $adminId,
                        $submissionId
                    ]);

                    if ($rejectStmt->rowCount() !== 1) {
                        throw new RuntimeException("Payment could not be rejected.");
                    }

                    solarmanCreateNotification(
                        $pdo,
                        $submissionUserId,
                        "payment_rejected",
                        "Payment transfer could not be verified",
                        "Your submitted payment for order #" . $orderId .
                        " was rejected. Please review the admin note and submit correct details.",
                        "/SolarMan/user/payment_history.php",
                        "manual_payment_submission_" . $submissionId . "_rejected"
                    );

                    $success = paymentVerificationText(
                        "Payment submission rejected. Order #",
                        "পেমেন্ট জমাদান প্রত্যাখ্যান করা হয়েছে। অর্ডার #"
                    ) . $orderId . paymentVerificationText(
                        " remains ",
                        " এর পেমেন্টের অবস্থা "
                    ) . paymentVerificationStatus(
                        (string)$order["payment_status"]
                    ) . ".";
                }

                $pdo->commit();

            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Payment Verification Database Error: " .
                    $exception->getMessage()
                );

                $error = "A database error occurred. Please try again.";

            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($exception instanceof RuntimeException) {
                    $error = $exception->getMessage();
                } else {
                    error_log(
                        "Payment Verification Error: " .
                        $exception->getMessage()
                    );

                    $error = "Something went wrong. Please try again.";
                }
            }
        }
    }

    // Rotate CSRF token after every POST request.
    $_SESSION["payment_verify_csrf"] = bin2hex(random_bytes(32));
    $csrfToken = $_SESSION["payment_verify_csrf"];
}

$error = $error !== "" ? paymentVerificationError($error) : "";

// ---------------------------------------------------------
// Default values
// ---------------------------------------------------------

$payments = [];

$pendingCount = 0;
$approvedCount = 0;
$rejectedCount = 0;

$paymentLoadError = false;

// ---------------------------------------------------------
// Load payment submissions
// ---------------------------------------------------------

try {
    $stmt = $pdo->query("
        SELECT
            ps.id,
            ps.order_id,
            ps.user_id,
            ps.payment_method,
            ps.sender_number,
            ps.transaction_id,
            ps.amount,
            ps.payment_status,
            ps.admin_note,
            ps.submitted_at,
            ps.verified_at,
            u.full_name,
            u.email,
            o.payment_status AS order_payment_status,
            o.status AS order_status
        FROM payment_submissions ps
        INNER JOIN users u
            ON ps.user_id = u.id
        INNER JOIN orders o
            ON ps.order_id = o.id
        WHERE ps.payment_source = 'Manual'
        ORDER BY
            CASE
                WHEN ps.payment_status = 'Pending' THEN 0
                ELSE 1
            END,
            ps.id DESC
    ");

    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($payments as $payment) {
        if ($payment["payment_status"] === "Pending") {
            $pendingCount++;
        } elseif ($payment["payment_status"] === "Approved") {
            $approvedCount++;
        } elseif ($payment["payment_status"] === "Rejected") {
            $rejectedCount++;
        }
    }

} catch (PDOException $exception) {
    error_log(
        "Payment Verification Fetch Error: " .
        $exception->getMessage()
    );

    $paymentLoadError = true;

    if ($error === "") {
        $error = paymentVerificationText(
            "Unable to load payment submissions. Please try again.",
            "পেমেন্ট জমাদানের তথ্য লোড করা যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
        );
    }
}

// ---------------------------------------------------------
// Language switcher URLs
// ---------------------------------------------------------

$banglaUrl = languageUrl("bn");
$englishUrl = languageUrl("en");

?>
<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e(paymentVerificationText("Manual Transfer Verification", "ম্যানুয়াল ট্রান্সফার যাচাইকরণ")) ?> | SolarMan</title>

    <link
        rel="icon"
        href="/SolarMan/assets/images/solarman-logo.png"
    >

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
            flex-shrink: 0;
        }

        .logo img {
            width: 230px;
            height: 65px;
            object-fit: contain;
            display: block;
        }

        .topbar-links {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 18px;
        }

        .topbar-links a {
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
            font-size: 14px;
        }

        .topbar-links a:hover {
            color: #267447;
            text-decoration: underline;
        }

        .logout-link {
            color: #b42318 !important;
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

        h1,
        h2 {
            color: #176b43;
        }

        h1 {
            margin-bottom: 8px;
        }

        .page-description {
            color: #66756a;
            line-height: 1.6;
            margin-bottom: 25px;
        }

        .summary {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin: 25px 0;
        }

        .summary-card {
            background: white;
            padding: 22px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
            border-left: 5px solid #176b43;
        }

        .summary-card h3 {
            margin: 0 0 12px;
            font-size: 14px;
            color: #66756a;
        }

        .summary-card strong {
            font-size: 30px;
        }

        .pending-card {
            border-left-color: #e0a000;
        }

        .approved-card {
            border-left-color: #176b43;
        }

        .rejected-card {
            border-left-color: #c0392b;
        }

        .pending-number {
            color: #b47a00;
        }

        .approved-number {
            color: #176b43;
        }

        .rejected-number {
            color: #c0392b;
        }

        .notice {
            padding: 12px 15px;
            border-radius: 8px;
            margin-bottom: 16px;
            line-height: 1.5;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
        }

        .section-card {
            background: white;
            padding: 25px;
            border-radius: 12px;
            margin: 25px 0;
            box-shadow: 0 3px 12px #0000000d;
        }

        .section-card h2 {
            margin-top: 0;
            margin-bottom: 10px;
        }

        .section-description {
            color: #66756a;
            line-height: 1.6;
            margin-bottom: 20px;
        }

        .table-wrapper {
            overflow-x: auto;
            border-radius: 10px;
        }

        table {
            width: 100%;
            min-width: 1100px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 14px;
            text-align: left;
            border-bottom: 1px solid #e5eae7;
            vertical-align: top;
            line-height: 1.6;
            font-size: 13px;
        }

        th {
            background: #176b43;
            color: white;
            white-space: nowrap;
        }

        tbody tr:hover {
            background: #f8fbf9;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .customer-name {
            font-weight: bold;
            color: #24352c;
        }

        .transaction-id {
            font-weight: bold;
            color: #176b43;
            word-break: break-all;
        }

        .amount {
            font-weight: bold;
            color: #176b43;
            white-space: nowrap;
            font-size: 15px;
        }

        .status {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status-pending {
            background: #fff3cd;
            color: #856404;
        }

        .status-approved {
            background: #e0f4e8;
            color: #176b43;
        }

        .status-rejected {
            background: #ffe8e8;
            color: #a40000;
        }

        .admin-note {
            width: 190px;
            max-width: 100%;
            padding: 10px;
            border: 1px solid #dce6df;
            border-radius: 7px;
            outline: none;
            font-family: Arial, sans-serif;
            font-size: 13px;
            margin-bottom: 9px;
        }

        .admin-note:focus {
            border-color: #176b43;
            box-shadow: 0 0 0 3px #176b431a;
        }

        .action-button {
            padding: 9px 13px;
            border: none;
            border-radius: 6px;
            color: white;
            cursor: pointer;
            font-weight: bold;
            font-size: 12px;
            margin: 3px 2px 3px 0;
        }

        .approve {
            background: #176b43;
        }

        .approve:hover {
            background: #267447;
        }

        .reject {
            background: #c0392b;
        }

        .reject:hover {
            background: #a93226;
        }

        .already-reviewed {
            color: #66756a;
        }

        .empty {
            padding: 30px;
            text-align: center;
            color: #66756a;
        }

        @media (max-width: 900px) {
            .summary {
                grid-template-columns: repeat(2, 1fr);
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

            .topbar-links {
                justify-content: center;
                gap: 14px;
            }

            .language-switcher {
                width: 150px;
                margin: 0 auto;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            .summary {
                grid-template-columns: 1fr;
            }

            .section-card {
                padding: 15px;
            }

            .summary-card {
                padding: 18px;
            }

            h1 {
                font-size: 24px;
            }
        }
    </style>

</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>


    <!-- PAGE HEADING -->



    <!-- MESSAGES -->

    <?php if ($success !== ""): ?>
        <div class="notice success">
            <?= e($success) ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="notice error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <!-- SUMMARY CARDS -->

    <div class="summary">

        <div class="summary-card pending-card">
            <h3>
                <?= e(paymentVerificationText("Pending Verification", "যাচাইয়ের অপেক্ষায়")) ?>
            </h3>
            <strong class="pending-number">
                <?= $pendingCount ?>
            </strong>
        </div>

        <div class="summary-card approved-card">
            <h3>
                <?= e(paymentVerificationText("Approved Payments", "অনুমোদিত পেমেন্ট")) ?>
            </h3>
            <strong class="approved-number">
                <?= $approvedCount ?>
            </strong>
        </div>

        <div class="summary-card rejected-card">
            <h3>
                <?= e(paymentVerificationText("Rejected Payments", "প্রত্যাখ্যাত পেমেন্ট")) ?>
            </h3>
            <strong class="rejected-number">
                <?= $rejectedCount ?>
            </strong>
        </div>

    </div>

    <!-- PAYMENT TABLE -->

    <section class="section-card">

        <h2>
            <?= e(paymentVerificationText("Customer Payment Submissions", "গ্রাহকের পেমেন্ট জমাদান")) ?>
        </h2>

        <p class="section-description">
            <?= e(paymentVerificationText(
                "Verify customer payment information before approving or rejecting a submission.",
                "পেমেন্ট জমাদান অনুমোদন বা প্রত্যাখ্যান করার আগে গ্রাহকের পেমেন্টের তথ্য যাচাই করুন।"
            )) ?>
        </p>

        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th><?= e(paymentVerificationText("ID / Order", "আইডি / অর্ডার")) ?></th>
                        <th><?= e(paymentVerificationText("Customer", "গ্রাহক")) ?></th>
                        <th><?= e(paymentVerificationText("Payment Details", "পেমেন্টের বিবরণ")) ?></th>
                        <th><?= e(paymentVerificationText("Amount", "পরিমাণ")) ?></th>
                        <th><?= e(paymentVerificationText("Submitted At", "জমাদানের সময়")) ?></th>
                        <th><?= e(paymentVerificationText("Status", "অবস্থা")) ?></th>
                        <th><?= e(paymentVerificationText("Verification", "যাচাইকরণ")) ?></th>
                    </tr>
                </thead>

                <tbody>

                    <?php if ($paymentLoadError): ?>

                        <tr>
                            <td colspan="7" class="empty">
                                <?= e(paymentVerificationText(
                                    "Payment submissions could not be loaded.",
                                    "পেমেন্ট জমাদানের তথ্য লোড করা যায়নি।"
                                )) ?>
                            </td>
                        </tr>

                    <?php elseif (!$payments): ?>

                        <tr>
                            <td colspan="7" class="empty">
                                <?= e(paymentVerificationText(
                                    "No payment submissions found.",
                                    "কোনো পেমেন্ট জমাদানের তথ্য পাওয়া যায়নি।"
                                )) ?>
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($payments as $payment): ?>

                            <?php
                            $paymentStatus = (string)$payment["payment_status"];

                            $statusClass = "status-pending";

                            if ($paymentStatus === "Approved") {
                                $statusClass = "status-approved";
                            } elseif ($paymentStatus === "Rejected") {
                                $statusClass = "status-rejected";
                            }
                            ?>

                            <tr>

                                <td>
                                    <strong>
                                        #<?= (int)$payment["id"] ?>
                                    </strong>

                                    <br><br>

                                    <?= e(paymentVerificationText("Order:", "অর্ডার:")) ?>

                                    <strong>
                                        #<?= (int)$payment["order_id"] ?>
                                    </strong>
                                </td>

                                <td>
                                    <span class="customer-name">
                                        <?= e($payment["full_name"]) ?>
                                    </span>

                                    <br>

                                    <?= e($payment["email"]) ?>

                                    <br><br>

                                    <?= e(paymentVerificationText("User ID:", "ইউজার আইডি:")) ?>
                                    <?= (int)$payment["user_id"] ?>
                                </td>

                                <td>
                                    <?= e(paymentVerificationText("Method:", "মাধ্যম:")) ?>

                                    <strong>
                                        <?= e($payment["payment_method"]) ?>
                                    </strong>

                                    <br><br>

                                    <?= e(paymentVerificationText("Sender:", "প্রেরকের নম্বর:")) ?>
                                    <?= e($payment["sender_number"]) ?>

                                    <br><br>

                                    <?= e(paymentVerificationText("TrxID:", "ট্রানজেকশন আইডি:")) ?>

                                    <span class="transaction-id">
                                        <?= e($payment["transaction_id"]) ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="amount">
                                        ৳<?= number_format(
                                            (float)$payment["amount"],
                                            2
                                        ) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e(formatPaymentDate($payment["submitted_at"])) ?>
                                </td>

                                <td>
                                    <span class="status <?= e($statusClass) ?>">
                                        <?= e(paymentVerificationStatus($paymentStatus)) ?>
                                    </span>

                                    <br><br>

                                    <?= e(paymentVerificationText("Order Payment:", "অর্ডারের পেমেন্ট:")) ?>

                                    <strong>
                                        <?= e(paymentVerificationStatus((string)$payment["order_payment_status"])) ?>
                                    </strong>

                                    <br>

                                    <?= e(paymentVerificationText("Order Status:", "অর্ডারের অবস্থা:")) ?>

                                    <strong>
                                        <?= e(paymentVerificationStatus((string)$payment["order_status"])) ?>
                                    </strong>

                                    <?php if (!empty($payment["admin_note"])): ?>
                                        <br><br>
                                        <?= e(paymentVerificationText("Admin Note:", "অ্যাডমিনের নোট:")) ?>
                                        <?= e($payment["admin_note"]) ?>
                                    <?php endif; ?>
                                </td>

                                <td>

                                    <?php if ($paymentStatus === "Pending"): ?>

                                        <form
                                            method="POST"
                                            action="<?= e($currentPageUrl) ?>"
                                            onsubmit="return confirm(<?= e(json_encode(
                                                paymentVerificationText(
                                                    "Are you sure you want to process this payment?",
                                                    "আপনি কি নিশ্চিত যে এই পেমেন্টটি প্রক্রিয়া করতে চান?"
                                                ),
                                                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
                                            )) ?>);"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="submission_id"
                                                value="<?= (int)$payment["id"] ?>"
                                            >

                                            <input
                                                type="text"
                                                name="admin_note"
                                                class="admin-note"
                                                maxlength="2000"
                                                placeholder="<?= e(paymentVerificationText(
                                                    "Optional admin note",
                                                    "অ্যাডমিনের নোট (ঐচ্ছিক)"
                                                )) ?>"
                                            >

                                            <br>

                                            <button
                                                type="submit"
                                                name="decision"
                                                value="Approve"
                                                class="action-button approve"
                                            >
                                                ✓ <?= e(paymentVerificationText("Approve", "অনুমোদন")) ?>
                                            </button>

                                            <button
                                                type="submit"
                                                name="decision"
                                                value="Reject"
                                                class="action-button reject"
                                            >
                                                ✕ <?= e(paymentVerificationText("Reject", "প্রত্যাখ্যান")) ?>
                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <span class="already-reviewed">
                                            <?= e(paymentVerificationText("Already reviewed", "ইতোমধ্যে যাচাই করা হয়েছে")) ?>
                                        </span>

                                        <?php if (!empty($payment["verified_at"])): ?>
                                            <br><br>
                                            <small>
                                                <?= e(paymentVerificationText("Verified:", "যাচাইয়ের সময়:")) ?>
                                                <?= e(formatPaymentDate($payment["verified_at"])) ?>
                                            </small>
                                        <?php endif; ?>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</div>

</body>
</html>
