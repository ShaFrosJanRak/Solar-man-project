<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/db.php';

$lang = $_SESSION['lang'] ?? 'en';

$stmt = $pdo->query("
    SELECT
        id,
        user_id,
        customer_name,
        total_price,
        payment_method,
        payment_status,
        verified_paid_amount,
        paid_at,
        created_at
    FROM orders
    ORDER BY id DESC
    LIMIT 200
");

$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

function managePaymentEscape($v): string
{
    return htmlspecialchars(
        (string)($v ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function managePaymentMoney($v): string
{
    return '৳' . number_format((float)$v, 2);
}

?>
<!doctype html>
<html lang="<?= $lang === 'bn' ? 'bn' : 'en' ?>">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Payment Overview | SolarMan</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            background: #f3f6f4;
            color: #24352b;
            font-family: Arial, sans-serif;
        }

        .wrap {
            max-width: 1150px;
            margin: auto;
            padding: 25px;
        }

        a {
            color: #176b43;
            font-weight: bold;
        }

        .card {
            background: #fff;
            border: 1px solid #dce6df;
            border-radius: 12px;
            padding: 18px;
            margin: 18px 0;
            overflow: auto;
        }

        .note {
            padding: 13px;
            background: #e7f2e9;
            border-radius: 9px;
            line-height: 1.5;
        }

        table {
            border-collapse: collapse;
            width: 100%;
            min-width: 750px;
        }

        th,
        td {
            padding: 11px;
            text-align: left;
            border-bottom: 1px solid #e5ece7;
        }

        th {
            background: #f4f8f5;
        }

        h1 {
            color: #176b43;
        }

        .muted {
            font-size: 13px;
            color: #69796f;
        }

        @media (max-width: 600px) {
            .wrap {
                padding: 15px;
            }

            .card {
                padding: 12px;
            }
        }
    </style>

</head>

<body>



<?php require_once __DIR__ . '/../includes/navigation.php'; ?>

<main class="wrap">



    <div class="note">
        <strong>Payment status is not manually editable here.</strong>
        Manual transfers must be checked in Manual Transfer Verification.
        Real gateway payments will be marked Paid only by a verified provider
        callback. This page is read-only to prevent an admin from marking
        an unverified order as paid.
    </div>

    <section class="card">

        <h2>Recent orders</h2>

        <table>

            <thead>
                <tr>
                    <th>Order</th>
                    <th>Customer</th>
                    <th>Method</th>
                    <th>Order total</th>
                    <th>Verified paid</th>
                    <th>Status</th>
                    <th>Paid at</th>
                </tr>
            </thead>

            <tbody>

                <?php if (empty($orders)): ?>

                    <tr>
                        <td colspan="7" class="muted">
                            No orders found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($orders as $o): ?>

                        <tr>
                            <td>
                                #<?= (int)$o['id'] ?>
                            </td>

                            <td>
                                <?= managePaymentEscape($o['customer_name']) ?>
                            </td>

                            <td>
                                <?= managePaymentEscape($o['payment_method']) ?>
                            </td>

                            <td>
                                <?= managePaymentMoney($o['total_price']) ?>
                            </td>

                            <td>
                                <?= managePaymentMoney($o['verified_paid_amount']) ?>
                            </td>

                            <td>
                                <?= managePaymentEscape($o['payment_status']) ?>
                            </td>

                            <td>
                                <?= managePaymentEscape($o['paid_at'] ?: '—') ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </section>

</main>

</body>
</html>
