<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/notifications.php";
require_once __DIR__ . "/../includes/technician_commission.php";

// ---------------------------------------------------------
// Navigation
// ---------------------------------------------------------

$adminDashboardUrl = "/SolarMan/admin/admin.php?lang=" . rawurlencode($lang);
$notificationsUrl = "/SolarMan/notifications.php?lang=" . rawurlencode($lang);
$profileUrlWithLang = "/SolarMan/admin/admin_profile.php?lang=" . rawurlencode($lang);
$homeUrlWithLang = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$logoutUrlWithLang = "/SolarMan/logout.php?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// Helpers
// ---------------------------------------------------------

if (!function_exists("e")) {
    function e($value): string
    {
        return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
    }
}

if (!function_exists("orderStatusLabel")) {
    function orderStatusLabel(string $status): string
    {
        $translations = [
            "Pending" => ["অপেক্ষমাণ", "Pending"],
            "Approved" => ["অনুমোদিত", "Approved"],
            "Processing" => ["প্রক্রিয়াধীন", "Processing"],
            "Completed" => ["সম্পন্ন", "Completed"],
            "Rejected" => ["বাতিল", "Rejected"]
        ];

        if (!isset($translations[$status])) {
            return $status;
        }

        return languageText($translations[$status][1], $translations[$status][0]);
    }
}

if (!function_exists("orderPaymentStatusLabel")) {
    function orderPaymentStatusLabel(string $status): string
    {
        $translations = [
            "Pending" => ["অপেক্ষমাণ", "Pending"],
            "Paid" => ["পরিশোধিত", "Paid"],
            "Unpaid" => ["অপরিশোধিত", "Unpaid"],
            "Failed" => ["ব্যর্থ", "Failed"],
            "Refunded" => ["ফেরত দেওয়া হয়েছে", "Refunded"],
            "Partially Refunded" => ["আংশিক ফেরত দেওয়া হয়েছে", "Partially Refunded"],
            "Completed" => ["সম্পন্ন", "Completed"]
        ];

        if (!isset($translations[$status])) {
            return $status;
        }

        return languageText($translations[$status][1], $translations[$status][0]);
    }
}

if (!function_exists("orderPaymentMethodLabel")) {
    function orderPaymentMethodLabel(string $method): string
    {
        $translations = [
            "Cash" => ["নগদ", "Cash"],
            "Cash on Delivery" => ["ক্যাশ অন ডেলিভারি", "Cash on Delivery"],
            "COD" => ["ক্যাশ অন ডেলিভারি", "COD"],
            "bKash" => ["বিকাশ", "bKash"],
            "Bkash" => ["বিকাশ", "bKash"],
            "Nagad" => ["নগদ", "Nagad"],
            "Rocket" => ["রকেট", "Rocket"],
            "upay" => ["উপায়", "upay"],
            "Google Pay" => ["গুগল পে", "Google Pay"],
            "Card" => ["কার্ড", "Card"],
            "Credit Card" => ["ক্রেডিট কার্ড", "Credit Card"],
            "Debit Card" => ["ডেবিট কার্ড", "Debit Card"],
            "Bank Transfer" => ["ব্যাংক ট্রান্সফার", "Bank Transfer"],
            "Online Payment" => ["অনলাইন পেমেন্ট", "Online Payment"]
        ];

        $method = trim($method);

        if ($method === "") {
            return languageText("Not specified", "নির্ধারিত নয়");
        }

        if (!isset($translations[$method])) {
            return $method;
        }

        return languageText($translations[$method][1], $translations[$method][0]);
    }
}

if (!function_exists("orderPaymentMethodImage")) {
    function orderPaymentMethodImage(string $method): ?string
    {
        $images = [
            "Cash" => "cod.png",
            "Cash on Delivery" => "cod.png",
            "COD" => "cod.png",
            "bKash" => "bkash.png",
            "Bkash" => "bkash.png",
            "Nagad" => "nagad.png",
            "Rocket" => "rocket.png",
            "upay" => "upay.png",
            "Google Pay" => "gpay.png",
            "Card" => "card.png",
            "Credit Card" => "card.png",
            "Debit Card" => "card.png",
            "Bank Transfer" => "cod.png"
        ];

        return $images[trim($method)] ?? null;
    }
}

if (!function_exists("orderPaymentMethodComingSoon")) {
    function orderPaymentMethodComingSoon(string $method): bool
    {
        return in_array(
            trim($method),
            ["Google Pay", "Card", "Credit Card", "Debit Card"],
            true
        );
    }
}

if (!function_exists("orderStatusClass")) {
    function orderStatusClass(string $status): string
    {
        return match ($status) {
            "Approved" => "status-approved",
            "Processing" => "status-processing",
            "Completed" => "status-completed",
            "Rejected" => "status-rejected",
            default => "status-pending"
        };
    }
}

if (!function_exists("orderPaymentStatusClass")) {
    function orderPaymentStatusClass(string $status): string
    {
        return match ($status) {
            "Paid", "Completed" => "status-approved",
            "Refunded", "Failed" => "status-rejected",
            "Partially Refunded" => "status-processing",
            default => "status-pending"
        };
    }
}

// ---------------------------------------------------------
// COD commission synchronization
// ---------------------------------------------------------

if (!function_exists("createOrUpdateCodTechnicianEarning")) {
    function createOrUpdateCodTechnicianEarning(
        PDO $pdo,
        array $installation,
        float $actualPaidAmount
    ): void {
        $installationId = (int)($installation["id"] ?? 0);

        if ($installationId > 0) {
            // The commission helper reads the verified amount from orders.
            // It creates an earning only when all eligibility conditions
            // are satisfied, including both installation confirmations.
            solarmanSyncTechnicianCommission($pdo, $installationId);
        }
    }
}

// ---------------------------------------------------------
// Unread notification count
// ---------------------------------------------------------

$unreadNotificationCount = 0;

try {
    $notificationCountStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM notifications
        WHERE user_id = ?
          AND is_read = 0
    ");

    $notificationCountStmt->execute([(int)($_SESSION["user_id"] ?? 0)]);
    $unreadNotificationCount = (int)$notificationCountStmt->fetchColumn();

} catch (Throwable $exception) {
    error_log("Admin notification count error: " . $exception->getMessage());
    $unreadNotificationCount = 0;
}

// ---------------------------------------------------------
// CSRF
// ---------------------------------------------------------

if (
    empty($_SESSION["order_admin_csrf"]) ||
    !is_string($_SESSION["order_admin_csrf"])
) {
    $_SESSION["order_admin_csrf"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

// ---------------------------------------------------------
// POST actions
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["order_admin_csrf"], $token)
    ) {
        $error = languageText(
            "Invalid request. Please try again.",
            "অবৈধ অনুরোধ। অনুগ্রহ করে আবার চেষ্টা করুন।"
        );

    } else {

        $action = $_POST["action"] ?? "update_order";

        $orderId = filter_var(
            $_POST["order_id"] ?? "",
            FILTER_VALIDATE_INT
        );

        if (!$orderId || $orderId < 1) {

            $error = languageText(
                "Invalid order information.",
                "অর্ডারের তথ্য সঠিক নয়।"
            );

        } else {

            try {

                $pdo->beginTransaction();

                // Lock order first. This follows the commission helper's
                // lock order: orders -> installations -> technician_payments.
                $stmt = $pdo->prepare("
                    SELECT *
                    FROM orders
                    WHERE id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute([$orderId]);
                $order = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$order) {
                    throw new RuntimeException("ORDER_NOT_FOUND");
                }

                // -------------------------------------------------
                // ACTION 1: Confirm COD payment
                // -------------------------------------------------

                if ($action === "confirm_cod_payment") {

                    $method = trim((string)($order["payment_method"] ?? ""));

                    if (!in_array($method, ["Cash on Delivery", "COD"], true)) {
                        throw new RuntimeException("NOT_COD_ORDER");
                    }

                    if ((string)$order["status"] === "Rejected") {
                        throw new RuntimeException("REJECTED_ORDER");
                    }

                    $existingVerifiedAmount = (float)(
                        $order["verified_paid_amount"] ?? 0
                    );

                    if (
                        !is_finite($existingVerifiedAmount) ||
                        $existingVerifiedAmount < 0
                    ) {
                        throw new RuntimeException("INVALID_VERIFIED_AMOUNT");
                    }

                    if ((string)$order["payment_status"] === "Paid") {

                        $message = languageText(
                            "This COD payment has already been confirmed.",
                            "এই ক্যাশ অন ডেলিভারি পেমেন্ট ইতোমধ্যে নিশ্চিত করা হয়েছে।"
                        );

                    } else {

                        if ((string)$order["payment_status"] !== "Pending") {
                            throw new RuntimeException("COD_INVALID_PAYMENT_STATUS");
                        }

                        // Never overwrite an existing partial or full
                        // verified payment with the order's full price.
                        if ($existingVerifiedAmount > 0) {
                            throw new RuntimeException("COD_EXISTING_VERIFIED_PAYMENT");
                        }

                        // This action confirms receipt of the full COD amount.
                        $actualPaidAmount = (float)($order["total_price"] ?? 0);

                        if (!is_finite($actualPaidAmount) || $actualPaidAmount <= 0) {
                            throw new RuntimeException("INVALID_COD_AMOUNT");
                        }

                        $paymentUpdate = $pdo->prepare("
                            UPDATE orders
                            SET
                                payment_status = 'Paid',
                                verified_paid_amount = ?,
                                paid_at = NOW()
                            WHERE id = ?
                              AND payment_status = 'Pending'
                              AND COALESCE(verified_paid_amount, 0) = 0
                        ");

                        $paymentUpdate->execute([$actualPaidAmount, $orderId]);

                        if ($paymentUpdate->rowCount() !== 1) {
                            throw new RuntimeException("COD_CONFIRMATION_FAILED");
                        }

                        // Find installation after the order has been locked.
                        $installationStmt = $pdo->prepare("
                            SELECT
                                id,
                                technician_id,
                                status,
                                customer_confirmed_at
                            FROM installations
                            WHERE order_id = ?
                            LIMIT 1
                            FOR UPDATE
                        ");

                        $installationStmt->execute([$orderId]);
                        $installation = $installationStmt->fetch(PDO::FETCH_ASSOC);

                        if (
                            $installation &&
                            (string)$installation["status"] === "Completed" &&
                            (int)($installation["technician_id"] ?? 0) > 0
                        ) {
                            createOrUpdateCodTechnicianEarning(
                                $pdo,
                                $installation,
                                $actualPaidAmount
                            );
                        }

                        solarmanNotifyOrderParties(
                            $pdo,
                            $orderId,
                            "payment_verified",
                            "Cash on delivery payment confirmed",
                            "The full COD payment for order #" . $orderId . " has been confirmed as received.",
                            "/SolarMan/user/my_orders.php",
                            "/SolarMan/technician/installations.php",
                            "cod_payment_confirmed_" . $orderId
                        );

                        solarmanNotifyAdmins(
                            $pdo,
                            "cod_payment_received",
                            "COD payment received",
                            "Full COD payment for order #" . $orderId . " was confirmed by admin.",
                            "/SolarMan/admin/manage_orders.php",
                            "cod_payment_received_" . $orderId
                        );

                        $message = languageText(
                            "COD payment confirmed successfully. No separate installation fee was charged. Technician commission will follow the actual paid amount and both completion confirmations.",
                            "ক্যাশ অন ডেলিভারি পেমেন্ট সফলভাবে নিশ্চিত হয়েছে। আলাদা কোনো ইনস্টলেশন ফি নেওয়া হয়নি। টেকনিশিয়ানের কমিশন প্রকৃত পরিশোধিত অর্থ এবং উভয়ের কাজ সম্পন্নের নিশ্চিতকরণের ভিত্তিতে হিসাব হবে।"
                        );
                    }

                // -------------------------------------------------
                // ACTION 2: Update order status
                // -------------------------------------------------

                } elseif ($action === "update_order") {

                    $status = $_POST["status"] ?? "";

                    $allowedStatuses = [
                        "Pending",
                        "Approved",
                        "Processing",
                        "Completed",
                        "Rejected"
                    ];

                    if (
                        !is_string($status) ||
                        !in_array($status, $allowedStatuses, true)
                    ) {
                        throw new RuntimeException("INVALID_ORDER_STATUS");
                    }

                    $currentStatus = (string)$order["status"];
                    $paymentStatus = (string)($order["payment_status"] ?? "Pending");

                    $verifiedPaidAmount = (float)(
                        $order["verified_paid_amount"] ?? 0
                    );

                    if (
                        !is_finite($verifiedPaidAmount) ||
                        $verifiedPaidAmount < 0
                    ) {
                        throw new RuntimeException("INVALID_VERIFIED_AMOUNT");
                    }

                    if ($currentStatus === "Completed") {
                        throw new RuntimeException("ORDER_ALREADY_COMPLETED");
                    }

                    if ($currentStatus === $status) {

                        $message = languageText(
                            "Order status is already " . $status . ".",
                            "অর্ডারের অবস্থা ইতোমধ্যে " . orderStatusLabel($status) . "।"
                        );

                    } else {

                        // -------------------------------------------------
                        // CRITICAL PAYMENT PROTECTION
                        // -------------------------------------------------

                        // A positive verified payment amount also blocks
                        // rejection even if payment_status is still Pending.
                        // A fully refunded order is the exception.
                        $hasRecordedCustomerPayment = (
                            $verifiedPaidAmount > 0 &&
                            $paymentStatus !== "Refunded"
                        );

                        $paymentBlocksRejection = (
                            $hasRecordedCustomerPayment ||
                            in_array(
                                $paymentStatus,
                                ["Paid", "Partially Refunded", "Completed"],
                                true
                            )
                        );

                        if (
                            $status === "Rejected" &&
                            $currentStatus !== "Rejected" &&
                            $paymentBlocksRejection
                        ) {
                            throw new RuntimeException("PAYMENT_REFUND_REQUIRED");
                        }

                        // A fully refunded order cannot simply be reopened.
                        // A new payment must be collected and verified first.
                        if (
                            $currentStatus === "Rejected" &&
                            $status !== "Rejected" &&
                            $paymentStatus === "Refunded"
                        ) {
                            throw new RuntimeException("REFUNDED_ORDER_CANNOT_REOPEN");
                        }

                        // Lock order items.
                        $itemsStmt = $pdo->prepare("
                            SELECT
                                id,
                                product_id,
                                quantity,
                                unit_price,
                                subtotal
                            FROM order_items
                            WHERE order_id = ?
                            ORDER BY id ASC
                            FOR UPDATE
                        ");

                        $itemsStmt->execute([$orderId]);
                        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

                        // Legacy single-product order support.
                        if (empty($items)) {

                            $legacyProductId = filter_var(
                                $order["product_id"] ?? "",
                                FILTER_VALIDATE_INT
                            );

                            $legacyQuantity = filter_var(
                                $order["quantity"] ?? "",
                                FILTER_VALIDATE_INT
                            );

                            if (
                                !$legacyProductId ||
                                $legacyProductId < 1 ||
                                !$legacyQuantity ||
                                $legacyQuantity < 1
                            ) {
                                throw new RuntimeException("ORDER_ITEMS_NOT_FOUND");
                            }

                            $items[] = [
                                "id" => 0,
                                "product_id" => $legacyProductId,
                                "quantity" => $legacyQuantity,
                                "unit_price" => $order["unit_price"] ?? 0,
                                "subtotal" => $order["total_price"] ?? 0
                            ];
                        }

                        $installationLines = [];

                        // -------------------------------------------------
                        // Reject: restore stock only after payment checks.
                        // -------------------------------------------------

                        if (
                            $currentStatus !== "Rejected" &&
                            $status === "Rejected"
                        ) {

                            foreach ($items as $item) {

                                $quantity = (int)$item["quantity"];
                                $productId = (int)$item["product_id"];

                                if ($quantity < 1 || $productId < 1) {
                                    throw new RuntimeException("INVALID_ORDER_ITEM");
                                }

                                $productStmt = $pdo->prepare("
                                    SELECT id, name
                                    FROM products
                                    WHERE id = ?
                                    LIMIT 1
                                    FOR UPDATE
                                ");

                                $productStmt->execute([$productId]);
                                $product = $productStmt->fetch(PDO::FETCH_ASSOC);

                                if (!$product) {
                                    throw new RuntimeException("PRODUCT_NOT_FOUND");
                                }

                                $restoreStock = $pdo->prepare("
                                    UPDATE products
                                    SET stock_quantity = stock_quantity + ?
                                    WHERE id = ?
                                ");

                                $restoreStock->execute([$quantity, $productId]);

                                if ($restoreStock->rowCount() !== 1) {
                                    throw new RuntimeException("STOCK_RESTORATION_FAILED");
                                }

                                $installationLines[] =
                                    $product["name"] .
                                    " - " .
                                    languageText("Quantity: ", "পরিমাণ: ") .
                                    $quantity;
                            }

                        // -------------------------------------------------
                        // Reopen rejected order: deduct stock again.
                        // -------------------------------------------------

                        } elseif (
                            $currentStatus === "Rejected" &&
                            $status !== "Rejected"
                        ) {

                            foreach ($items as $item) {

                                $quantity = (int)$item["quantity"];
                                $productId = (int)$item["product_id"];

                                if ($quantity < 1 || $productId < 1) {
                                    throw new RuntimeException("INVALID_ORDER_ITEM");
                                }

                                $productStmt = $pdo->prepare("
                                    SELECT id, name
                                    FROM products
                                    WHERE id = ?
                                    LIMIT 1
                                    FOR UPDATE
                                ");

                                $productStmt->execute([$productId]);
                                $product = $productStmt->fetch(PDO::FETCH_ASSOC);

                                if (!$product) {
                                    throw new RuntimeException("PRODUCT_NOT_FOUND");
                                }

                                $deductStock = $pdo->prepare("
                                    UPDATE products
                                    SET stock_quantity = stock_quantity - ?
                                    WHERE id = ?
                                      AND stock_quantity >= ?
                                ");

                                $deductStock->execute([
                                    $quantity,
                                    $productId,
                                    $quantity
                                ]);

                                if ($deductStock->rowCount() !== 1) {
                                    throw new RuntimeException("INSUFFICIENT_STOCK");
                                }

                                $installationLines[] =
                                    $product["name"] .
                                    " - " .
                                    languageText("Quantity: ", "পরিমাণ: ") .
                                    $quantity;
                            }

                        // -------------------------------------------------
                        // Other status updates: fetch product names.
                        // -------------------------------------------------

                        } else {

                            foreach ($items as $item) {

                                $productId = (int)$item["product_id"];
                                $quantity = (int)$item["quantity"];

                                if ($productId < 1 || $quantity < 1) {
                                    throw new RuntimeException("INVALID_ORDER_ITEM");
                                }

                                $productStmt = $pdo->prepare("
                                    SELECT id, name
                                    FROM products
                                    WHERE id = ?
                                    LIMIT 1
                                ");

                                $productStmt->execute([$productId]);
                                $product = $productStmt->fetch(PDO::FETCH_ASSOC);

                                if (!$product) {
                                    throw new RuntimeException("PRODUCT_NOT_FOUND");
                                }

                                $installationLines[] =
                                    $product["name"] .
                                    " - " .
                                    languageText("Quantity: ", "পরিমাণ: ") .
                                    $quantity;
                            }
                        }

                        // Update order status.
                        $update = $pdo->prepare("
                            UPDATE orders
                            SET status = ?
                            WHERE id = ?
                        ");

                        $update->execute([$status, $orderId]);

                        if ($update->rowCount() !== 1) {
                            throw new RuntimeException("ORDER_STATUS_UPDATE_FAILED");
                        }

                        // Notify customer and assigned technician.
                        solarmanNotifyOrderParties(
                            $pdo,
                            $orderId,
                            "order_status_updated",
                            "Order status updated",
                            "Your order #" . $orderId . " status is now " . $status . ".",
                            "/SolarMan/user/my_orders.php",
                            "/SolarMan/technician/installations.php",
                            "order_status_updated_" . $orderId . "_" . strtolower($status)
                        );

                        // -------------------------------------------------
                        // Create installation when order is approved.
                        // -------------------------------------------------

                        if ($status === "Approved") {

                            $check = $pdo->prepare("
                                SELECT id
                                FROM installations
                                WHERE order_id = ?
                                LIMIT 1
                                FOR UPDATE
                            ");

                            $check->execute([$orderId]);
                            $existingInstallation = $check->fetchColumn();

                            if (!$existingInstallation) {

                                $installationDetails =
                                    "Customer Order #" . $orderId . "\n" .
                                    "Products:\n" .
                                    implode("\n", $installationLines);

                                $insert = $pdo->prepare("
                                    INSERT INTO installations (
                                        order_id,
                                        technician_id,
                                        created_by,
                                        customer_name,
                                        phone,
                                        address,
                                        installation_details,
                                        preferred_date,
                                        service_charge,
                                        status
                                    )
                                    VALUES (?, NULL, ?, ?, ?, ?, ?, NULL, 0.00, 'Pending')
                                ");

                                $insert->execute([
                                    $orderId,
                                    (int)$_SESSION["user_id"],
                                    $order["customer_name"],
                                    $order["phone"],
                                    $order["address"],
                                    $installationDetails
                                ]);

                                $message = languageText(
                                    "Order approved successfully! Installation job created. No separate installation fee was added.",
                                    "অর্ডার সফলভাবে অনুমোদিত হয়েছে! ইনস্টলেশন কাজ তৈরি হয়েছে। আলাদা কোনো ইনস্টলেশন ফি যোগ করা হয়নি।"
                                );

                            } else {

                                $message = languageText(
                                    "Order status updated. An installation job already exists for this order.",
                                    "অর্ডারের অবস্থা আপডেট হয়েছে। এই অর্ডারের জন্য একটি ইনস্টলেশন কাজ ইতোমধ্যে রয়েছে।"
                                );
                            }

                        } elseif ($status === "Rejected") {

                            $message = languageText(
                                "Order rejected successfully. Product stock has been restored. No order with an outstanding verified payment was rejected.",
                                "অর্ডার বাতিল হয়েছে। পণ্যের স্টক পুনরায় যোগ করা হয়েছে। বকেয়া যাচাইকৃত পেমেন্ট থাকা কোনো অর্ডার বাতিল করা হয়নি।"
                            );

                        } elseif ($currentStatus === "Rejected") {

                            $message = languageText(
                                "Rejected order reopened successfully. Product stock has been deducted again.",
                                "বাতিল অর্ডারটি পুনরায় চালু হয়েছে। পণ্যের স্টক আবার কমানো হয়েছে।"
                            );

                        } else {

                            $message = languageText(
                                "Order status updated successfully!",
                                "অর্ডারের অবস্থা সফলভাবে আপডেট হয়েছে!"
                            );
                        }
                    }

                } else {

                    throw new RuntimeException("INVALID_ACTION");
                }

                $pdo->commit();

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Manage orders error for order #" .
                    (int)$orderId .
                    ": " .
                    $exception->getMessage()
                );

                $errorMessages = [
                    "ORDER_NOT_FOUND" => languageText("Order not found.", "অর্ডারটি খুঁজে পাওয়া যায়নি।"),
                    "ORDER_ITEMS_NOT_FOUND" => languageText("No valid product items were found for this order.", "এই অর্ডারের জন্য কোনো সঠিক পণ্য পাওয়া যায়নি।"),
                    "PRODUCT_NOT_FOUND" => languageText("A product associated with this order was not found.", "এই অর্ডারের সঙ্গে যুক্ত একটি পণ্য খুঁজে পাওয়া যায়নি।"),
                    "INSUFFICIENT_STOCK" => languageText("Insufficient stock. This order cannot be reopened.", "পর্যাপ্ত স্টক নেই। এই অর্ডারটি পুনরায় চালু করা যাবে না।"),
                    "STOCK_RESTORATION_FAILED" => languageText("Unable to restore product stock. Please try again.", "পণ্যের স্টক পুনরায় যোগ করা যায়নি। আবার চেষ্টা করুন।"),
                    "INVALID_ORDER_ITEM" => languageText("Invalid product information found in this order.", "এই অর্ডারে পণ্যের তথ্য সঠিক নয়।"),
                    "ORDER_ALREADY_COMPLETED" => languageText("This order is already completed and cannot be changed.", "এই অর্ডারটি ইতোমধ্যে সম্পন্ন হয়েছে এবং পরিবর্তন করা যাবে না।"),
                    "NOT_COD_ORDER" => languageText("This action is only available for Cash on Delivery orders.", "এই কাজটি শুধুমাত্র ক্যাশ অন ডেলিভারি অর্ডারের জন্য প্রযোজ্য।"),
                    "REJECTED_ORDER" => languageText("A rejected order cannot have its COD payment confirmed.", "বাতিল অর্ডারের ক্যাশ অন ডেলিভারি পেমেন্ট নিশ্চিত করা যাবে না।"),
                    "INVALID_COD_AMOUNT" => languageText("The COD order amount is invalid.", "ক্যাশ অন ডেলিভারি অর্ডারের পরিমাণ সঠিক নয়।"),
                    "INVALID_VERIFIED_AMOUNT" => languageText("The recorded verified payment amount is invalid. Please check the payment records.", "রেকর্ড করা যাচাইকৃত পেমেন্টের পরিমাণ সঠিক নয়। অনুগ্রহ করে পেমেন্ট রেকর্ড যাচাই করুন।"),
                    "COD_EXISTING_VERIFIED_PAYMENT" => languageText("This order already has a verified payment amount. COD confirmation cannot overwrite it. Review the existing payment record first.", "এই অর্ডারে ইতোমধ্যে যাচাইকৃত পেমেন্টের পরিমাণ রয়েছে। COD নিশ্চিতকরণ দিয়ে এটি পরিবর্তন করা যাবে না। প্রথমে বিদ্যমান পেমেন্ট রেকর্ড যাচাই করুন।"),
                    "COD_CONFIRMATION_FAILED" => languageText("Unable to confirm COD payment. Please refresh and try again.", "ক্যাশ অন ডেলিভারি পেমেন্ট নিশ্চিত করা যায়নি। পৃষ্ঠা রিফ্রেশ করে আবার চেষ্টা করুন।"),
                    "COD_INVALID_PAYMENT_STATUS" => languageText("COD payment can only be confirmed when its payment status is Pending.", "শুধুমাত্র অপেক্ষমাণ COD পেমেন্ট নিশ্চিত করা যাবে।"),
                    "INVALID_ORDER_STATUS" => languageText("Invalid order status.", "অর্ডারের অবস্থা সঠিক নয়।"),
                    "PAYMENT_REFUND_REQUIRED" => languageText("This order cannot be rejected while it has a verified payment or an outstanding paid/partially refunded status. Complete and record the full refund first.", "যাচাইকৃত পেমেন্ট বা বকেয়া পরিশোধিত/আংশিক ফেরত পেমেন্ট থাকা অবস্থায় অর্ডার বাতিল করা যাবে না। প্রথমে সম্পূর্ণ রিফান্ড সম্পন্ন করে রেকর্ড করুন।"),
                    "REFUNDED_ORDER_CANNOT_REOPEN" => languageText("This order has been refunded. A new verified payment is required before reopening it.", "এই অর্ডারের অর্থ ফেরত দেওয়া হয়েছে। পুনরায় চালু করার আগে নতুন পেমেন্ট যাচাই করতে হবে।"),
                    "ORDER_STATUS_UPDATE_FAILED" => languageText("Unable to update the order status.", "অর্ডারের অবস্থা আপডেট করা যায়নি।")
                ];

                $exceptionMessage = $exception->getMessage();

                $error = $errorMessages[$exceptionMessage]
                    ?? languageText(
                        "Unable to update order. Please check the database and try again.",
                        "অর্ডার আপডেট করা যায়নি। অনুগ্রহ করে ডেটাবেজ যাচাই করে আবার চেষ্টা করুন।"
                    );
            }
        }
    }

    $_SESSION["order_admin_csrf"] = bin2hex(random_bytes(32));

    // Refresh unread count after actions.
    try {
        $notificationCountStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM notifications
            WHERE user_id = ?
              AND is_read = 0
        ");

        $notificationCountStmt->execute([(int)($_SESSION["user_id"] ?? 0)]);
        $unreadNotificationCount = (int)$notificationCountStmt->fetchColumn();

    } catch (Throwable $exception) {
        $unreadNotificationCount = 0;
    }
}

// ---------------------------------------------------------
// Fetch orders
// ---------------------------------------------------------

$quantitySqlLabel = languageText("Qty: ", "পরিমাণ: ");
$productUnavailableLabel = languageText("Product unavailable", "পণ্য পাওয়া যায়নি");

$stmt = $pdo->prepare("
    SELECT
        o.*,
        COALESCE(
            (
                SELECT GROUP_CONCAT(
                    CONCAT(p2.name, ' (', ?, oi.quantity, ')')
                    ORDER BY oi.id
                    SEPARATOR ', '
                )
                FROM order_items oi
                INNER JOIN products p2 ON oi.product_id = p2.id
                WHERE oi.order_id = o.id
            ),
            p.name,
            ?
        ) AS product_names,
        COALESCE(
            (
                SELECT SUM(oi.quantity)
                FROM order_items oi
                WHERE oi.order_id = o.id
            ),
            o.quantity,
            0
        ) AS total_quantity
    FROM orders o
    LEFT JOIN products p ON o.product_id = p.id
    ORDER BY o.created_at DESC
");

$stmt->execute([$quantitySqlLabel, $productUnavailableLabel]);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="<?= e($lang === "en" ? "en" : "bn") ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e(languageText("Manage Orders | SolarMan", "অর্ডার ব্যবস্থাপনা | সোলারম্যান")) ?></title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 25px;
            font-family: Arial, sans-serif;
            background: #f3f6f4;
            color: #24352c;
        }

        .container { max-width: 1150px; margin: auto; }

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

        .logo { display: inline-flex; align-items: center; }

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

        .topbar-links a:hover { color: #267447; text-decoration: underline; }
        .topbar-links .logout-link { color: #b42318 !important; }

        .notification-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .notification-count {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-width: 19px;
            height: 19px;
            padding: 0 5px;
            border-radius: 20px;
            background: #b42318;
            color: #fff;
            font-size: 11px;
            font-weight: bold;
        }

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
            transition: color .25s ease;
        }

        .language-switcher a.active { color: #fff; }
        .language-switcher a:hover { text-decoration: none; }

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
            transition: transform .25s ease;
        }

        .language-switcher.english::before { transform: translateX(100%); }

        h1, h2 { color: #176b43; }
        h1 { margin-top: 0; margin-bottom: 10px; }

        .description { line-height: 1.6; margin-bottom: 20px; }

        .alert {
            padding: 12px;
            border-radius: 8px;
            margin: 15px 0;
            line-height: 1.5;
        }

        .success { background: #e0f4e8; color: #176b43; }
        .danger { background: #ffe8e8; color: #a40000; }

        .table-wrapper {
            background: white;
            padding: 15px;
            border-radius: 10px;
            overflow-x: auto;
            box-shadow: 0 3px 12px #0000000d;
            margin-top: 20px;
        }

        table {
            width: 100%;
            min-width: 1400px;
            border-collapse: collapse;
        }

        th, td {
            padding: 13px;
            text-align: left;
            border-bottom: 1px solid #e5ebe6;
            vertical-align: top;
        }

        th { background: #176b43; color: white; white-space: nowrap; }
        td { font-size: 14px; line-height: 1.5; }
        tbody tr:hover { background: #f8faf9; }

        .products {
            min-width: 220px;
            max-width: 320px;
            overflow-wrap: anywhere;
        }

        .price {
            font-weight: bold;
            color: #176b43;
            white-space: nowrap;
        }

        .payment { line-height: 1.6; min-width: 170px; }
        .order-date { min-width: 130px; }

        .payment-method-display {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-bottom: 8px;
        }

        .payment-method-image {
            width: 48px;
            height: 32px;
            object-fit: contain;
            flex-shrink: 0;
            border: 1px solid #e5ebe6;
            border-radius: 5px;
            padding: 3px;
            background: #fff;
        }

        .payment-method-name {
            font-weight: bold;
            overflow-wrap: anywhere;
        }

        .coming-soon {
            display: inline-block;
            margin-top: 3px;
            color: #805600;
            font-size: 11px;
            font-weight: bold;
        }

        select {
            width: 150px;
            max-width: 100%;
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 7px;
            font-size: 14px;
            margin-bottom: 8px;
            background: white;
            color: #24352c;
        }

        select:focus { outline: none; border-color: #176b43; }

        button {
            padding: 11px 16px;
            background: #176b43;
            color: white;
            border: none;
            border-radius: 7px;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
        }

        button:hover { background: #267447; }
        .cod-button { margin-top: 8px; width: 175px; }

        button:focus-visible, a:focus-visible, select:focus-visible {
            outline: 2px solid #176b43;
            outline-offset: 3px;
        }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 15px;
            font-weight: bold;
            font-size: 12px;
            white-space: nowrap;
        }

        .status-pending { background: #fff0cf; color: #805600; }
        .status-approved { background: #e0f4e8; color: #176b43; }
        .status-processing { background: #dcecff; color: #15549a; }
        .status-completed { background: #e0f4e8; color: #176b43; }
        .status-rejected { background: #ffe8e8; color: #a40000; }

        .finalized-message {
            min-width: 150px;
            color: #64748b;
            font-size: 13px;
            line-height: 1.5;
        }

        .payment-action {
            margin-top: 12px;
            padding-top: 10px;
            border-top: 1px solid #e5ebe6;
        }

        .payment-action small {
            display: block;
            margin-bottom: 6px;
            color: #64748b;
        }

        .empty {
            background: white;
            padding: 35px;
            text-align: center;
            border-radius: 10px;
            box-shadow: 0 3px 12px #0000000d;
            margin-top: 20px;
        }

        .empty h2 { color: #176b43; }

        @media (max-width: 600px) {
            body { padding: 15px; }

            .topbar {
                justify-content: center;
                text-align: center;
            }

            .topbar-links { justify-content: center; gap: 14px; }
            .language-switcher { width: 150px; margin: 0 auto; }
            .logo img { width: 180px; height: 55px; }
            h1 { font-size: 23px; text-align: center; }
            .description { text-align: center; }
            .table-wrapper { padding: 10px; }
        }
    </style>

</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>




    <?php if ($message !== ""): ?>
        <div class="alert success"><?= e($message) ?></div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="alert danger"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if (!empty($orders)): ?>

        <div class="table-wrapper">

            <table>
                <thead>
                    <tr>
                        <th><?= e(languageText("Order ID", "অর্ডার আইডি")) ?></th>
                        <th><?= e(languageText("Customer", "গ্রাহক")) ?></th>
                        <th><?= e(languageText("Phone", "ফোন")) ?></th>
                        <th><?= e(languageText("Products", "পণ্যসমূহ")) ?></th>
                        <th><?= e(languageText("Total Quantity", "মোট পরিমাণ")) ?></th>
                        <th><?= e(languageText("Total Price", "মোট মূল্য")) ?></th>
                        <th><?= e(languageText("Payment", "পেমেন্ট")) ?></th>
                        <th><?= e(languageText("Order Date", "অর্ডারের তারিখ")) ?></th>
                        <th><?= e(languageText("Status", "অবস্থা")) ?></th>
                        <th><?= e(languageText("Update", "আপডেট")) ?></th>
                    </tr>
                </thead>

                <tbody>

                    <?php foreach ($orders as $order): ?>

                        <?php
                        $orderStatus = (string)$order["status"];
                        $isCompleted = ($orderStatus === "Completed");

                        $paymentMethod = trim((string)($order["payment_method"] ?? ""));
                        $paymentStatus = (string)($order["payment_status"] ?? "Pending");

                        $verifiedPaidAmount = (float)(
                            $order["verified_paid_amount"] ?? 0
                        );

                        $isCodOrder = in_array(
                            $paymentMethod,
                            ["Cash on Delivery", "COD"],
                            true
                        );

                        $canConfirmCod = (
                            $isCodOrder &&
                            $paymentStatus === "Pending" &&
                            $verifiedPaidAmount <= 0 &&
                            $orderStatus !== "Rejected"
                        );

                        $paymentBlocksRejection = (
                            (
                                $verifiedPaidAmount > 0 &&
                                $paymentStatus !== "Refunded"
                            ) ||
                            in_array(
                                $paymentStatus,
                                ["Paid", "Partially Refunded", "Completed"],
                                true
                            )
                        );

                        $paymentImage = orderPaymentMethodImage($paymentMethod);
                        $isComingSoonMethod = orderPaymentMethodComingSoon($paymentMethod);
                        ?>

                        <tr>

                            <td>#<?= (int)$order["id"] ?></td>

                            <td>
                                <?= e($order["customer_name"]) ?>
                                <br><br>
                                <small><?= nl2br(e($order["address"])) ?></small>
                            </td>

                            <td><?= e($order["phone"]) ?></td>

                            <td class="products">
                                <?= e($order["product_names"] ?? $productUnavailableLabel) ?>
                            </td>

                            <td><?= (int)$order["total_quantity"] ?></td>

                            <td class="price">
                                ৳<?= number_format((float)$order["total_price"], 2) ?>
                            </td>

                            <td class="payment">

                                <div class="payment-method-display">

                                    <?php if ($paymentImage !== null): ?>
                                        <img
                                            class="payment-method-image"
                                            src="/SolarMan/assets/images/payment-methods/<?= e($paymentImage) ?>"
                                            alt="<?= e(orderPaymentMethodLabel($paymentMethod)) ?>"
                                            loading="lazy"
                                        >
                                    <?php endif; ?>

                                    <div>
                                        <div class="payment-method-name">
                                            <?= e(orderPaymentMethodLabel($paymentMethod)) ?>
                                        </div>

                                        <?php if ($isComingSoonMethod): ?>
                                            <span class="coming-soon">
                                                <?= e(languageText("Coming Soon", "শীঘ্রই আসছে")) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>

                                </div>

                                <span class="status <?= e(orderPaymentStatusClass($paymentStatus)) ?>">
                                    <?= e(orderPaymentStatusLabel($paymentStatus)) ?>
                                </span>

                                <?php if ($verifiedPaidAmount > 0): ?>
                                    <br>
                                    <small>
                                        <?= e(languageText("Verified amount: ", "যাচাইকৃত অর্থ: ")) ?>
                                        <strong class="price">
                                            ৳<?= number_format($verifiedPaidAmount, 2) ?>
                                        </strong>
                                    </small>
                                <?php endif; ?>

                                <?php if ($canConfirmCod): ?>

                                    <div class="payment-action">

                                        <small>
                                            <?= e(languageText(
                                                "Confirm only after receiving the full COD amount:",
                                                "সম্পূর্ণ ক্যাশ অন ডেলিভারি অর্থ গ্রহণের পর নিশ্চিত করুন:"
                                            )) ?>
                                        </small>

                                        <strong class="price">
                                            ৳<?= number_format((float)$order["total_price"], 2) ?>
                                        </strong>

                                        <form
                                            method="POST"
                                            action="manage_orders.php?lang=<?= e(rawurlencode($lang)) ?>"
                                            onsubmit="return confirm('<?= e(languageText(
                                                "Confirm that the full COD payment has actually been received?",
                                                "সম্পূর্ণ ক্যাশ অন ডেলিভারি পেমেন্ট গ্রহণ করা হয়েছে কি?"
                                            )) ?>');"
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION["order_admin_csrf"]) ?>">
                                            <input type="hidden" name="order_id" value="<?= (int)$order["id"] ?>">
                                            <input type="hidden" name="action" value="confirm_cod_payment">

                                            <button type="submit" class="cod-button">
                                                <?= e(languageText("Confirm COD Payment", "COD পেমেন্ট নিশ্চিত করুন")) ?>
                                            </button>
                                        </form>

                                    </div>

                                <?php elseif (
                                    $isCodOrder &&
                                    $paymentStatus === "Pending" &&
                                    $verifiedPaidAmount > 0
                                ): ?>

                                    <div class="payment-action">
                                        <small class="finalized-message">
                                            <?= e(languageText(
                                                "A verified amount already exists. Review the payment record before confirming COD.",
                                                "ইতোমধ্যে যাচাইকৃত অর্থ রয়েছে। COD নিশ্চিত করার আগে পেমেন্ট রেকর্ড যাচাই করুন।"
                                            )) ?>
                                        </small>
                                    </div>

                                <?php endif; ?>

                            </td>

                            <td class="order-date"><?= e($order["created_at"]) ?></td>

                            <td>
                                <span class="status <?= e(orderStatusClass($orderStatus)) ?>">
                                    <?= e(orderStatusLabel($orderStatus)) ?>
                                </span>
                            </td>

                            <td>

                                <?php if ($isCompleted): ?>

                                    <div class="finalized-message">
                                        <?= e(languageText(
                                            "This order is completed. No further status changes are allowed.",
                                            "এই অর্ডারটি সম্পন্ন হয়েছে। এর অবস্থা আর পরিবর্তন করা যাবে না।"
                                        )) ?>
                                    </div>

                                <?php else: ?>

                                    <form
                                        method="POST"
                                        action="manage_orders.php?lang=<?= e(rawurlencode($lang)) ?>"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION["order_admin_csrf"]) ?>">
                                        <input type="hidden" name="order_id" value="<?= (int)$order["id"] ?>">
                                        <input type="hidden" name="action" value="update_order">

                                        <select name="status" required>

                                            <?php foreach (
                                                ["Pending", "Approved", "Processing", "Completed", "Rejected"]
                                                as $availableStatus
                                            ): ?>

                                                <?php
                                                $disableRejected = (
                                                    $availableStatus === "Rejected" &&
                                                    $paymentBlocksRejection &&
                                                    $orderStatus !== "Rejected"
                                                );

                                                $disableReopenRefunded = (
                                                    $orderStatus === "Rejected" &&
                                                    $paymentStatus === "Refunded" &&
                                                    $availableStatus !== "Rejected"
                                                );

                                                $optionDisabled = (
                                                    $disableRejected ||
                                                    $disableReopenRefunded
                                                );
                                                ?>

                                                <option
                                                    value="<?= e($availableStatus) ?>"
                                                    <?= $orderStatus === $availableStatus ? "selected" : "" ?>
                                                    <?= $optionDisabled ? "disabled" : "" ?>
                                                >
                                                    <?= e(orderStatusLabel($availableStatus)) ?>
                                                </option>

                                            <?php endforeach; ?>

                                        </select>

                                        <br>

                                        <button type="submit">
                                            <?= e(languageText("Update Order", "অর্ডার আপডেট করুন")) ?>
                                        </button>

                                        <?php if ($paymentBlocksRejection): ?>
                                            <small class="finalized-message">
                                                <?= e(languageText(
                                                    "Rejection is disabled until the full payment is refunded.",
                                                    "সম্পূর্ণ পেমেন্ট ফেরত না দেওয়া পর্যন্ত অর্ডার বাতিল করা যাবে না।"
                                                )) ?>
                                            </small>
                                        <?php elseif ($orderStatus === "Rejected" && $paymentStatus === "Refunded"): ?>
                                            <small class="finalized-message">
                                                <?= e(languageText(
                                                    "A refunded order cannot be reopened without a new verified payment.",
                                                    "নতুন পেমেন্ট যাচাই ছাড়া ফেরত দেওয়া অর্ডার পুনরায় চালু করা যাবে না।"
                                                )) ?>
                                            </small>
                                        <?php endif; ?>

                                    </form>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                </tbody>
            </table>

        </div>

    <?php else: ?>

        <div class="empty">
            <h2><?= e(languageText("No Orders Found", "কোনো অর্ডার পাওয়া যায়নি")) ?></h2>

            <p>
                <?= e(languageText(
                    "Currently, there are no customer orders.",
                    "বর্তমানে কোনো গ্রাহকের অর্ডার নেই।"
                )) ?>
            </p>
        </div>

    <?php endif; ?>

</div>

</body>
</html>
