<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/technician_commission.php';

$lang = $_SESSION['lang'] ?? 'en';
$lang = in_array($lang, ['en', 'bn'], true) ? $lang : 'en';
$isBangla = $lang === 'bn';
$adminId = (int)currentUserId();

// ---------------------------------------------------------
// Navigation
// ---------------------------------------------------------

$adminDashboardUrl = '/SolarMan/admin/admin.php?lang=' . rawurlencode($lang);
$profileUrl = '/SolarMan/admin/admin_profile.php?lang=' . rawurlencode($lang);
$notificationsUrl = '/SolarMan/notifications.php?lang=' . rawurlencode($lang);
$homeUrl = '/SolarMan/index.php?lang=' . rawurlencode($lang);
$logoutUrl = '/SolarMan/logout.php?lang=' . rawurlencode($lang);
$paymentSettingsUrl = '/SolarMan/admin/payment_settings.php?lang=' . rawurlencode($lang);

// ---------------------------------------------------------
// Helpers
// ---------------------------------------------------------

function techPayEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function techPayMoney($value): string
{
    return '৳' . number_format((float)$value, 2);
}

function techPayLength(string $value): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
}

function techPayText(string $english, string $bangla, bool $isBangla): string
{
    return $isBangla ? $bangla : $english;
}

function techPayMethodImage(string $method): string
{
    $images = [
        'Cash' => '/SolarMan/assets/images/payment-methods/cod.png',
        'Cash on Delivery' => '/SolarMan/assets/images/payment-methods/cod.png',
        'COD' => '/SolarMan/assets/images/payment-methods/cod.png',
        'bKash' => '/SolarMan/assets/images/payment-methods/bkash.png',
        'Bkash' => '/SolarMan/assets/images/payment-methods/bkash.png',
        'Nagad' => '/SolarMan/assets/images/payment-methods/nagad.png',
        'Rocket' => '/SolarMan/assets/images/payment-methods/rocket.png',
        'Bank Transfer' => '/SolarMan/assets/images/payment-methods/cod.png',
        'Google Pay' => '/SolarMan/assets/images/payment-methods/gpay.png',
        'Card' => '/SolarMan/assets/images/payment-methods/card.png',
        'Credit Card' => '/SolarMan/assets/images/payment-methods/card.png',
        'Debit Card' => '/SolarMan/assets/images/payment-methods/card.png',
    ];

    return $images[$method] ?? '';
}

function techPayMethodLabel(string $method, bool $isBangla): string
{
    $labels = [
        'Cash' => ['Cash', 'নগদ'],
        'bKash' => ['bKash', 'বিকাশ'],
        'Bkash' => ['bKash', 'বিকাশ'],
        'Nagad' => ['Nagad', 'নগদ'],
        'Rocket' => ['Rocket', 'রকেট'],
        'Bank Transfer' => ['Bank Transfer', 'ব্যাংক ট্রান্সফার'],
    ];

    if ($method === '') {
        return '—';
    }

    if (!isset($labels[$method])) {
        return $method;
    }

    return $isBangla ? $labels[$method][1] : $labels[$method][0];
}

function techPayReleaseReferenceLock(PDO $pdo, ?string $lockName): void
{
    if ($lockName === null) {
        return;
    }

    try {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$lockName]);
    } catch (Throwable $e) {
        error_log('SolarMan payout reference lock release: ' . $e->getMessage());
    }
}

function techPayCommissionRuleLabel(string $rule, bool $isBangla): string
{
    return match ($rule) {
        'FIXED_500_BELOW_25000' => techPayText(
            'Fixed ৳500 (below ৳25,000)',
            'নির্দিষ্ট ৳৫০০ (৳২৫,০০০-এর কম)',
            $isBangla
        ),
        'TWO_PERCENT_25000_OR_ABOVE' => techPayText(
            '2% (৳25,000 or above)',
            '২% (৳২৫,০০০ বা তার বেশি)',
            $isBangla
        ),
        default => $rule !== ''
            ? $rule
            : techPayText(
                'Saved rule unavailable',
                'সংরক্ষিত কমিশন নিয়ম পাওয়া যায়নি',
                $isBangla
            ),
    };
}

function techPaySnapshotIsValid(array $earning): bool
{
    $paidAmount = round((float)($earning['product_paid_amount'] ?? 0), 2);
    $earningAmount = round((float)($earning['earning_amount'] ?? 0), 2);
    $percentage = round((float)($earning['commission_percentage'] ?? -1), 2);
    $rule = (string)($earning['commission_rule'] ?? '');

    if ($paidAmount <= 0 || $earningAmount <= 0) {
        return false;
    }

    if (!in_array($rule, [
        'FIXED_500_BELOW_25000',
        'TWO_PERCENT_25000_OR_ABOVE',
    ], true)) {
        return false;
    }

    if ($rule === 'FIXED_500_BELOW_25000') {
        return $paidAmount < 25000.00
            && abs($earningAmount - 500.00) <= 0.01
            && abs($percentage - 0.00) <= 0.01;
    }

    if ($rule === 'TWO_PERCENT_25000_OR_ABOVE') {
        $expectedAmount = round($paidAmount * 0.02, 2);

        return $paidAmount >= 25000.00
            && abs($earningAmount - $expectedAmount) <= 0.01
            && abs($percentage - 2.00) <= 0.01;
    }

    return false;
}

function techPayVerificationLabel(string $status, bool $isBangla): string
{
    $labels = [
        'Not Required' => ['Not Required', 'প্রয়োজন নেই'],
        'Unverified' => ['Awaiting technician confirmation', 'টেকনিশিয়ানের নিশ্চিতকরণের অপেক্ষায়'],
        'Verified Paid' => ['Verified Paid', 'পেমেন্ট যাচাইকৃত'],
        'Verified Not Paid' => ['Verified Not Paid', 'পেমেন্ট হয়নি বলে যাচাইকৃত'],
        'Reconciled' => ['Reconciled', 'হিসাব মিলানো হয়েছে'],
    ];

    if (!isset($labels[$status])) {
        return $status !== '' ? $status : '—';
    }

    return $isBangla ? $labels[$status][1] : $labels[$status][0];
}

function techPayTechnicianConfirmationLabel(string $status, bool $isBangla): string
{
    $labels = [
        'Received' => ['Technician confirmed receipt', 'টেকনিশিয়ান পেমেন্ট পাওয়া নিশ্চিত করেছেন'],
        'Not Received' => ['Technician reported not received', 'টেকনিশিয়ান পেমেন্ট না পাওয়ার কথা জানিয়েছেন'],
    ];

    if (!isset($labels[$status])) {
        return techPayText('Awaiting technician response', 'টেকনিশিয়ানের উত্তরের অপেক্ষায়', $isBangla);
    }

    return $isBangla ? $labels[$status][1] : $labels[$status][0];
}

// ---------------------------------------------------------
// CSRF and messages
// ---------------------------------------------------------

if (
    empty($_SESSION['technician_payment_csrf']) ||
    !is_string($_SESSION['technician_payment_csrf'])
) {
    $_SESSION['technician_payment_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['technician_payment_csrf'];
$message = '';
$error = '';

// ---------------------------------------------------------
// Process admin actions
// ---------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $referenceLockName = null;

    try {
        $token = $_POST['csrf_token'] ?? '';

        if (!is_string($token) || !hash_equals($csrf, $token)) {
            throw new RuntimeException(techPayText(
                'Invalid security token. Refresh and try again.',
                'নিরাপত্তা টোকেন সঠিক নয়। পৃষ্ঠা রিফ্রেশ করে আবার চেষ্টা করুন।',
                $isBangla
            ));
        }

        $action = (string)($_POST['action'] ?? '');

        $earningId = filter_var(
            $_POST['earning_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$earningId || $earningId < 1) {
            throw new RuntimeException(techPayText(
                'Invalid technician earning.',
                'টেকনিশিয়ানের কমিশন রেকর্ড সঠিক নয়।',
                $isBangla
            ));
        }

        $allowedActions = [
            'approve',
            'pay',
            'verify_paid',
            'verify_failed',
            'reconcile',
        ];

        if (!in_array($action, $allowedActions, true)) {
            throw new RuntimeException(techPayText(
                'Invalid action.',
                'অনুমোদিত অ্যাকশন নয়।',
                $isBangla
            ));
        }

        $pdo->beginTransaction();

        // Consistent lock order:
        // 1. Order
        // 2. Installation
        // 3. Technician payment
        // 4. Latest payout ledger attempt

        $initialStmt = $pdo->prepare("
            SELECT
                tp.id,
                tp.installation_id,
                i.order_id
            FROM technician_payments tp
            INNER JOIN installations i
                ON i.id = tp.installation_id
            WHERE tp.id = ?
            LIMIT 1
        ");

        $initialStmt->execute([(int)$earningId]);
        $initial = $initialStmt->fetch(PDO::FETCH_ASSOC);

        if (!$initial) {
            throw new RuntimeException(techPayText(
                'Technician earning not found.',
                'টেকনিশিয়ানের কমিশন রেকর্ড পাওয়া যায়নি।',
                $isBangla
            ));
        }

        $installationId = (int)$initial['installation_id'];
        $orderId = (int)($initial['order_id'] ?? 0);

        if ($installationId < 1 || $orderId < 1) {
            throw new RuntimeException(techPayText(
                'Manual installations are not part of the product-order commission system.',
                'ম্যানুয়াল ইনস্টলেশন পণ্য-অর্ডার কমিশন সিস্টেমের অন্তর্ভুক্ত নয়।',
                $isBangla
            ));
        }

        $orderLock = $pdo->prepare("
            SELECT id
            FROM orders
            WHERE id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $orderLock->execute([$orderId]);

        if (!$orderLock->fetchColumn()) {
            throw new RuntimeException(techPayText(
                'Linked product order not found.',
                'সংযুক্ত পণ্যের অর্ডার পাওয়া যায়নি।',
                $isBangla
            ));
        }

        $installationLock = $pdo->prepare("
            SELECT
                id,
                order_id,
                status AS installation_status,
                completed_at,
                customer_confirmed_at,
                technician_id AS assigned_technician_id
            FROM installations
            WHERE id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $installationLock->execute([$installationId]);
        $installation = $installationLock->fetch(PDO::FETCH_ASSOC);

        if (!$installation) {
            throw new RuntimeException(techPayText(
                'Linked installation not found.',
                'সংযুক্ত ইনস্টলেশন পাওয়া যায়নি।',
                $isBangla
            ));
        }

        if ((int)$installation['order_id'] !== $orderId) {
            throw new RuntimeException(techPayText(
                'The linked order changed. Refresh and try again.',
                'সংযুক্ত অর্ডার পরিবর্তিত হয়েছে। পৃষ্ঠা রিফ্রেশ করে আবার চেষ্টা করুন।',
                $isBangla
            ));
        }

        $paymentLock = $pdo->prepare("
            SELECT *
            FROM technician_payments
            WHERE id = ?
              AND installation_id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $paymentLock->execute([(int)$earningId, $installationId]);
        $earning = $paymentLock->fetch(PDO::FETCH_ASSOC);

        if (!$earning) {
            throw new RuntimeException(techPayText(
                'Technician earning not found or its installation has changed.',
                'টেকনিশিয়ানের কমিশন রেকর্ড পাওয়া যায়নি অথবা এর ইনস্টলেশন পরিবর্তিত হয়েছে।',
                $isBangla
            ));
        }

        // -----------------------------------------------------
        // ACTION: APPROVE COMMISSION
        // -----------------------------------------------------

        if ($action === 'approve') {
            if (
                (string)$installation['installation_status'] !== 'Completed' ||
                empty($installation['completed_at']) ||
                empty($installation['customer_confirmed_at'])
            ) {
                throw new RuntimeException(techPayText(
                    'Approval requires technician completion and customer confirmation.',
                    'অনুমোদনের জন্য টেকনিশিয়ানের কাজ সম্পন্ন এবং কাস্টমারের নিশ্চিতকরণ প্রয়োজন।',
                    $isBangla
                ));
            }

            if (
                (int)$installation['assigned_technician_id'] !==
                (int)$earning['technician_id']
            ) {
                throw new RuntimeException(techPayText(
                    'The technician assignment no longer matches this Pending earning.',
                    'বর্তমান টেকনিশিয়ান অ্যাসাইনমেন্ট এই Pending কমিশনের সঙ্গে মিলছে না।',
                    $isBangla
                ));
            }

            if ((string)$earning['payment_status'] !== 'Pending') {
                throw new RuntimeException(techPayText(
                    'Only Pending eligible earnings can be approved.',
                    'শুধুমাত্র Pending অবস্থায় থাকা যোগ্য কমিশন অনুমোদন করা যাবে।',
                    $isBangla
                ));
            }

            $verified = solarmanGetVerifiedOrderPayment($pdo, $orderId, true);

            if (empty($verified['eligible'])) {
                throw new RuntimeException(techPayText(
                    'Approval requires the entire product order to be verified as paid.',
                    'অনুমোদনের জন্য সম্পূর্ণ পণ্যের অর্ডারের পেমেন্ট যাচাইকৃত হতে হবে।',
                    $isBangla
                ));
            }

            if (!techPaySnapshotIsValid($earning)) {
                throw new RuntimeException(techPayText(
                    'The saved Pending commission snapshot is missing or inconsistent. No snapshot values were changed.',
                    'সংরক্ষিত Pending কমিশন তথ্য অনুপস্থিত অথবা অসামঞ্জস্যপূর্ণ। কোনো সংরক্ষিত তথ্য পরিবর্তন করা হয়নি।',
                    $isBangla
                ));
            }

            $savedPaidAmount = round((float)$earning['product_paid_amount'], 2);
            $currentVerifiedAmount = round((float)$verified['amount'], 2);

            if (abs($savedPaidAmount - $currentVerifiedAmount) > 0.01) {
                throw new RuntimeException(techPayText(
                    'The saved commission snapshot does not match the currently verified customer payment. The snapshot was not changed.',
                    'সংরক্ষিত কমিশন তথ্য বর্তমানে যাচাইকৃত কাস্টমার পেমেন্টের সঙ্গে মিলছে না। সংরক্ষিত তথ্য পরিবর্তন করা হয়নি।',
                    $isBangla
                ));
            }

            $earningAmount = round((float)$earning['earning_amount'], 2);

            $update = $pdo->prepare("
                UPDATE technician_payments
                SET
                    payment_status = 'Approved',
                    approved_by = ?,
                    approved_at = NOW()
                WHERE id = ?
                  AND payment_status = 'Pending'
            ");

            $update->execute([$adminId, (int)$earningId]);

            if ($update->rowCount() !== 1) {
                throw new RuntimeException(techPayText(
                    'Unable to approve this technician earning.',
                    'এই টেকনিশিয়ান কমিশন অনুমোদন করা যায়নি।',
                    $isBangla
                ));
            }

            solarmanCreateNotification(
                $pdo,
                (int)$earning['technician_id'],
                'technician_commission_approved_' . (int)$earningId,
                'Technician commission approved',
                'Your commission of ৳' . number_format($earningAmount, 2) .
                    ' has been approved by the admin.',
                '/SolarMan/technician/my_earnings.php'
            );

            $message = techPayText(
                'Technician commission approved using its saved commission snapshot. It is now ready for payout.',
                'সংরক্ষিত কমিশন তথ্য ব্যবহার করে টেকনিশিয়ান কমিশন অনুমোদিত হয়েছে। এখন পেমেন্ট করা যাবে।',
                $isBangla
            );
        }

        // -----------------------------------------------------
        // ACTION: RECORD PAYOUT
        // -----------------------------------------------------

        elseif ($action === 'pay') {
            if ((string)$earning['payment_status'] !== 'Approved') {
                throw new RuntimeException(techPayText(
                    'Only admin-approved earnings can be paid.',
                    'শুধুমাত্র অ্যাডমিন কর্তৃক অনুমোদিত কমিশন পেমেন্ট করা যাবে।',
                    $isBangla
                ));
            }

            $verificationStatus = (string)($earning['payout_verification_status'] ?? 'Not Required');

            if (!in_array($verificationStatus, ['Not Required', 'Verified Not Paid'], true)) {
                throw new RuntimeException(techPayText(
                    'A new payout can only be recorded when no payout is outstanding or the previous payout was verified as not received.',
                    'নতুন পেমেন্ট শুধুমাত্র কোনো পেমেন্ট বাকি না থাকলে অথবা আগের পেমেন্ট না পাওয়া হিসেবে যাচাইকৃত হলে রেকর্ড করা যাবে।',
                    $isBangla
                ));
            }

            if (!techPaySnapshotIsValid($earning)) {
                throw new RuntimeException(techPayText(
                    'The saved approved commission snapshot is invalid. Review this record before payout.',
                    'সংরক্ষিত অনুমোদিত কমিশন তথ্য সঠিক নয়। পেমেন্টের আগে রেকর্ডটি পর্যালোচনা করুন।',
                    $isBangla
                ));
            }

            $method = trim((string)($_POST['payment_method'] ?? ''));
            $reference = trim((string)($_POST['transaction_reference'] ?? ''));
            $note = trim((string)($_POST['payment_note'] ?? ''));

            $allowedMethods = [
                'Cash',
                'bKash',
                'Nagad',
                'Rocket',
                'Bank Transfer',
            ];

            if (!in_array($method, $allowedMethods, true)) {
                throw new RuntimeException(techPayText(
                    'Select a valid payout method.',
                    'একটি সঠিক পেমেন্ট পদ্ধতি নির্বাচন করুন।',
                    $isBangla
                ));
            }

            if ($method !== 'Cash' && $reference === '') {
                throw new RuntimeException(techPayText(
                    'Enter the transaction/reference number for this payout.',
                    'এই পেমেন্টের ট্রানজেকশন বা রেফারেন্স নম্বর লিখুন।',
                    $isBangla
                ));
            }

            if (techPayLength($reference) > 150) {
                throw new RuntimeException(techPayText(
                    'Transaction reference cannot exceed 150 characters.',
                    'ট্রানজেকশন রেফারেন্স ১৫০ অক্ষরের বেশি হতে পারবে না।',
                    $isBangla
                ));
            }

            if (techPayLength($note) > 2000) {
                throw new RuntimeException(techPayText(
                    'Payout note cannot exceed 2000 characters.',
                    'পেমেন্ট নোট ২০০০ অক্ষরের বেশি হতে পারবে না।',
                    $isBangla
                ));
            }

            if ($reference !== '') {
                $referenceLockName = 'sm_pay_' .
                    substr(hash('sha256', $reference), 0, 48);

                $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
                $lockStmt->execute([$referenceLockName]);

                if ((int)$lockStmt->fetchColumn() !== 1) {
                    throw new RuntimeException(techPayText(
                        'This payout reference is currently being processed. Try again.',
                        'এই পেমেন্ট রেফারেন্সটি বর্তমানে প্রক্রিয়াধীন। আবার চেষ্টা করুন।',
                        $isBangla
                    ));
                }

                $duplicateLedger = $pdo->prepare("
                    SELECT id
                    FROM technician_payment_transactions
                    WHERE transaction_type = 'Payout'
                      AND transaction_reference = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $duplicateLedger->execute([$reference]);

                if ($duplicateLedger->fetchColumn()) {
                    throw new RuntimeException(techPayText(
                        'This payout reference has already been recorded.',
                        'এই পেমেন্ট রেফারেন্সটি ইতোমধ্যে রেকর্ড করা হয়েছে।',
                        $isBangla
                    ));
                }

                $duplicateMain = $pdo->prepare("
                    SELECT id
                    FROM technician_payments
                    WHERE payment_status = 'Paid'
                      AND transaction_reference = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $duplicateMain->execute([$reference]);

                if ($duplicateMain->fetchColumn()) {
                    throw new RuntimeException(techPayText(
                        'This payout reference is already used by another paid record.',
                        'এই পেমেন্ট রেফারেন্সটি অন্য একটি পরিশোধিত রেকর্ডে ইতোমধ্যে ব্যবহৃত হয়েছে।',
                        $isBangla
                    ));
                }
            }

            $amount = round((float)$earning['earning_amount'], 2);

            if ($amount <= 0) {
                throw new RuntimeException(techPayText(
                    'Invalid approved earning amount.',
                    'অনুমোদিত কমিশনের পরিমাণ সঠিক নয়।',
                    $isBangla
                ));
            }

            $update = $pdo->prepare("
                UPDATE technician_payments
                SET
                    payment_amount = ?,
                    payment_method = ?,
                    transaction_reference = ?,
                    payment_note = ?,
                    paid_by = ?,
                    paid_at = NOW(),
                    payment_status = 'Paid',
                    payout_verification_status = 'Unverified'
                WHERE id = ?
                  AND payment_status = 'Approved'
            ");

            $update->execute([
                $amount,
                $method,
                $reference !== '' ? $reference : null,
                $note !== '' ? $note : null,
                $adminId,
                (int)$earningId,
            ]);

            if ($update->rowCount() !== 1) {
                throw new RuntimeException(techPayText(
                    'Unable to record technician payout.',
                    'টেকনিশিয়ানের পেমেন্ট রেকর্ড করা যায়নি।',
                    $isBangla
                ));
            }

            $ledger = $pdo->prepare("
                INSERT INTO technician_payment_transactions (
                    technician_payment_id,
                    transaction_type,
                    amount,
                    payment_method,
                    transaction_reference,
                    payment_note,
                    recorded_by,
                    recorded_at
                )
                VALUES (?, 'Payout', ?, ?, ?, ?, ?, NOW())
            ");

            $ledger->execute([
                (int)$earningId,
                $amount,
                $method,
                $reference !== '' ? $reference : null,
                $note !== '' ? $note : null,
                $adminId,
            ]);

            solarmanCreateNotification(
                $pdo,
                (int)$earning['technician_id'],
                'technician_payout_recorded_' . (int)$earningId . '_' . (int)$pdo->lastInsertId(),
                'Your technician commission of ৳' .
                    number_format($amount, 2) .
                    ' has been recorded as sent. Please confirm whether you received it.',
                '/SolarMan/technician/my_earnings.php'
            );

            $message = techPayText(
                'Payout recorded. The technician must confirm receipt before the admin can verify the result.',
                'পেমেন্ট রেকর্ড হয়েছে। অ্যাডমিন যাচাই করার আগে টেকনিশিয়ানকে পেমেন্ট পাওয়ার বিষয়টি নিশ্চিত করতে হবে।',
                $isBangla
            );
        }

        // -----------------------------------------------------
        // VERIFY / RECONCILE PAYOUT
        // -----------------------------------------------------

        elseif (in_array($action, ['verify_paid', 'verify_failed', 'reconcile'], true)) {
            $latestAttemptStmt = $pdo->prepare("
                SELECT *
                FROM technician_payment_transactions
                WHERE technician_payment_id = ?
                  AND transaction_type = 'Payout'
                ORDER BY id DESC
                LIMIT 1
                FOR UPDATE
            ");

            $latestAttemptStmt->execute([(int)$earningId]);
            $latestAttempt = $latestAttemptStmt->fetch(PDO::FETCH_ASSOC);

            if (!$latestAttempt) {
                throw new RuntimeException(techPayText(
                    'No payout ledger attempt exists. Legacy payouts cannot be verified without a technician confirmation record.',
                    'পেমেন্টের কোনো লেজার রেকর্ড নেই। টেকনিশিয়ানের নিশ্চিতকরণ রেকর্ড ছাড়া পুরোনো পেমেন্ট যাচাই করা যাবে না।',
                    $isBangla
                ));
            }

            $technicianConfirmation = (string)($latestAttempt['technician_confirmation_status'] ?? '');
            $adminVerification = (string)($latestAttempt['admin_verification_status'] ?? '');

            if ($action === 'verify_paid') {
                if (
                    (string)$earning['payment_status'] !== 'Paid' ||
                    (string)$earning['payout_verification_status'] !== 'Unverified'
                ) {
                    throw new RuntimeException(techPayText(
                        'Only an Unverified payout can be verified.',
                        'শুধুমাত্র Unverified পেমেন্ট যাচাই করা যাবে।',
                        $isBangla
                    ));
                }

                if ($technicianConfirmation !== 'Received') {
                    throw new RuntimeException(techPayText(
                        'The technician has not confirmed receipt. Admin verification is not allowed yet.',
                        'টেকনিশিয়ান পেমেন্ট পাওয়া নিশ্চিত করেননি। এখনো অ্যাডমিন যাচাই করতে পারবেন না।',
                        $isBangla
                    ));
                }

                if ($adminVerification !== '') {
                    throw new RuntimeException(techPayText(
                        'This payout attempt already has an admin verification result.',
                        'এই পেমেন্ট প্রচেষ্টার অ্যাডমিন যাচাইয়ের ফলাফল ইতোমধ্যে রয়েছে।',
                        $isBangla
                    ));
                }

                $verify = $pdo->prepare("
                    UPDATE technician_payment_transactions
                    SET
                        admin_verification_status = 'Verified Paid',
                        admin_verified_by = ?,
                        admin_verified_at = NOW()
                    WHERE id = ?
                      AND technician_payment_id = ?
                      AND transaction_type = 'Payout'
                      AND technician_confirmation_status = 'Received'
                      AND admin_verification_status IS NULL
                ");

                $verify->execute([
                    $adminId,
                    (int)$latestAttempt['id'],
                    (int)$earningId,
                ]);

                if ($verify->rowCount() !== 1) {
                    throw new RuntimeException(techPayText(
                        'Unable to verify this payout attempt. Refresh and try again.',
                        'এই পেমেন্ট প্রচেষ্টা যাচাই করা যায়নি। পৃষ্ঠা রিফ্রেশ করে আবার চেষ্টা করুন।',
                        $isBangla
                    ));
                }

                $mainVerify = $pdo->prepare("
                    UPDATE technician_payments
                    SET payout_verification_status = 'Verified Paid'
                    WHERE id = ?
                      AND payment_status = 'Paid'
                      AND payout_verification_status = 'Unverified'
                ");

                $mainVerify->execute([(int)$earningId]);

                if ($mainVerify->rowCount() !== 1) {
                    throw new RuntimeException(techPayText(
                        'Unable to update the main technician payment status.',
                        'মূল টেকনিশিয়ান পেমেন্টের অবস্থা আপডেট করা যায়নি।',
                        $isBangla
                    ));
                }

                solarmanCreateNotification(
                    $pdo,
                    (int)$earning['technician_id'],
                    'technician_payout_verified_' . (int)$earningId . '_' . (int)$latestAttempt['id'],
                    'Technician payout verified',
                    'Your payout of ৳' .
                        number_format((float)$latestAttempt['amount'], 2) .
                        ' has been verified as received by the admin.',
                    '/SolarMan/technician/my_earnings.php'
                );

                $message = techPayText(
                    'Payout verified as Paid based on the technician confirmation. You may reconcile it after checking the financial records.',
                    'টেকনিশিয়ানের নিশ্চিতকরণের ভিত্তিতে পেমেন্ট Paid হিসেবে যাচাই করা হয়েছে। আর্থিক রেকর্ড পরীক্ষা করার পর হিসাব মিলাতে পারবেন।',
                    $isBangla
                );
            }

            elseif ($action === 'verify_failed') {
                if (
                    (string)$earning['payment_status'] !== 'Paid' ||
                    (string)$earning['payout_verification_status'] !== 'Unverified'
                ) {
                    throw new RuntimeException(techPayText(
                        'Only an Unverified payout can be verified as not received.',
                        'শুধুমাত্র Unverified পেমেন্ট না পাওয়া হিসেবে যাচাই করা যাবে।',
                        $isBangla
                    ));
                }

                if ($technicianConfirmation !== 'Not Received') {
                    throw new RuntimeException(techPayText(
                        'The technician has not reported this payout as not received. Admin verification is not allowed yet.',
                        'টেকনিশিয়ান এই পেমেন্ট না পাওয়ার কথা জানাননি। এখনো অ্যাডমিন যাচাই করতে পারবেন না।',
                        $isBangla
                    ));
                }

                if ($adminVerification !== '') {
                    throw new RuntimeException(techPayText(
                        'This payout attempt already has an admin verification result.',
                        'এই পেমেন্ট প্রচেষ্টার অ্যাডমিন যাচাইয়ের ফলাফল ইতোমধ্যে রয়েছে।',
                        $isBangla
                    ));
                }

                $verify = $pdo->prepare("
                    UPDATE technician_payment_transactions
                    SET
                        admin_verification_status = 'Verified Not Paid',
                        admin_verified_by = ?,
                        admin_verified_at = NOW()
                    WHERE id = ?
                      AND technician_payment_id = ?
                      AND transaction_type = 'Payout'
                      AND technician_confirmation_status = 'Not Received'
                      AND admin_verification_status IS NULL
                ");

                $verify->execute([
                    $adminId,
                    (int)$latestAttempt['id'],
                    (int)$earningId,
                ]);

                if ($verify->rowCount() !== 1) {
                    throw new RuntimeException(techPayText(
                        'Unable to verify this failed payout attempt. Refresh and try again.',
                        'এই ব্যর্থ পেমেন্ট প্রচেষ্টা যাচাই করা যায়নি। পৃষ্ঠা রিফ্রেশ করে আবার চেষ্টা করুন।',
                        $isBangla
                    ));
                }

                $failed = $pdo->prepare("
                    UPDATE technician_payments
                    SET
                        payment_status = 'Approved',
                        payout_verification_status = 'Verified Not Paid'
                    WHERE id = ?
                      AND payment_status = 'Paid'
                      AND payout_verification_status = 'Unverified'
                ");

                $failed->execute([(int)$earningId]);

                if ($failed->rowCount() !== 1) {
                    throw new RuntimeException(techPayText(
                        'Unable to return the commission to Approved.',
                        'কমিশন Approved অবস্থায় ফিরিয়ে নেওয়া যায়নি।',
                        $isBangla
                    ));
                }

                solarmanCreateNotification(
                    $pdo,
                    (int)$earning['technician_id'],
                    'technician_payout_not_received_' . (int)$earningId . '_' . (int)$latestAttempt['id'],
                    'Technician payout requires retry',
                    'The previous payout attempt was verified as not received. Your approved commission remains available for a new payout attempt.',
                    '/SolarMan/technician/my_earnings.php'
                );

                $message = techPayText(
                    'Payout verified as Not Paid based on the technician response. The commission has returned to Approved, and a new payout attempt can be recorded. The previous attempt remains in the ledger.',
                    'টেকনিশিয়ানের উত্তরের ভিত্তিতে পেমেন্ট Not Paid হিসেবে যাচাই করা হয়েছে। কমিশন Approved অবস্থায় ফিরে এসেছে এবং নতুন পেমেন্ট রেকর্ড করা যাবে। আগের প্রচেষ্টা লেজারে সংরক্ষিত থাকবে।',
                    $isBangla
                );
            }

            elseif ($action === 'reconcile') {
                if (
                    (string)$earning['payment_status'] !== 'Paid' ||
                    (string)$earning['payout_verification_status'] !== 'Verified Paid'
                ) {
                    throw new RuntimeException(techPayText(
                        'Only a Verified Paid payout can be reconciled.',
                        'শুধুমাত্র Verified Paid পেমেন্টের হিসাব মিলানো যাবে।',
                        $isBangla
                    ));
                }

                if ($adminVerification !== 'Verified Paid') {
                    throw new RuntimeException(techPayText(
                        'The latest payout attempt has not been verified as paid.',
                        'সর্বশেষ পেমেন্ট প্রচেষ্টা Paid হিসেবে যাচাই করা হয়নি।',
                        $isBangla
                    ));
                }

                if ($technicianConfirmation !== 'Received') {
                    throw new RuntimeException(techPayText(
                        'The latest payout attempt does not contain a technician receipt confirmation.',
                        'সর্বশেষ পেমেন্ট প্রচেষ্টায় টেকনিশিয়ানের পেমেন্ট পাওয়ার নিশ্চিতকরণ নেই।',
                        $isBangla
                    ));
                }

                $reconcileLedger = $pdo->prepare("
                    UPDATE technician_payment_transactions
                    SET
                        admin_verification_status = 'Reconciled',
                        admin_reconciled_by = ?,
                        admin_reconciled_at = NOW()
                    WHERE id = ?
                      AND technician_payment_id = ?
                      AND transaction_type = 'Payout'
                      AND technician_confirmation_status = 'Received'
                      AND admin_verification_status = 'Verified Paid'
                      AND admin_reconciled_at IS NULL
                ");

                $reconcileLedger->execute([
                    $adminId,
                    (int)$latestAttempt['id'],
                    (int)$earningId,
                ]);

                if ($reconcileLedger->rowCount() !== 1) {
                    throw new RuntimeException(techPayText(
                        'Unable to reconcile this payout attempt.',
                        'এই পেমেন্ট প্রচেষ্টার হিসাব মেলানো যায়নি।',
                        $isBangla
                    ));
                }

                $reconcileMain = $pdo->prepare("
                    UPDATE technician_payments
                    SET payout_verification_status = 'Reconciled'
                    WHERE id = ?
                      AND payment_status = 'Paid'
                      AND payout_verification_status = 'Verified Paid'
                ");

                $reconcileMain->execute([(int)$earningId]);

                if ($reconcileMain->rowCount() !== 1) {
                    throw new RuntimeException(techPayText(
                        'Unable to update the main payout reconciliation status.',
                        'মূল পেমেন্টের হিসাব মেলানোর অবস্থা আপডেট করা যায়নি।',
                        $isBangla
                    ));
                }

                $message = techPayText(
                    'Payout successfully marked as Reconciled. The ledger now contains the reconciliation record.',
                    'পেমেন্ট সফলভাবে Reconciled হিসেবে চিহ্নিত হয়েছে। লেজারে হিসাব মেলানোর রেকর্ড সংরক্ষিত হয়েছে।',
                    $isBangla
                );
            }
        }

        $pdo->commit();

        techPayReleaseReferenceLock($pdo, $referenceLockName);
        $referenceLockName = null;

        $_SESSION['technician_payment_csrf'] = bin2hex(random_bytes(32));
        $csrf = $_SESSION['technician_payment_csrf'];

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        techPayReleaseReferenceLock($pdo, $referenceLockName);

        error_log('SolarMan technician payout: ' . $e->getMessage());

        $error = $e instanceof RuntimeException
            ? $e->getMessage()
            : techPayText(
                'Unable to process technician payment. Check the server error log.',
                'টেকনিশিয়ান পেমেন্ট প্রক্রিয়া করা যায়নি। সার্ভার এরর লগ পরীক্ষা করুন।',
                $isBangla
            );
    }
}

// ---------------------------------------------------------
// Load Pending and Approved records
// ---------------------------------------------------------

$pendingStmt = $pdo->query("
    SELECT
        tp.id,
        tp.technician_id,
        tp.product_paid_amount,
        tp.commission_rule,
        tp.commission_percentage,
        tp.earning_amount,
        tp.payment_status,
        tp.payout_verification_status,
        tp.payment_amount AS previous_payment_amount,
        tp.payment_method AS previous_payment_method,
        tp.transaction_reference AS previous_transaction_reference,
        tp.paid_at AS previous_paid_at,
        tp.eligibility_confirmed_at,

        i.id AS installation_id,
        i.order_id,
        i.status AS installation_status,
        i.completed_at,
        i.customer_confirmed_at,
        i.technician_id AS assigned_technician_id,

        u.full_name AS technician_name,

        o.total_price,
        o.payment_status AS order_payment_status,
        o.verified_paid_amount,
        o.payment_method AS order_payment_method,
        o.status AS order_status

    FROM technician_payments tp
    INNER JOIN installations i
        ON i.id = tp.installation_id
    INNER JOIN users u
        ON u.id = tp.technician_id
    INNER JOIN orders o
        ON o.id = i.order_id

    WHERE tp.payment_status IN ('Pending', 'Approved')
    ORDER BY tp.id DESC
");

$openRows = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);

// ---------------------------------------------------------
// Load Paid records and latest payout ledger details
// ---------------------------------------------------------

$paidStmt = $pdo->query("
    SELECT
        tp.id,
        tp.product_paid_amount,
        tp.commission_rule,
        tp.commission_percentage,
        tp.earning_amount,
        tp.payment_amount AS main_payment_amount,
        tp.payment_method AS main_payment_method,
        tp.transaction_reference AS main_transaction_reference,
        tp.payment_note AS main_payment_note,
        tp.paid_at AS main_paid_at,
        tp.payout_verification_status,

        i.id AS installation_id,

        tech.full_name AS technician_name,

        ledger.id AS ledger_id,
        ledger.amount AS ledger_amount,
        ledger.payment_method AS ledger_payment_method,
        ledger.transaction_reference AS ledger_transaction_reference,
        ledger.payment_note AS ledger_payment_note,
        ledger.recorded_at AS ledger_recorded_at,
        ledger.technician_confirmation_status,
        ledger.technician_confirmed_by,
        ledger.technician_confirmed_at,
        ledger.admin_verification_status AS ledger_admin_verification_status,
        ledger.admin_verified_by,
        ledger.admin_verified_at,
        ledger.admin_reconciled_by,
        ledger.admin_reconciled_at,

        recorded_admin.full_name AS recorded_by_name,
        verified_admin.full_name AS verified_by_name,
        reconciled_admin.full_name AS reconciled_by_name

    FROM technician_payments tp

    INNER JOIN installations i
        ON i.id = tp.installation_id
    INNER JOIN users tech
        ON tech.id = tp.technician_id

    LEFT JOIN technician_payment_transactions ledger
        ON ledger.id = (
            SELECT MAX(t2.id)
            FROM technician_payment_transactions t2
            WHERE t2.technician_payment_id = tp.id
              AND t2.transaction_type = 'Payout'
        )

    LEFT JOIN users recorded_admin
        ON recorded_admin.id = ledger.recorded_by
    LEFT JOIN users verified_admin
        ON verified_admin.id = ledger.admin_verified_by
    LEFT JOIN users reconciled_admin
        ON reconciled_admin.id = ledger.admin_reconciled_by

    WHERE tp.payment_status = 'Paid'

    ORDER BY
        COALESCE(ledger.recorded_at, tp.paid_at) DESC,
        tp.id DESC

    LIMIT 100
");

$paidRows = $paidStmt->fetchAll(PDO::FETCH_ASSOC);

// ---------------------------------------------------------
// Page translations
// ---------------------------------------------------------

$pageTitle = techPayText(
    'Technician Commission & Payouts',
    'টেকনিশিয়ান কমিশন ও পেমেন্ট',
    $isBangla
);

$pageDescription = techPayText(
    'Review technician commissions, approve eligible earnings, record payouts and verify payment receipts.',
    'টেকনিশিয়ান কমিশন পর্যালোচনা করুন, যোগ্য কমিশন অনুমোদন করুন, পেমেন্ট রেকর্ড করুন এবং পেমেন্ট পাওয়ার বিষয়টি যাচাই করুন।',
    $isBangla
);

$dashboardText = techPayText('Admin Dashboard', 'অ্যাডমিন ড্যাশবোর্ড', $isBangla);
$profileText = techPayText('My Profile', 'আমার প্রোফাইল', $isBangla);
$notificationsText = techPayText('Notifications', 'নোটিফিকেশন', $isBangla);
$homeText = techPayText('Home', 'হোম', $isBangla);
$logoutText = techPayText('Logout ↗', 'লগআউট ↗', $isBangla);

$ruleText = techPayText(
    'Commission rule: below ৳25,000 = fixed ৳500; ৳25,000 or above = 2% of the fully verified product amount. Approval requires full customer payment and both installation confirmations.',
    'কমিশনের নিয়ম: ৳২৫,০০০-এর কম হলে নির্দিষ্ট ৳৫০০; ৳২৫,০০০ বা তার বেশি হলে সম্পূর্ণ যাচাইকৃত পণ্যের পেমেন্টের ২%। অনুমোদনের জন্য সম্পূর্ণ কাস্টমার পেমেন্ট এবং ইনস্টলেশন সম্পন্ন হওয়ার উভয় নিশ্চিতকরণ প্রয়োজন।',
    $isBangla
);

$approvedSnapshotNote = techPayText(
    'Approved commissions use their saved earning amount for payout. A later order-payment status change does not recalculate the approved amount. Review refunds or disputes separately before paying.',
    'অনুমোদিত কমিশনের পেমেন্টে সংরক্ষিত কমিশনের পরিমাণ ব্যবহার করা হয়। পরবর্তীতে অর্ডারের পেমেন্ট স্ট্যাটাস পরিবর্তন হলেও অনুমোদিত পরিমাণ পুনরায় হিসাব করা হয় না। পেমেন্টের আগে রিফান্ড বা বিরোধ আলাদাভাবে পর্যালোচনা করুন।',
    $isBangla
);

$openTitle = techPayText(
    'Awaiting admin approval / payout',
    'অ্যাডমিন অনুমোদন / পেমেন্টের অপেক্ষায়',
    $isBangla
);

$paidTitle = techPayText(
    'Paid technician commissions',
    'পরিশোধিত টেকনিশিয়ান কমিশন',
    $isBangla
);

$noOpenRecords = techPayText(
    'No technician commission records found.',
    'কোনো টেকনিশিয়ান কমিশন রেকর্ড পাওয়া যায়নি।',
    $isBangla
);

$noPaidRecords = techPayText(
    'No technician payouts recorded yet.',
    'এখনো কোনো টেকনিশিয়ান পেমেন্ট রেকর্ড করা হয়নি।',
    $isBangla
);

$comingSoonText = techPayText('Coming Soon', 'শীঘ্রই আসছে', $isBangla);

?>

<!doctype html>
<html lang="<?= $isBangla ? 'bn' : 'en' ?>">

<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title><?= techPayEscape($pageTitle) ?> | SolarMan</title>

<style>
* {
    box-sizing: border-box;
}

:root {
    --primary: #176b43;
    --primary-hover: #267447;
    --primary-light: #eaf3ed;
    --background: #f3f6f4;
    --border: #dce6df;
    --text: #24352b;
    --muted: #69796f;
    --white: #fff;
    --danger: #a52a2a;
    --warning: #a66a00;
}

body {
    margin: 0;
    padding: 25px;
    background: var(--background);
    color: var(--text);
    font-family: Arial, sans-serif;
    line-height: 1.6;
}

.wrap {
    width: 100%;
    max-width: 1250px;
    margin: 0 auto;
}

/* -------------------------------------------------------
   HEADER / LOGO
------------------------------------------------------- */

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 16px;
    margin-bottom: 28px;
    padding: 10px 0 18px;
    border-bottom: 1px solid var(--border);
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
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 18px;
}

.topbar-links a {
    color: var(--primary);
    font-weight: bold;
    text-decoration: none;
    font-size: 14px;
}

.topbar-links a:hover {
    color: var(--primary-hover);
    text-decoration: underline;
}

.topbar-links .logout-link {
    color: var(--danger);
}

/* -------------------------------------------------------
   LANGUAGE SWITCHER
------------------------------------------------------- */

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
    color: var(--primary);
    text-decoration: none;
    font-size: 13px;
    font-weight: bold;
    white-space: nowrap;
    transition: color .25s ease;
}

.language-switcher a.active {
    color: #fff;
}

.language-switcher a:hover {
    text-decoration: none;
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
    background: var(--primary);
    box-shadow: 0 2px 5px #176b4330;
    transition: transform .25s ease;
}

.language-switcher.english::before {
    transform: translateX(100%);
}

/* -------------------------------------------------------
   PAGE INTRODUCTION
------------------------------------------------------- */

.page-intro {
    margin: 0 0 22px;
}

h1 {
    margin: 0 0 7px;
    color: var(--primary);
    font-size: 29px;
    line-height: 1.3;
}

.page-description {
    margin: 0;
    color: var(--muted);
    font-size: 15px;
}

/* -------------------------------------------------------
   SECONDARY NAVIGATION
------------------------------------------------------- */

.nav-secondary {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin: 0 0 20px;
}

.nav-secondary a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 9px 15px;
    border: 1px solid #cbd9ce;
    border-radius: 8px;
    background: #fff;
    color: var(--primary);
    font-size: 13px;
    font-weight: bold;
    text-decoration: none;
    transition: .2s ease;
}

.nav-secondary a:hover {
    background: var(--primary-light);
    border-color: var(--primary);
}

/* -------------------------------------------------------
   INFORMATION NOTICES
------------------------------------------------------- */

.notice {
    padding: 14px 17px;
    border: 1px solid #c8dfce;
    border-radius: 10px;
    background: #eaf5ed;
    color: #245d3b;
    margin: 13px 0;
    line-height: 1.7;
    font-size: 14px;
}

.notice.error {
    background: #fff0f0;
    border-color: #f0caca;
    color: #922;
}

.notice.warning {
    background: #fff8e8;
    border-color: #f0dfb4;
    color: #795500;
}

/* -------------------------------------------------------
   SECTION CARDS
------------------------------------------------------- */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 22px;
    margin: 18px 0;
    box-shadow: 0 3px 14px #00000008;
}

.card h2 {
    margin: 0 0 17px;
    padding-bottom: 12px;
    color: var(--primary);
    font-size: 21px;
    border-bottom: 1px solid #e5ece7;
}

.section-description {
    margin: -7px 0 17px;
    color: var(--muted);
    font-size: 13px;
}

/* -------------------------------------------------------
   TABLES
------------------------------------------------------- */

.table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid #e3ebe5;
    border-radius: 9px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 950px;
    background: #fff;
}

th,
td {
    text-align: left;
    padding: 13px 12px;
    border-bottom: 1px solid #e5ece7;
    vertical-align: top;
}

th {
    background: #f1f7f3;
    color: #244b34;
    white-space: nowrap;
    font-size: 13px;
}

td {
    line-height: 1.65;
    font-size: 13px;
}

tbody tr:last-child td {
    border-bottom: 0;
}

tbody tr:hover {
    background: #fbfdfb;
}

.muted {
    font-size: 12px;
    color: var(--muted);
    line-height: 1.6;
}

/* -------------------------------------------------------
   BUTTONS
------------------------------------------------------- */

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: var(--primary);
    color: #fff;
    border: 0;
    border-radius: 7px;
    padding: 10px 14px;
    cursor: pointer;
    font-weight: bold;
    font-size: 13px;
    text-decoration: none;
    transition: background .2s ease, transform .2s ease;
}

.btn:hover {
    background: var(--primary-hover);
}

.btn:active {
    transform: translateY(1px);
}

.btn-secondary {
    background: #52675a;
}

.btn-secondary:hover {
    background: #405447;
}

.btn-danger {
    background: #a52a2a;
}

.btn-danger:hover {
    background: #872020;
}

/* -------------------------------------------------------
   INPUTS
------------------------------------------------------- */

.field {
    display: block;
    width: 100%;
    padding: 11px 12px;
    border: 1px solid #cbd9ce;
    border-radius: 7px;
    margin: 7px 0;
    max-width: 260px;
    background: #fff;
    color: var(--text);
    font-size: 13px;
}

.field:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 3px #176b4318;
}

.inline {
    display: inline-block;
    margin: 3px;
}

.status {
    font-weight: bold;
    color: var(--primary);
}

.status-warning {
    font-weight: bold;
    color: var(--warning);
}

.status-error {
    font-weight: bold;
    color: var(--danger);
}

.action-form {
    min-width: 220px;
}

/* -------------------------------------------------------
   PAYOUT METHOD PREVIEW
------------------------------------------------------- */

.method-preview {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 48px;
    margin: 7px 0 10px;
    padding: 7px 9px;
    border: 1px solid #e5ece7;
    border-radius: 8px;
    background: #f9fbf9;
    color: var(--primary);
    font-weight: bold;
    font-size: 13px;
}

.method-preview img {
    width: 62px;
    height: 38px;
    object-fit: contain;
    border: 1px solid #e5ece7;
    border-radius: 5px;
    background: #fff;
    padding: 3px;
}

.method-history {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}

.method-history img {
    width: 48px;
    height: 32px;
    object-fit: contain;
    border: 1px solid #e5ece7;
    border-radius: 5px;
    background: #fff;
    padding: 3px;
    vertical-align: middle;
}

/* -------------------------------------------------------
   COMING SOON PAYMENT METHODS
------------------------------------------------------- */

.coming-soon-methods {
    display: flex;
    flex-wrap: wrap;
    gap: 13px;
    margin-top: 20px;
    padding-top: 17px;
    border-top: 1px solid #e5ece7;
}

.coming-soon-item {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    min-width: 220px;
    padding: 11px 13px;
    border: 1px solid #e5ece7;
    border-radius: 9px;
    background: #fafcfa;
    color: var(--muted);
    font-size: 12px;
    font-weight: bold;
}

.coming-soon-item img {
    width: 48px;
    height: 34px;
    object-fit: contain;
    border: 1px solid #e5ece7;
    border-radius: 5px;
    background: #fff;
    padding: 3px;
}

.coming-soon-label {
    color: var(--warning);
    font-weight: bold;
}

/* -------------------------------------------------------
   VERIFICATION DETAILS
------------------------------------------------------- */

.verification-actions {
    min-width: 270px;
}

.verification-actions form {
    margin: 8px 0;
}

.confirmation-box {
    margin-top: 9px;
    padding: 11px;
    border-radius: 8px;
    background: #f5f9f6;
    border: 1px solid #e1ebe4;
}

.ledger-details {
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid #e5ece7;
    line-height: 1.8;
}

/* -------------------------------------------------------
   ACCESSIBILITY AND RESPONSIVE DESIGN
------------------------------------------------------- */

button:focus-visible,
a:focus-visible,
select:focus-visible,
input:focus-visible {
    outline: 2px solid var(--primary);
    outline-offset: 3px;
}

@media (max-width: 850px) {
    body {
        padding: 18px;
    }

    .topbar {
        align-items: center;
    }

    .topbar-links {
        gap: 13px;
    }

    .card {
        padding: 17px;
    }
}

@media (max-width: 700px) {
    body {
        padding: 13px;
    }

    .topbar {
        justify-content: center;
        text-align: center;
        padding-bottom: 15px;
    }

    .logo img {
        width: 180px;
        height: 55px;
    }

    .topbar-links {
        justify-content: center;
        gap: 12px;
    }

    .language-switcher {
        margin: 3px auto;
    }

    .page-intro {
        text-align: center;
    }

    h1 {
        font-size: 23px;
    }

    .page-description {
        font-size: 13px;
    }

    .nav-secondary {
        justify-content: center;
    }

    .card {
        padding: 13px;
        border-radius: 11px;
    }

    .card h2 {
        font-size: 18px;
    }

    .coming-soon-methods {
        flex-direction: column;
    }

    .coming-soon-item {
        width: 100%;
    }
}
</style>

</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <section class="page-intro">

    </section>

    <div class="notice warning">
        <strong><?= $isBangla ? 'কমিশন নীতি' : 'Commission policy' ?></strong><br>
        <?= techPayEscape($ruleText) ?>
    </div>

    <div class="notice warning">
        <strong><?= $isBangla ? 'অনুমোদিত কমিশন' : 'Approved commission' ?></strong><br>
        <?= techPayEscape($approvedSnapshotNote) ?>
    </div>

    <div class="notice">
        <strong><?= $isBangla ? 'পেমেন্ট যাচাই প্রক্রিয়া' : 'Payout verification process' ?></strong><br>
        <?= techPayEscape(techPayText(
            'The admin records the payout, then the technician confirms Received or Not Received from My Earnings. The admin can only verify the technician response. If Not Received is verified, the commission returns to Approved for another payout attempt. Reconcile only after Verified Paid.',
            'অ্যাডমিন পেমেন্ট রেকর্ড করার পর টেকনিশিয়ান My Earnings থেকে Received অথবা Not Received নিশ্চিত করবেন। অ্যাডমিন শুধুমাত্র টেকনিশিয়ানের দেওয়া উত্তর যাচাই করতে পারবেন। Not Received যাচাই হলে কমিশন নতুন পেমেন্টের জন্য Approved অবস্থায় ফিরে যাবে। Verified Paid হওয়ার পরই Reconciled করুন।',
            $isBangla
        )) ?>
    </div>

    <?php if ($message !== ''): ?>
        <div class="notice"><?= techPayEscape($message) ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="notice error"><?= techPayEscape($error) ?></div>
    <?php endif; ?>


    <!-- ================================================
         PENDING / APPROVED COMMISSIONS
    ================================================= -->

    <section class="card">

        <h2><?= techPayEscape($openTitle) ?></h2>

        <p class="section-description">
            <?= techPayEscape(techPayText(
                'Review installation completion, customer confirmation and verified product payment before approving a commission.',
                'কমিশন অনুমোদনের আগে ইনস্টলেশন সম্পন্ন, কাস্টমারের নিশ্চিতকরণ এবং যাচাইকৃত পণ্যের পেমেন্ট পর্যালোচনা করুন।',
                $isBangla
            )) ?>
        </p>

        <?php if (!$openRows): ?>

            <p class="muted"><?= techPayEscape($noOpenRecords) ?></p>

        <?php else: ?>

            <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th><?= $isBangla ? 'টেকনিশিয়ান / ইনস্টলেশন' : 'Technician / Installation' ?></th>
                        <th><?= $isBangla ? 'কাস্টমার পেমেন্ট' : 'Customer product payment' ?></th>
                        <th><?= $isBangla ? 'কমিশন' : 'Commission' ?></th>
                        <th><?= $isBangla ? 'যোগ্যতা যাচাই' : 'Eligibility checks' ?></th>
                        <th><?= $isBangla ? 'স্ট্যাটাস / অ্যাকশন' : 'Status / Action' ?></th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($openRows as $r): ?>

                    <?php
                    $rowVerified = solarmanGetVerifiedOrderPayment(
                        $pdo,
                        (int)$r['order_id'],
                        false
                    );

                    $displayPaidAmount = !empty($rowVerified['eligible'])
                        ? round((float)$rowVerified['amount'], 2)
                        : 0.00;

                    $orderTotal = round((float)$r['total_price'], 2);

                    $technicianCompleted =
                        (string)$r['installation_status'] === 'Completed' &&
                        !empty($r['completed_at']);

                    $customerConfirmed = !empty($r['customer_confirmed_at']);

                    $assignmentMatches =
                        (int)$r['assigned_technician_id'] ===
                        (int)$r['technician_id'];

                    $paymentEligible = !empty($rowVerified['eligible']);

                    $snapshotValid = techPaySnapshotIsValid($r);

                    $snapshotMatchesCurrent =
                        $snapshotValid &&
                        $paymentEligible &&
                        abs(
                            round((float)$r['product_paid_amount'], 2) -
                            $displayPaidAmount
                        ) <= 0.01;

                    $approvalReady =
                        $paymentEligible &&
                        $technicianCompleted &&
                        $customerConfirmed &&
                        $assignmentMatches &&
                        $snapshotMatchesCurrent;

                    $verificationStatus = (string)($r['payout_verification_status'] ?? 'Not Required');

                    $payoutReady =
                        $snapshotValid &&
                        in_array($verificationStatus, ['Not Required', 'Verified Not Paid'], true);

                    $rowRule = techPayCommissionRuleLabel(
                        (string)($r['commission_rule'] ?? ''),
                        $isBangla
                    );
                    ?>

                    <tr>
                        <td>
                            <strong><?= techPayEscape($r['technician_name']) ?></strong>
                            <br>
                            <?= $isBangla ? 'ইনস্টলেশন' : 'Installation' ?>
                            #<?= (int)$r['installation_id'] ?>
                            <br>
                            <?= $isBangla ? 'অর্ডার' : 'Order' ?>
                            #<?= (int)$r['order_id'] ?>
                        </td>

                        <td>
                            <strong><?= techPayMoney($r['product_paid_amount']) ?></strong>
                            <br>
                            <span class="muted">
                                <?= $isBangla ? 'সংরক্ষিত কমিশন ভিত্তি' : 'Saved commission basis' ?>
                            </span>
                            <br>
                            <span class="muted">
                                <?= $isBangla ? 'অর্ডার মোট' : 'Order total' ?>:
                                <?= techPayMoney($orderTotal) ?>
                            </span>
                            <br>
                            <span class="muted">
                                <?= $isBangla ? 'বর্তমান যাচাইকৃত পেমেন্ট' : 'Currently verified payment' ?>:
                                <?= techPayMoney($displayPaidAmount) ?>
                            </span>
                        </td>

                        <td>
                            <strong><?= techPayMoney($r['earning_amount']) ?></strong>
                            <br>
                            <span class="muted"><?= techPayEscape($rowRule) ?></span>
                            <br>
                            <span class="muted">
                                <?= $isBangla ? 'সংরক্ষিত হার' : 'Saved rate' ?>:
                                <?= number_format((float)$r['commission_percentage'], 2) ?>%
                            </span>

                            <?php if (!$snapshotValid): ?>
                                <br>
                                <span class="status-error">
                                    <?= $isBangla ? 'সংরক্ষিত কমিশন তথ্য যাচাই করা যায়নি' : 'Saved commission snapshot is invalid' ?>
                                </span>
                            <?php endif; ?>
                        </td>

                        <td>
                            <div>
                                <?= $isBangla ? 'টেকনিশিয়ান' : 'Technician' ?>:

                                <?php if ($technicianCompleted): ?>
                                    <span class="status"><?= $isBangla ? 'সম্পন্ন' : 'Completed' ?></span>
                                <?php else: ?>
                                    <span class="status-warning">
                                        <?= techPayEscape($r['installation_status']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <div>
                                <?= $isBangla ? 'কাস্টমার' : 'Customer' ?>:

                                <?php if ($customerConfirmed): ?>
                                    <span class="status"><?= $isBangla ? 'নিশ্চিত' : 'Confirmed' ?></span>
                                <?php else: ?>
                                    <span class="status-warning">
                                        <?= $isBangla ? 'নিশ্চিত করেননি' : 'Not confirmed' ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <div>
                                <?= $isBangla ? 'সম্পূর্ণ পেমেন্ট' : 'Full payment' ?>:

                                <?php if ($paymentEligible): ?>
                                    <span class="status"><?= $isBangla ? 'যাচাইকৃত' : 'Verified' ?></span>
                                <?php else: ?>
                                    <span class="status-error">
                                        <?= $isBangla ? 'যাচাই অসম্পূর্ণ' : 'Not fully verified' ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <?php if ($r['payment_status'] === 'Pending' && !$assignmentMatches): ?>
                                <div class="status-error">
                                    <?= $isBangla ? 'টেকনিশিয়ান অ্যাসাইনমেন্টে অমিল' : 'Technician assignment mismatch' ?>
                                </div>
                            <?php endif; ?>

                            <?php if (
                                $r['payment_status'] === 'Pending' &&
                                $snapshotValid &&
                                $paymentEligible &&
                                !$snapshotMatchesCurrent
                            ): ?>
                                <div class="status-error">
                                    <?= $isBangla ? 'সংরক্ষিত কমিশন ভিত্তি ও বর্তমান পেমেন্টে অমিল' : 'Saved snapshot does not match current verified payment' ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($r['payment_status'] === 'Approved'): ?>
                                <div class="muted">
                                    <?= $isBangla
                                        ? 'অনুমোদিত কমিশন মূল টেকনিশিয়ানের জন্য সংরক্ষিত।'
                                        : 'Approved commission remains payable to its originally recorded technician.' ?>
                                </div>

                                <?php if (!$assignmentMatches): ?>
                                    <div class="status-warning">
                                        <?= $isBangla
                                            ? 'ইনস্টলেশন পুনরায় অ্যাসাইন করা হয়েছে। এই কমিশন মূল টেকনিশিয়ানেরই থাকবে।'
                                            : 'Installation reassigned. This commission remains with the original technician.' ?>
                                    </div>
                                <?php endif; ?>

                                <?php if ($verificationStatus === 'Verified Not Paid'): ?>
                                    <div class="status-error">
                                        <?= $isBangla
                                            ? 'আগের পেমেন্ট না পাওয়া হিসেবে যাচাই হয়েছে। নতুন পেমেন্ট করা যাবে।'
                                            : 'Previous payout was verified as not received. A new payout can be recorded.' ?>
                                    </div>

                                    <div class="ledger-details muted">
                                        <?= $isBangla ? 'আগের পেমেন্ট' : 'Previous attempt' ?>:
                                        <?= techPayMoney($r['previous_payment_amount']) ?>
                                        <br>
                                        <?= techPayEscape(techPayMethodLabel(
                                            (string)($r['previous_payment_method'] ?? ''),
                                            $isBangla
                                        )) ?>
                                        <br>
                                        <?= techPayEscape($r['previous_transaction_reference'] ?: '—') ?>
                                        <br>
                                        <?= techPayEscape($r['previous_paid_at'] ?: '—') ?>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>

                        <td>
                            <strong><?= techPayEscape($r['payment_status']) ?></strong>

                            <?php if ($r['payment_status'] === 'Pending'): ?>

                                <?php if ($approvalReady): ?>

                                    <form
                                        method="post"
                                        class="inline"
                                        action="technician_payments.php?lang=<?= rawurlencode($lang) ?>"
                                        onsubmit="return confirm('<?= techPayEscape(techPayText(
                                            'Approve this saved technician commission snapshot?',
                                            'এই সংরক্ষিত টেকনিশিয়ান কমিশন অনুমোদন করবেন?',
                                            $isBangla
                                        )) ?>')"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?= techPayEscape($csrf) ?>">
                                        <input type="hidden" name="earning_id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="action" value="approve">

                                        <button class="btn" type="submit">
                                            <?= $isBangla ? 'কমিশন অনুমোদন' : 'Approve commission' ?>
                                        </button>
                                    </form>

                                <?php else: ?>

                                    <span class="status-warning">
                                        <?= $isBangla
                                            ? 'অনুমোদনের যোগ্য নয় অথবা পর্যালোচনা প্রয়োজন'
                                            : 'Not eligible for approval or requires review' ?>
                                    </span>

                                <?php endif; ?>

                            <?php elseif ($r['payment_status'] === 'Approved'): ?>

                                <?php if ($payoutReady): ?>

                                    <form
                                        method="post"
                                        class="action-form"
                                        action="technician_payments.php?lang=<?= rawurlencode($lang) ?>"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?= techPayEscape($csrf) ?>">
                                        <input type="hidden" name="earning_id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="action" value="pay">

                                        <label class="muted" for="payout_method_<?= (int)$r['id'] ?>">
                                            <?= $isBangla ? 'পেমেন্ট পদ্ধতি' : 'Payout method' ?>
                                        </label>

                                        <select
                                            class="field payout-method-select"
                                            id="payout_method_<?= (int)$r['id'] ?>"
                                            name="payment_method"
                                            required
                                            data-preview="payout_preview_<?= (int)$r['id'] ?>"
                                        >
                                            <option value="">
                                                <?= $isBangla ? 'পেমেন্ট পদ্ধতি নির্বাচন করুন' : 'Select payout method' ?>
                                            </option>
                                            <option value="Cash"><?= $isBangla ? 'নগদ' : 'Cash' ?></option>
                                            <option value="bKash">bKash</option>
                                            <option value="Nagad">Nagad</option>
                                            <option value="Rocket">Rocket</option>
                                            <option value="Bank Transfer">
                                                <?= $isBangla ? 'ব্যাংক ট্রান্সফার' : 'Bank Transfer' ?>
                                            </option>
                                        </select>

                                        <div class="method-preview" id="payout_preview_<?= (int)$r['id'] ?>">
                                            <img
                                                src="/SolarMan/assets/images/payment-methods/cod.png"
                                                alt=""
                                                hidden
                                            >
                                            <span>
                                                <?= $isBangla ? 'পেমেন্ট পদ্ধতি নির্বাচন করুন' : 'Choose a payout method' ?>
                                            </span>
                                        </div>

                                        <input
                                            class="field"
                                            name="transaction_reference"
                                            maxlength="150"
                                            placeholder="<?= techPayEscape($isBangla ? 'ট্রানজেকশন / রেফারেন্স নম্বর' : 'Transaction/reference number') ?>"
                                        >

                                        <input
                                            class="field"
                                            name="payment_note"
                                            maxlength="2000"
                                            placeholder="<?= techPayEscape($isBangla ? 'নোট (ঐচ্ছিক)' : 'Note (optional)') ?>"
                                        >

                                        <button
                                            class="btn"
                                            type="submit"
                                            onclick="return confirm('<?= techPayEscape(techPayText(
                                                'Record the full approved technician payout? The technician must confirm receipt before admin verification.',
                                                'সম্পূর্ণ অনুমোদিত টেকনিশিয়ান পেমেন্ট রেকর্ড করবেন? অ্যাডমিন যাচাইয়ের আগে টেকনিশিয়ানকে পেমেন্ট পাওয়া নিশ্চিত করতে হবে।',
                                                $isBangla
                                            )) ?>')"
                                        >
                                            <?= $isBangla ? 'সম্পূর্ণ পেমেন্ট রেকর্ড' : 'Record full payout' ?>
                                        </button>
                                    </form>

                                    <p class="muted">
                                        <?= $isBangla ? 'সংরক্ষিত অনুমোদিত পেমেন্ট' : 'Saved approved payout' ?>:
                                        <strong><?= techPayMoney($r['earning_amount']) ?></strong>
                                    </p>

                                <?php else: ?>

                                    <span class="status-warning">
                                        <?= $isBangla
                                            ? 'সংরক্ষিত কমিশন তথ্য যাচাই করুন।'
                                            : 'Review the saved commission snapshot before payout.' ?>
                                    </span>

                                <?php endif; ?>

                            <?php endif; ?>
                        </td>
                    </tr>

                <?php endforeach; ?>

                </tbody>
            </table>
            </div>

            <div class="coming-soon-methods">

                <div class="coming-soon-item">
                    <img
                        src="/SolarMan/assets/images/payment-methods/gpay.png"
                        alt="Google Pay"
                    >
                    <span>
                        Google Pay —
                        <span class="coming-soon-label"><?= techPayEscape($comingSoonText) ?></span>
                    </span>
                </div>

                <div class="coming-soon-item">
                    <img
                        src="/SolarMan/assets/images/payment-methods/card.png"
                        alt="Debit / Credit Card"
                    >
                    <span>
                        <?= $isBangla ? 'ডেবিট / ক্রেডিট কার্ড' : 'Debit / Credit Card' ?> —
                        <span class="coming-soon-label"><?= techPayEscape($comingSoonText) ?></span>
                    </span>
                </div>

            </div>

        <?php endif; ?>

    </section>


    <!-- ================================================
         PAID COMMISSIONS AND PAYOUT VERIFICATION
    ================================================= -->

    <section class="card">

        <h2><?= techPayEscape($paidTitle) ?></h2>

        <p class="section-description">
            <?= techPayEscape(techPayText(
                'Review recorded payout details, technician confirmation and the admin verification result.',
                'রেকর্ড করা পেমেন্টের তথ্য, টেকনিশিয়ানের নিশ্চিতকরণ এবং অ্যাডমিন যাচাইয়ের ফলাফল পর্যালোচনা করুন।',
                $isBangla
            )) ?>
        </p>

        <?php if (!$paidRows): ?>

            <p class="muted"><?= techPayEscape($noPaidRecords) ?></p>

        <?php else: ?>

            <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th><?= $isBangla ? 'টেকনিশিয়ান / ইনস্টলেশন' : 'Technician / Installation' ?></th>
                        <th><?= $isBangla ? 'পণ্যের পেমেন্ট' : 'Product amount' ?></th>
                        <th><?= $isBangla ? 'অনুমোদিত কমিশন' : 'Approved commission' ?></th>
                        <th><?= $isBangla ? 'পেমেন্টের পরিমাণ / পদ্ধতি' : 'Payout amount / method' ?></th>
                        <th><?= $isBangla ? 'রেফারেন্স / নোট' : 'Reference / Note' ?></th>
                        <th><?= $isBangla ? 'টেকনিশিয়ানের নিশ্চিতকরণ / অ্যাডমিন যাচাই' : 'Technician confirmation / Admin verification' ?></th>
                        <th><?= $isBangla ? 'রেকর্ডের তথ্য' : 'Recorded details' ?></th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($paidRows as $r): ?>

                    <?php
                    $hasLedger = !empty($r['ledger_id']);

                    $actualPayoutAmount = $hasLedger
                        ? $r['ledger_amount']
                        : $r['main_payment_amount'];

                    $actualPaymentMethod = $hasLedger
                        ? $r['ledger_payment_method']
                        : $r['main_payment_method'];

                    $actualReference = $hasLedger
                        ? $r['ledger_transaction_reference']
                        : $r['main_transaction_reference'];

                    $actualNote = $hasLedger
                        ? $r['ledger_payment_note']
                        : $r['main_payment_note'];

                    $actualRecordedAt = $hasLedger
                        ? $r['ledger_recorded_at']
                        : $r['main_paid_at'];

                    $methodImage = techPayMethodImage((string)($actualPaymentMethod ?? ''));

                    $methodLabel = techPayMethodLabel(
                        (string)($actualPaymentMethod ?? ''),
                        $isBangla
                    );

                    $verificationStatus = (string)($r['payout_verification_status'] ?? 'Not Required');
                    $technicianConfirmation = (string)($r['technician_confirmation_status'] ?? '');
                    $ledgerAdminVerification = (string)($r['ledger_admin_verification_status'] ?? '');

                    $canVerifyReceived =
                        $hasLedger &&
                        $verificationStatus === 'Unverified' &&
                        $technicianConfirmation === 'Received' &&
                        $ledgerAdminVerification === '';

                    $canVerifyNotReceived =
                        $hasLedger &&
                        $verificationStatus === 'Unverified' &&
                        $technicianConfirmation === 'Not Received' &&
                        $ledgerAdminVerification === '';

                    $canReconcile =
                        $hasLedger &&
                        $verificationStatus === 'Verified Paid' &&
                        $technicianConfirmation === 'Received' &&
                        $ledgerAdminVerification === 'Verified Paid';
                    ?>

                    <tr>
                        <td>
                            <strong><?= techPayEscape($r['technician_name']) ?></strong>
                            <br>
                            <?= $isBangla ? 'ইনস্টলেশন' : 'Installation' ?>
                            #<?= (int)$r['installation_id'] ?>
                        </td>

                        <td>
                            <?= techPayMoney($r['product_paid_amount']) ?>
                            <br>
                            <span class="muted">
                                <?= techPayEscape(techPayCommissionRuleLabel(
                                    (string)($r['commission_rule'] ?? ''),
                                    $isBangla
                                )) ?>
                            </span>
                        </td>

                        <td>
                            <strong><?= techPayMoney($r['earning_amount']) ?></strong>
                            <br>
                            <span class="muted">
                                <?= $isBangla ? 'সংরক্ষিত হার' : 'Saved rate' ?>:
                                <?= number_format((float)$r['commission_percentage'], 2) ?>%
                            </span>
                        </td>

                        <td>
                            <strong><?= techPayMoney($actualPayoutAmount) ?></strong>
                            <br>
                            <span class="method-history">
                                <?php if ($methodImage !== ''): ?>
                                    <img
                                        src="<?= techPayEscape($methodImage) ?>"
                                        alt="<?= techPayEscape($methodLabel) ?>"
                                    >
                                <?php endif; ?>
                                <?= techPayEscape($methodLabel) ?>
                            </span>
                        </td>

                        <td>
                            <?= techPayEscape($actualReference ?: '—') ?>

                            <?php if (!empty($actualNote)): ?>
                                <div class="ledger-details muted">
                                    <strong><?= $isBangla ? 'নোট' : 'Note' ?>:</strong>
                                    <?= nl2br(techPayEscape($actualNote)) ?>
                                </div>
                            <?php endif; ?>
                        </td>

                        <td class="verification-actions">
                            <strong>
                                <?= techPayEscape(techPayVerificationLabel(
                                    $verificationStatus,
                                    $isBangla
                                )) ?>
                            </strong>

                            <?php if (!$hasLedger): ?>

                                <div class="confirmation-box">
                                    <span class="status-warning">
                                        <?= $isBangla
                                            ? 'পুরোনো পেমেন্ট: লেজার প্রচেষ্টা নেই, তাই টেকনিশিয়ানের নিশ্চিতকরণ যাচাই করা যাবে না।'
                                            : 'Legacy payout: no ledger attempt exists, so technician confirmation cannot be verified.' ?>
                                    </span>
                                </div>

                            <?php else: ?>

                                <div class="confirmation-box">
                                    <strong>
                                        <?= $isBangla ? 'টেকনিশিয়ানের উত্তর' : 'Technician response' ?>:
                                    </strong>
                                    <br>

                                    <?php if ($technicianConfirmation === 'Received'): ?>
                                        <span class="status">
                                            <?= techPayEscape(techPayTechnicianConfirmationLabel(
                                                'Received',
                                                $isBangla
                                            )) ?>
                                        </span>
                                    <?php elseif ($technicianConfirmation === 'Not Received'): ?>
                                        <span class="status-error">
                                            <?= techPayEscape(techPayTechnicianConfirmationLabel(
                                                'Not Received',
                                                $isBangla
                                            )) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="status-warning">
                                            <?= $isBangla
                                                ? 'টেকনিশিয়ান এখনো উত্তর দেননি'
                                                : 'Technician has not responded yet' ?>
                                        </span>
                                    <?php endif; ?>

                                    <?php if (!empty($r['technician_confirmed_at'])): ?>
                                        <br>
                                        <span class="muted">
                                            <?= techPayEscape($r['technician_confirmed_at']) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <?php if ($canVerifyReceived): ?>

                                    <form
                                        method="post"
                                        action="technician_payments.php?lang=<?= rawurlencode($lang) ?>"
                                        onsubmit="return confirm('<?= techPayEscape(techPayText(
                                            'The technician confirmed receipt. Verify this payout as Verified Paid?',
                                            'টেকনিশিয়ান পেমেন্ট পাওয়া নিশ্চিত করেছেন। এই পেমেন্ট Verified Paid হিসেবে যাচাই করবেন?',
                                            $isBangla
                                        )) ?>')"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?= techPayEscape($csrf) ?>">
                                        <input type="hidden" name="earning_id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="action" value="verify_paid">

                                        <button type="submit" class="btn">
                                            <?= $isBangla ? 'প্রাপ্তি যাচাই করুন' : 'Verify Received' ?>
                                        </button>
                                    </form>

                                <?php elseif ($canVerifyNotReceived): ?>

                                    <form
                                        method="post"
                                        action="technician_payments.php?lang=<?= rawurlencode($lang) ?>"
                                        onsubmit="return confirm('<?= techPayEscape(techPayText(
                                            'The technician reported not receiving this payout. Verify as Verified Not Paid and return the commission to Approved?',
                                            'টেকনিশিয়ান পেমেন্ট পাননি বলে জানিয়েছেন। Verified Not Paid হিসেবে যাচাই করে কমিশন Approved অবস্থায় ফেরত দেবেন?',
                                            $isBangla
                                        )) ?>')"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?= techPayEscape($csrf) ?>">
                                        <input type="hidden" name="earning_id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="action" value="verify_failed">

                                        <button type="submit" class="btn btn-danger">
                                            <?= $isBangla ? 'না পাওয়া যাচাই করুন' : 'Verify Not Received' ?>
                                        </button>
                                    </form>

                                <?php elseif ($canReconcile): ?>

                                    <form
                                        method="post"
                                        action="technician_payments.php?lang=<?= rawurlencode($lang) ?>"
                                        onsubmit="return confirm('<?= techPayEscape(techPayText(
                                            'Confirm that the payout records have been checked and reconciled?',
                                            'পেমেন্টের রেকর্ড পরীক্ষা করে হিসাব মেলানো হয়েছে বলে নিশ্চিত করবেন?',
                                            $isBangla
                                        )) ?>')"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?= techPayEscape($csrf) ?>">
                                        <input type="hidden" name="earning_id" value="<?= (int)$r['id'] ?>">
                                        <input type="hidden" name="action" value="reconcile">

                                        <button type="submit" class="btn btn-secondary">
                                            <?= $isBangla ? 'হিসাব মিলানো হয়েছে' : 'Mark Reconciled' ?>
                                        </button>
                                    </form>

                                <?php elseif ($verificationStatus === 'Reconciled'): ?>

                                    <span class="status">
                                        <?= $isBangla ? 'যাচাই ও হিসাব সম্পন্ন' : 'Verified and reconciled' ?>
                                    </span>

                                <?php elseif ($verificationStatus === 'Verified Paid'): ?>

                                    <span class="status-warning">
                                        <?= $isBangla
                                            ? 'পেমেন্ট যাচাইকৃত। সর্বশেষ প্রচেষ্টার হিসাব মিলানোর অবস্থা পরীক্ষা করুন।'
                                            : 'Payout is verified. Check the latest attempt reconciliation state.' ?>
                                    </span>

                                <?php elseif ($verificationStatus === 'Unverified'): ?>

                                    <span class="status-warning">
                                        <?= $isBangla
                                            ? 'অ্যাডমিন যাচাইয়ের আগে টেকনিশিয়ানের উত্তর প্রয়োজন।'
                                            : 'Technician response is required before admin verification.' ?>
                                    </span>

                                <?php endif; ?>

                                <?php if ($ledgerAdminVerification !== ''): ?>
                                    <div class="ledger-details muted">
                                        <strong>
                                            <?= $isBangla ? 'অ্যাডমিন যাচাই' : 'Admin verification' ?>:
                                        </strong>
                                        <?= techPayEscape(techPayVerificationLabel(
                                            $ledgerAdminVerification,
                                            $isBangla
                                        )) ?>

                                        <?php if (!empty($r['admin_verified_at'])): ?>
                                            <br>
                                            <?= techPayEscape($r['admin_verified_at']) ?>
                                        <?php endif; ?>

                                        <?php if (!empty($r['verified_by_name'])): ?>
                                            <br>
                                            <?= $isBangla ? 'যাচাই করেছেন' : 'Verified by' ?>:
                                            <?= techPayEscape($r['verified_by_name']) ?>
                                        <?php endif; ?>

                                        <?php if (!empty($r['admin_reconciled_at'])): ?>
                                            <br>
                                            <?= $isBangla ? 'হিসাব মিলিয়েছেন' : 'Reconciled by' ?>:
                                            <?= techPayEscape($r['reconciled_by_name'] ?: '—') ?>
                                            <br>
                                            <?= techPayEscape($r['admin_reconciled_at']) ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>

                            <?php endif; ?>
                        </td>

                        <td>
                            <?= techPayEscape($actualRecordedAt ?: '—') ?>

                            <div class="ledger-details muted">

                                <?php if ($hasLedger): ?>

                                    <span class="status">
                                        <?= $isBangla ? 'লেনদেন লেজার থেকে' : 'Transaction ledger' ?>
                                    </span>

                                    <br>

                                    <?= $isBangla ? 'রেকর্ড করেছেন' : 'Recorded by' ?>:
                                    <?= techPayEscape($r['recorded_by_name'] ?: '—') ?>

                                    <br>

                                    <?= $isBangla ? 'লেনদেন আইডি' : 'Transaction ID' ?>:
                                    <?= (int)$r['ledger_id'] ?>

                                <?php else: ?>

                                    <span class="status-warning">
                                        <?= $isBangla
                                            ? 'পুরোনো পেমেন্ট রেকর্ড — লেজার এন্ট্রি পাওয়া যায়নি'
                                            : 'Legacy payment record — no ledger entry found' ?>
                                    </span>

                                <?php endif; ?>

                            </div>
                        </td>
                    </tr>

                <?php endforeach; ?>

                </tbody>
            </table>
            </div>

        <?php endif; ?>

    </section>

</main>

<script>
(function () {
    "use strict";

    const methodImages = {
        "Cash": {
            image: "/SolarMan/assets/images/payment-methods/cod.png",
            labelEn: "Cash",
            labelBn: "নগদ"
        },
        "bKash": {
            image: "/SolarMan/assets/images/payment-methods/bkash.png",
            labelEn: "bKash",
            labelBn: "বিকাশ"
        },
        "Nagad": {
            image: "/SolarMan/assets/images/payment-methods/nagad.png",
            labelEn: "Nagad",
            labelBn: "নগদ"
        },
        "Rocket": {
            image: "/SolarMan/assets/images/payment-methods/rocket.png",
            labelEn: "Rocket",
            labelBn: "রকেট"
        },
        "Bank Transfer": {
            image: "/SolarMan/assets/images/payment-methods/cod.png",
            labelEn: "Bank Transfer",
            labelBn: "ব্যাংক ট্রান্সফার"
        }
    };

    const isBangla = document.documentElement.lang === "bn";

    document.querySelectorAll(".payout-method-select").forEach(function (select) {
        select.addEventListener("change", function () {
            const previewId = select.getAttribute("data-preview");
            const preview = document.getElementById(previewId);

            if (!preview) {
                return;
            }

            const image = preview.querySelector("img");
            const label = preview.querySelector("span");
            const selected = methodImages[select.value];

            if (!selected) {
                image.hidden = true;
                label.textContent = isBangla
                    ? "পেমেন্ট পদ্ধতি নির্বাচন করুন"
                    : "Choose a payout method";
                return;
            }

            image.src = selected.image;
            image.alt = isBangla ? selected.labelBn : selected.labelEn;
            image.hidden = false;

            label.textContent = isBangla
                ? selected.labelBn
                : selected.labelEn;
        });
    });
})();
</script>

</body>
</html>
