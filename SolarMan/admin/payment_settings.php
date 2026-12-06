<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/payment_config.php';

$lang = $_SESSION['lang'] ?? 'en';

if (empty($_SESSION['payment_settings_csrf'])) {
    $_SESSION['payment_settings_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['payment_settings_csrf'];
$message = '';
$error = '';

$methods = [
    'bkash' => 'bKash',
    'nagad' => 'Nagad',
    'rocket' => 'Rocket',
    'bank_transfer' => 'Bank Transfer',
    'card' => 'Debit / Credit Card',
    'upay' => 'upay'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $token = $_POST['csrf_token'] ?? '';

        if (!is_string($token) || !hash_equals($csrf, $token)) {
            throw new RuntimeException('Invalid security token.');
        }

        $code = (string)($_POST['method_code'] ?? '');

        if (!isset($methods[$code])) {
            throw new RuntimeException('Invalid payment method.');
        }

        /*
         * Gateway processing is intentionally disabled.
         * All currently supported payment methods must use manual verification.
         */
        $mode = (string)($_POST['mode'] ?? 'manual');

        if ($mode !== 'manual') {
            throw new RuntimeException(
                'Gateway payments are currently disabled. Use manual payment verification.'
            );
        }

        $enabled = isset($_POST['enabled']) ? 1 : 0;

        if ($code === 'card' && $enabled) {
            throw new RuntimeException(
                'Card payments cannot be enabled until a real provider-specific gateway integration has been installed and tested.'
            );
        }

        $merchant = trim((string)($_POST['merchant_account'] ?? ''));
        $bankName = trim((string)($_POST['bank_name'] ?? ''));
        $accountName = trim((string)($_POST['account_name'] ?? ''));
        $branch = trim((string)($_POST['branch_name'] ?? ''));
        $accountNumber = trim((string)($_POST['account_number'] ?? ''));
        $instructions = trim((string)($_POST['instructions'] ?? ''));

        if (
            $enabled &&
            in_array($code, ['bkash', 'nagad', 'rocket', 'upay'], true) &&
            $merchant === ''
        ) {
            throw new RuntimeException(
                'Enter the merchant wallet number before enabling this manual payment method.'
            );
        }

        if (
            $enabled &&
            $code === 'bank_transfer' &&
            ($bankName === '' || $accountName === '' || $accountNumber === '')
        ) {
            throw new RuntimeException(
                'Enter bank name, account name and account number before enabling bank transfer.'
            );
        }

        /*
         * Gateway credentials may be stored for future integration.
         * Saving credentials does not enable gateway processing.
         */
        $provider = trim((string)($_POST['gateway_provider'] ?? ''));
        $merchantId = trim((string)($_POST['merchant_id'] ?? ''));
        $apiKey = trim((string)($_POST['api_key'] ?? ''));
        $apiSecret = trim((string)($_POST['api_secret'] ?? ''));
        $callbackSecret = trim((string)($_POST['callback_secret'] ?? ''));

        if (mb_strlen($instructions) > 2000) {
            throw new RuntimeException('Instructions are too long.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT
                api_key_encrypted,
                api_secret_encrypted,
                callback_secret_encrypted
             FROM payment_method_settings
             WHERE method_code = ?
             LIMIT 1
             FOR UPDATE'
        );

        $stmt->execute([$code]);

        $old = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $keyEnc = $apiKey !== ''
            ? solarmanEncryptPaymentSecret($apiKey)
            : ($old['api_key_encrypted'] ?? null);

        $secretEnc = $apiSecret !== ''
            ? solarmanEncryptPaymentSecret($apiSecret)
            : ($old['api_secret_encrypted'] ?? null);

        $callbackEnc = $callbackSecret !== ''
            ? solarmanEncryptPaymentSecret($callbackSecret)
            : ($old['callback_secret_encrypted'] ?? null);

        $save = $pdo->prepare(
            'UPDATE payment_method_settings
             SET
                enabled = ?,
                mode = ?,
                merchant_account = ?,
                bank_name = ?,
                account_name = ?,
                branch_name = ?,
                account_number = ?,
                instructions = ?,
                gateway_provider = ?,
                merchant_id = ?,
                api_key_encrypted = ?,
                api_secret_encrypted = ?,
                callback_secret_encrypted = ?
             WHERE method_code = ?'
        );

        $save->execute([
            $enabled,
            'manual',
            $merchant !== '' ? $merchant : null,
            $bankName !== '' ? $bankName : null,
            $accountName !== '' ? $accountName : null,
            $branch !== '' ? $branch : null,
            $accountNumber !== '' ? $accountNumber : null,
            $instructions !== '' ? $instructions : null,
            $provider !== '' ? $provider : null,
            $merchantId !== '' ? $merchantId : null,
            $keyEnc,
            $secretEnc,
            $callbackEnc,
            $code
        ]);

        $pdo->commit();

        $message = 'Payment settings saved. Manual verification is enabled; gateway processing remains disabled.';

        $_SESSION['payment_settings_csrf'] = bin2hex(random_bytes(32));
        $csrf = $_SESSION['payment_settings_csrf'];

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('SolarMan payment settings: ' . $e->getMessage());

        $error = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to save payment settings.';
    }
}

$stmt = $pdo->query(
    'SELECT * FROM payment_method_settings ORDER BY id'
);

$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$byCode = [];

foreach ($rows as $row) {
    $byCode[$row['method_code']] = $row;
}

function paymentSettingsEscape($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

?>
<!doctype html>
<html lang="<?= $lang === 'bn' ? 'bn' : 'en' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payment Settings | SolarMan</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #f3f6f4;
            color: #24352b;
            font-family: Arial, sans-serif;
        }

        .wrap {
            max-width: 1050px;
            margin: 30px auto;
            padding: 0 16px;
        }

        h1 {
            color: #176b43;
        }

        .notice {
            padding: 12px 15px;
            border-radius: 9px;
            background: #e5f3e9;
            margin: 12px 0;
        }

        .error {
            background: #ffeded;
            color: #922;
        }

        .method {
            background: white;
            border: 1px solid #dce6df;
            border-radius: 14px;
            padding: 20px;
            margin: 15px 0;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }

        .field label {
            display: block;
            font-weight: 700;
            font-size: 13px;
            margin-bottom: 5px;
        }

        .field input,
        .field textarea,
        .field select {
            width: 100%;
            padding: 10px;
            border: 1px solid #cbd9ce;
            border-radius: 8px;
            font: inherit;
        }

        .field textarea {
            min-height: 70px;
        }

        .check {
            display: flex;
            gap: 9px;
            align-items: center;
            margin: 12px 0;
        }

        .btn {
            background: #176b43;
            color: #fff;
            border: 0;
            border-radius: 8px;
            padding: 11px 17px;
            font-weight: bold;
            cursor: pointer;
        }

        .muted {
            color: #69796f;
            font-size: 13px;
        }

        .nav {
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
        }

        a {
            color: #176b43;
            font-weight: bold;
        }

        .gateway-notice {
            padding: 14px;
            border-radius: 9px;
            background: #fff4dc;
            border: 1px solid #ead8a9;
            color: #70551b;
            margin: 15px 0;
            line-height: 1.6;
        }

        @media (max-width: 650px) {
            .grid {
                grid-template-columns: 1fr;
            }
        }
    </style>

</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

<main class="wrap">



    <div class="gateway-notice">
        <strong>Gateway integration is currently disabled.</strong>
        bKash, Nagad, Rocket, upay and bank transfer must use manual payment verification.
        Gateway credentials can be saved for future integration, but they cannot activate
        automatic payment processing. Card payments remain disabled.
    </div>

    <?php if ($message): ?>
        <div class="notice">
            <?= paymentSettingsEscape($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="notice error">
            <?= paymentSettingsEscape($error) ?>
        </div>
    <?php endif; ?>

    <?php foreach ($methods as $code => $name): ?>

        <?php
        $r = $byCode[$code] ?? [
            'enabled' => 0,
            'mode' => 'manual'
        ];
        ?>

        <form class="method" method="post">

            <h2><?= paymentSettingsEscape($name) ?></h2>

            <input
                type="hidden"
                name="csrf_token"
                value="<?= paymentSettingsEscape($csrf) ?>"
            >

            <input
                type="hidden"
                name="method_code"
                value="<?= paymentSettingsEscape($code) ?>"
            >

            <label class="check">
                <input
                    type="checkbox"
                    name="enabled"
                    value="1"
                    <?= !empty($r['enabled']) ? 'checked' : '' ?>
                    <?= $code === 'card' ? 'disabled' : '' ?>
                >

                Enable this payment method
            </label>

            <input
                type="hidden"
                name="mode"
                value="manual"
            >

            <p class="muted">
                Payment mode: <strong>Manual verification only</strong>
            </p>

            <div class="grid">

                <div class="field">
                    <label>Merchant account / wallet number</label>
                    <input
                        name="merchant_account"
                        value="<?= paymentSettingsEscape($r['merchant_account'] ?? '') ?>"
                    >
                </div>

                <div class="field">
                    <label>Bank name</label>
                    <input
                        name="bank_name"
                        value="<?= paymentSettingsEscape($r['bank_name'] ?? '') ?>"
                    >
                </div>

                <div class="field">
                    <label>Account name</label>
                    <input
                        name="account_name"
                        value="<?= paymentSettingsEscape($r['account_name'] ?? '') ?>"
                    >
                </div>

                <div class="field">
                    <label>Branch</label>
                    <input
                        name="branch_name"
                        value="<?= paymentSettingsEscape($r['branch_name'] ?? '') ?>"
                    >
                </div>

                <div class="field">
                    <label>Bank account number</label>
                    <input
                        name="account_number"
                        value="<?= paymentSettingsEscape($r['account_number'] ?? '') ?>"
                    >
                </div>

                <div class="field">
                    <label>Gateway provider (future integration)</label>
                    <input
                        name="gateway_provider"
                        value="<?= paymentSettingsEscape($r['gateway_provider'] ?? '') ?>"
                        placeholder="Provider name"
                    >
                </div>

                <div class="field">
                    <label>Gateway merchant ID (future integration)</label>
                    <input
                        name="merchant_id"
                        value="<?= paymentSettingsEscape($r['merchant_id'] ?? '') ?>"
                    >
                </div>

                <div class="field">
                    <label>API key (leave blank to keep existing)</label>
                    <input
                        type="password"
                        name="api_key"
                        autocomplete="new-password"
                    >
                </div>

                <div class="field">
                    <label>API secret (leave blank to keep existing)</label>
                    <input
                        type="password"
                        name="api_secret"
                        autocomplete="new-password"
                    >
                </div>

                <div class="field">
                    <label>Callback secret (leave blank to keep existing)</label>
                    <input
                        type="password"
                        name="callback_secret"
                        autocomplete="new-password"
                    >
                </div>

                <div class="field">
                    <label>Customer instructions</label>
                    <textarea name="instructions"><?= paymentSettingsEscape($r['instructions'] ?? '') ?></textarea>
                </div>

            </div>

            <p class="muted">
                Secret encryption requires SOLARMAN_PAYMENT_ENCRYPTION_KEY
                in the server environment. Never put gateway secrets in public PHP files.
                Saving gateway credentials does not enable gateway payments.
            </p>

            <button class="btn" type="submit">
                Save <?= paymentSettingsEscape($name) ?> Settings
            </button>

        </form>

    <?php endforeach; ?>

</main>

</body>
</html>
