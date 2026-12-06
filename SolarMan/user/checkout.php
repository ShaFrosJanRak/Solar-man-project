<?php
declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/notifications.php";
require_once __DIR__ . "/../includes/Validator.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function checkoutText(string $key, string $english, string $bangla): string
{
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Validate logged-in user
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT
);

if ($userId === false || $userId === null || $userId < 1) {
    http_response_code(403);
    exit(checkoutText(
        "unauthorized",
        "Unauthorized access.",
        "অননুমোদিত প্রবেশ।"
    ));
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
// Initialize cart
// ---------------------------------------------------------

if (!isset($_SESSION["cart"]) || !is_array($_SESSION["cart"])) {
    $_SESSION["cart"] = [];
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$dashboardUrl = "/SolarMan/user/user.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/user/profile.php?lang=" . rawurlencode($lang);
$cartUrl = "/SolarMan/user/cart.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);
$productsUrl = "/SolarMan/view_products.php?lang=" . rawurlencode($lang);
$checkoutUrl = "/SolarMan/user/checkout.php?lang=" . rawurlencode($lang);

$banglaLanguageUrl = languageUrl("bn");
$englishLanguageUrl = languageUrl("en");

// ---------------------------------------------------------
// Payment logo paths
// ---------------------------------------------------------

$paymentLogoPath = "/SolarMan/assets/images/payment-methods/";

$paymentLogos = [
    "cod" => $paymentLogoPath . "cod.png",
    "bkash" => $paymentLogoPath . "bkash.png",
    "nagad" => $paymentLogoPath . "nagad.png",
    "rocket" => $paymentLogoPath . "rocket.png",
    "upay" => $paymentLogoPath . "upay.png",
    "gpay" => $paymentLogoPath . "gpay.png",
    "card" => $paymentLogoPath . "card.png",
    "bank" => $paymentLogoPath . "card.png"
];

// ---------------------------------------------------------
// Redirect if cart is empty
// Preserve the success message after successful checkout.
// ---------------------------------------------------------

if (
    empty($_SESSION["cart"]) &&
    !is_array($_SESSION["checkout_success"] ?? null)
) {
    header("Location: " . $productsUrl);
    exit;
}

// ---------------------------------------------------------
// Custom validation exception
// ---------------------------------------------------------

class CheckoutValidationException extends RuntimeException
{
}

// ---------------------------------------------------------
// Product image URL
// ---------------------------------------------------------

function checkoutProductImageUrl($image): string
{
    $image = trim((string)($image ?? ""));

    if ($image === "") {
        return "/SolarMan/assets/images/solarman-logo.png";
    }

    if (preg_match('/^https?:\/\//i', $image)) {
        return $image;
    }

    $image = str_replace("\\", "/", $image);

    if (strpos($image, "/") === 0) {
        return $image;
    }

    $image = ltrim($image, "/");

    if (strpos($image, "../") === 0) {
        return "/SolarMan/" . ltrim($image, "./");
    }

    if (strpos($image, "/") !== false) {
        return "/SolarMan/" . $image;
    }

    return "/SolarMan/uploads/products/" . rawurlencode($image);
}

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["checkout_csrf"]) ||
    !is_string($_SESSION["checkout_csrf"])
) {
    $_SESSION["checkout_csrf"] = bin2hex(random_bytes(32));
}

// ---------------------------------------------------------
// Dynamic cart count
// ---------------------------------------------------------

$cartCount = 0;

foreach ($_SESSION["cart"] as $quantity) {
    if (Validator::isPositiveInteger($quantity)) {
        $cartCount += (int)$quantity;
    }
}

// ---------------------------------------------------------
// Initial values
// ---------------------------------------------------------

$error = "";

$success = $_SESSION["checkout_success"] ?? null;
unset($_SESSION["checkout_success"]);

$customerName = is_string($_SESSION["full_name"] ?? null)
    ? trim($_SESSION["full_name"])
    : "";

$phone = "";
$address = "";
$paymentMethod = "Cash on Delivery";

// ---------------------------------------------------------
// Recognized manual payment methods
//
// Never trust the database display_name as a payment method.
// Only these canonical method codes are supported.
// Gateway methods are intentionally excluded.
// ---------------------------------------------------------

$manualPaymentMethods = [
    "bkash" => "bKash",
    "nagad" => "Nagad",
    "rocket" => "Rocket",
    "upay" => "upay",
    "bank_transfer" => "Bank Transfer"
];

$allowedPaymentMethods = ["Cash on Delivery"];

try {
    $methodStmt = $pdo->query("
        SELECT method_code
        FROM payment_method_settings
        WHERE enabled = 1
          AND mode = 'manual'
    ");

    $enabledMethodCodes = $methodStmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($enabledMethodCodes as $methodCode) {
        $methodCode = (string)$methodCode;

        if (isset($manualPaymentMethods[$methodCode])) {
            $allowedPaymentMethods[] = $manualPaymentMethods[$methodCode];
        }
    }

    $allowedPaymentMethods = array_values(
        array_unique($allowedPaymentMethods)
    );

} catch (Throwable $exception) {
    error_log(
        "SolarMan payment settings load: " .
        $exception->getMessage()
    );

    // COD remains available if payment settings cannot be loaded.
}

// ---------------------------------------------------------
// Mobile wallets are always offered at checkout.
//
// bKash, Nagad, Rocket and upay are manual transfers: the
// customer pays and then submits the transaction reference.
// They no longer depend on an admin switch, so they are
// never missing from the list. Bank Transfer still follows
// the admin payment settings.
// ---------------------------------------------------------

$alwaysAvailableWallets = ["bKash", "Nagad", "Rocket", "upay"];

foreach ($alwaysAvailableWallets as $walletName) {
    $allowedPaymentMethods[] = $walletName;
}

$allowedPaymentMethods = array_values(
    array_unique($allowedPaymentMethods)
);

// ---------------------------------------------------------
// Load current cart products
// ---------------------------------------------------------

function loadCheckoutCart(PDO $pdo, array $cart): array
{
    $items = [];
    $total = 0.0;
    $totalQuantity = 0;
    $available = true;

    foreach ($cart as $productId => $quantity) {

        if (
            !Validator::isPositiveInteger($productId) ||
            !Validator::isValidQuantity($quantity)
        ) {
            $available = false;
            continue;
        }

        $stmt = $pdo->prepare("
            SELECT id, name, price, stock_quantity, image, status
            FROM products
            WHERE id = ?
            LIMIT 1
        ");

        $stmt->execute([(int)$productId]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$product ||
            strtolower(trim((string)$product["status"])) !== "active"
        ) {
            $available = false;
            continue;
        }

        $priceIsValid = Validator::isValidPrice($product["price"]);

        $price = $priceIsValid
            ? (float)$product["price"]
            : 0.0;

        $stock = (int)$product["stock_quantity"];
        $quantity = (int)$quantity;

        if (
            !$priceIsValid ||
            $stock < $quantity ||
            $stock <= 0
        ) {
            $available = false;
        }

        $subtotal = $price * $quantity;

        $items[] = [
            "id" => (int)$product["id"],
            "name" => $product["name"],
            "price" => $price,
            "quantity" => $quantity,
            "stock" => $stock,
            "image" => $product["image"],
            "subtotal" => $subtotal
        ];

        $total += $subtotal;
        $totalQuantity += $quantity;
    }

    if (count($items) !== count($cart)) {
        $available = false;
    }

    return [
        "items" => $items,
        "total" => $total,
        "total_quantity" => $totalQuantity,
        "available" => $available
    ];
}

// ---------------------------------------------------------
// Handle checkout submission
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedToken = $_POST["csrf_token"] ?? "";

    $customerName = trim(
        is_string($_POST["customer_name"] ?? null)
            ? $_POST["customer_name"]
            : ""
    );

    $phone = trim(
        is_string($_POST["phone"] ?? null)
            ? $_POST["phone"]
            : ""
    );

    $address = trim(
        is_string($_POST["address"] ?? null)
            ? $_POST["address"]
            : ""
    );

    $paymentMethod = trim(
        is_string($_POST["payment_method"] ?? null)
            ? $_POST["payment_method"]
            : ""
    );

    try {

        // -------------------------------------------------
        // CSRF validation
        // -------------------------------------------------

        if (
            !is_string($postedToken) ||
            !hash_equals($_SESSION["checkout_csrf"], $postedToken)
        ) {
            throw new CheckoutValidationException(
                checkoutText(
                    "checkout_invalid_request",
                    "Invalid or expired request. Please refresh the page and try again.",
                    "অনুরোধটি অবৈধ অথবা মেয়াদোত্তীর্ণ। পৃষ্ঠাটি রিফ্রেশ করে আবার চেষ্টা করুন।"
                )
            );
        }

        // -------------------------------------------------
        // Payment method validation
        //
        // Validator checks the canonical supported method.
        // Actual enabled status is checked again inside the
        // transaction below.
        // -------------------------------------------------

        if (!Validator::isValidPaymentMethod($paymentMethod)) {
            throw new CheckoutValidationException(
                checkoutText(
                    "checkout_invalid_payment",
                    "Please select a valid payment method.",
                    "অনুগ্রহ করে একটি সঠিক পেমেন্ট পদ্ধতি নির্বাচন করুন।"
                )
            );
        }

        // -------------------------------------------------
        // Customer name validation
        // -------------------------------------------------

        if (!Validator::isValidName($customerName, 2, 150)) {
            throw new CheckoutValidationException(
                checkoutText(
                    "checkout_invalid_name",
                    "Please enter a valid customer name.",
                    "অনুগ্রহ করে সঠিক গ্রাহকের নাম লিখুন।"
                )
            );
        }

        // -------------------------------------------------
        // Phone validation
        // -------------------------------------------------

        if (!Validator::isValidPhone($phone)) {
            throw new CheckoutValidationException(
                checkoutText(
                    "checkout_invalid_phone",
                    "Please enter a valid phone number.",
                    "অনুগ্রহ করে সঠিক ফোন নম্বর লিখুন।"
                )
            );
        }

        // -------------------------------------------------
        // Delivery address validation
        // -------------------------------------------------

        if (!Validator::isValidAddress($address)) {
            throw new CheckoutValidationException(
                checkoutText(
                    "checkout_invalid_address",
                    "Please enter a complete delivery address.",
                    "অনুগ্রহ করে সম্পূর্ণ ডেলিভারি ঠিকানা লিখুন।"
                )
            );
        }

        // -------------------------------------------------
        // Cart validation
        // -------------------------------------------------

        if (
            empty($_SESSION["cart"]) ||
            !is_array($_SESSION["cart"])
        ) {
            throw new CheckoutValidationException(
                checkoutText(
                    "checkout_empty_cart",
                    "Your cart is empty. Please add products before checkout.",
                    "আপনার কার্ট খালি। চেকআউটের আগে পণ্য যোগ করুন।"
                )
            );
        }

        $cart = $_SESSION["cart"];
        $normalizedCart = [];

        foreach ($cart as $productId => $quantity) {

            if (
                !Validator::isPositiveInteger($productId) ||
                !Validator::isValidQuantity($quantity)
            ) {
                throw new CheckoutValidationException(
                    checkoutText(
                        "checkout_invalid_cart_item",
                        "Your cart contains an invalid product or quantity. Please review your cart.",
                        "আপনার কার্টে অবৈধ পণ্য অথবা পরিমাণ রয়েছে। অনুগ্রহ করে কার্ট যাচাই করুন।"
                    )
                );
            }

            $normalizedCart[(int)$productId] = (int)$quantity;
        }

        if (count($normalizedCart) !== count($cart)) {
            throw new CheckoutValidationException(
                checkoutText(
                    "checkout_invalid_cart",
                    "Your cart contains invalid items. Please review your cart.",
                    "আপনার কার্টে অবৈধ পণ্য রয়েছে। অনুগ্রহ করে কার্ট যাচাই করুন।"
                )
            );
        }

        $productIds = array_keys($normalizedCart);
        sort($productIds);

        // -------------------------------------------------
        // Start database transaction
        // -------------------------------------------------

        $pdo->beginTransaction();

        // -------------------------------------------------
        // Recheck selected manual payment method
        //
        // This check is performed inside the transaction.
        // FOR UPDATE locks the setting row while the order
        // is being created.
        //
        // A disabled method, gateway method, unknown method,
        // or forged POST value cannot pass this check.
        // -------------------------------------------------

        if ($paymentMethod !== "Cash on Delivery") {

            $methodCode = array_search(
                $paymentMethod,
                $manualPaymentMethods,
                true
            );

            if ($methodCode === false) {
                throw new CheckoutValidationException(
                    checkoutText(
                        "checkout_invalid_payment",
                        "Please select a valid payment method.",
                        "অনুগ্রহ করে একটি সঠিক পেমেন্ট পদ্ধতি নির্বাচন করুন।"
                    )
                );
            }

            $paymentCheckStmt = $pdo->prepare("
                SELECT method_code
                FROM payment_method_settings
                WHERE method_code = ?
                  AND enabled = 1
                  AND mode = 'manual'
                LIMIT 1
                FOR UPDATE
            ");

            $paymentCheckStmt->execute([$methodCode]);

            $isAlwaysAvailableWallet = in_array(
                $methodCode,
                ["bkash", "nagad", "rocket", "upay"],
                true
            );

            if (
                !$isAlwaysAvailableWallet &&
                !$paymentCheckStmt->fetch(PDO::FETCH_ASSOC)
            ) {
                throw new CheckoutValidationException(
                    checkoutText(
                        "checkout_payment_disabled",
                        "This payment method is currently unavailable. Please select another payment method.",
                        "এই পেমেন্ট পদ্ধতিটি বর্তমানে চালু নেই। অনুগ্রহ করে অন্য পেমেন্ট পদ্ধতি নির্বাচন করুন।"
                    )
                );
            }
        }

        $orderItems = [];
        $grandTotal = 0.0;
        $totalQuantity = 0;

        // -------------------------------------------------
        // Lock and verify each product
        // -------------------------------------------------

        foreach ($productIds as $productId) {

            $quantity = $normalizedCart[$productId];

            $stmt = $pdo->prepare("
                SELECT id, name, price, stock_quantity, status
                FROM products
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([$productId]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$product ||
                strtolower(trim((string)$product["status"])) !== "active"
            ) {
                throw new CheckoutValidationException(
                    checkoutText(
                        "checkout_product_unavailable",
                        "A product in your cart is no longer available. Please review your cart.",
                        "আপনার কার্টের একটি পণ্য আর উপলব্ধ নেই। অনুগ্রহ করে কার্ট যাচাই করুন।"
                    )
                );
            }

            // ---------------------------------------------
            // Product price validation
            // ---------------------------------------------

            if (!Validator::isValidPrice($product["price"])) {
                throw new CheckoutValidationException(
                    checkoutText(
                        "checkout_invalid_price",
                        "Invalid product price. Please contact the administrator.",
                        "পণ্যের মূল্য সঠিক নয়। অনুগ্রহ করে অ্যাডমিনের সাথে যোগাযোগ করুন।"
                    )
                );
            }

            $stock = (int)$product["stock_quantity"];
            $price = (float)$product["price"];

            // ---------------------------------------------
            // Stock validation
            // ---------------------------------------------

            if ($quantity > $stock) {

                $message = languageText(
                    "Insufficient stock for " .
                    $product["name"] .
                    ". Available quantity: " .
                    $stock .
                    ".",
                    $product["name"] .
                    " পণ্যের পর্যাপ্ত স্টক নেই। উপলব্ধ পরিমাণ: " .
                    $stock .
                    "।"
                );

                throw new CheckoutValidationException($message);
            }

            $subtotal = $price * $quantity;

            $orderItems[] = [
                "product_id" => $productId,
                "quantity" => $quantity,
                "unit_price" => $price,
                "subtotal" => $subtotal
            ];

            $grandTotal += $subtotal;
            $totalQuantity += $quantity;
        }

        if (empty($orderItems)) {
            throw new CheckoutValidationException(
                checkoutText(
                    "checkout_no_products",
                    "No valid products were found in your cart.",
                    "আপনার কার্টে কোনো সঠিক পণ্য পাওয়া যায়নি।"
                )
            );
        }

        // -------------------------------------------------
        // Create main order
        // -------------------------------------------------

        $firstItem = $orderItems[0];

        $stmt = $pdo->prepare("
            INSERT INTO orders (
                user_id,
                product_id,
                customer_name,
                phone,
                address,
                quantity,
                unit_price,
                total_price,
                status,
                payment_method,
                payment_status
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?,
                'Pending', ?, 'Pending'
            )
        ");

        $stmt->execute([
            $userId,
            $firstItem["product_id"],
            $customerName,
            $phone,
            $address,
            $firstItem["quantity"],
            $firstItem["unit_price"],
            $grandTotal,
            $paymentMethod
        ]);

        $orderId = (int)$pdo->lastInsertId();

        if ($orderId < 1) {
            throw new RuntimeException("Order creation failed.");
        }

        // -------------------------------------------------
        // Insert all order items
        // -------------------------------------------------

        $itemStmt = $pdo->prepare("
            INSERT INTO order_items (
                order_id,
                product_id,
                quantity,
                unit_price,
                subtotal
            ) VALUES (?, ?, ?, ?, ?)
        ");

        // -------------------------------------------------
        // Deduct stock
        // -------------------------------------------------

        $stockStmt = $pdo->prepare("
            UPDATE products
            SET stock_quantity = stock_quantity - ?
            WHERE id = ?
              AND LOWER(status) = 'active'
              AND stock_quantity >= ?
        ");

        foreach ($orderItems as $item) {

            $itemStmt->execute([
                $orderId,
                $item["product_id"],
                $item["quantity"],
                $item["unit_price"],
                $item["subtotal"]
            ]);

            $stockStmt->execute([
                $item["quantity"],
                $item["product_id"],
                $item["quantity"]
            ]);

            if ($stockStmt->rowCount() !== 1) {
                throw new CheckoutValidationException(
                    checkoutText(
                        "checkout_stock_changed",
                        "Stock changed while processing your order. Please try again.",
                        "আপনার অর্ডার প্রক্রিয়াকরণের সময় স্টক পরিবর্তিত হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
                    )
                );
            }
        }

        // -------------------------------------------------
        // Notifications
        // -------------------------------------------------

        solarmanCreateNotification(
            $pdo,
            $userId,
            "order_placed",
            "Order placed successfully",
            "Your order #" . $orderId .
                " has been placed and is awaiting order processing and payment completion.",
            "/SolarMan/user/my_orders.php"
        );

        solarmanNotifyAdmins(
            $pdo,
            "new_order",
            "New customer order",
            "A new order #" . $orderId . " has been placed.",
            "/SolarMan/admin/manage_orders.php"
        );

        // -------------------------------------------------
        // Commit order
        // -------------------------------------------------

        $pdo->commit();

        $_SESSION["cart"] = [];
        $_SESSION["checkout_csrf"] = bin2hex(random_bytes(32));

        $_SESSION["checkout_success"] = [
            "order_id" => $orderId,
            "total" => $grandTotal,
            "quantity" => $totalQuantity,
            "payment_method" => $paymentMethod
        ];

        header("Location: " . $checkoutUrl);
        exit;

    } catch (CheckoutValidationException $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error = $exception->getMessage();

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log("Checkout Error: " . $exception->getMessage());

        $error = checkoutText(
            "checkout_general_error",
            "Something went wrong while placing your order. Please try again.",
            "আপনার অর্ডার সম্পন্ন করার সময় সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।"
        );
    }
}

// ---------------------------------------------------------
// Load current cart information for display
// ---------------------------------------------------------

try {

    $checkoutCart = loadCheckoutCart($pdo, $_SESSION["cart"]);

} catch (Throwable $exception) {

    error_log("Checkout Cart Error: " . $exception->getMessage());

    $checkoutCart = [
        "items" => [],
        "total" => 0,
        "total_quantity" => 0,
        "available" => false
    ];

    $error = $error ?: checkoutText(
        "checkout_load_error",
        "Unable to load your cart. Please try again.",
        "আপনার কার্ট লোড করা যাচ্ছে না। অনুগ্রহ করে আবার চেষ্টা করুন।"
    );
}

// ---------------------------------------------------------
// Checkout availability
// ---------------------------------------------------------

$canCheckout =
    !empty($checkoutCart["items"]) &&
    $checkoutCart["available"] &&
    empty($success);

$htmlLang = $lang === "en" ? "en" : "bn";

?>

<!DOCTYPE html>
<html lang="<?= e($htmlLang) ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(checkoutText("checkout_title", "Checkout - SolarMan", "চেকআউট - SolarMan")) ?>
    </title>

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
            margin-bottom: 15px;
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
            color: #fff;
            font-size: 11px;
            border-radius: 20px;
            text-align: center;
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

        .explore-link {
            display: inline-block;
            margin-bottom: 20px;
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
        }

        .explore-link:hover {
            text-decoration: underline;
        }

        h1,
        h2,
        h3 {
            color: #176b43;
        }

        h1 {
            margin-top: 0;
            margin-bottom: 20px;
        }

        .checkout-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.4fr) minmax(300px, 1fr);
            gap: 22px;
            align-items: start;
        }

        .form-box,
        .summary-box,
        .success-box {
            background: #fff;
            padding: 25px;
            border-radius: 12px;
            margin-bottom: 22px;
            box-shadow: 0 3px 12px #0000000d;
            min-width: 0;
        }

        .form-box h2,
        .summary-box h2 {
            margin-top: 0;
            margin-bottom: 20px;
        }

        label {
            display: block;
            font-weight: bold;
            margin-bottom: 7px;
        }

        input,
        textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccc;
            border-radius: 7px;
            font-size: 15px;
            font-family: Arial, sans-serif;
            margin-bottom: 17px;
            background: #fff;
            color: #24352c;
        }

        textarea {
            min-height: 110px;
            resize: vertical;
        }

        input:focus,
        textarea:focus {
            outline: none;
            border-color: #176b43;
            box-shadow: 0 0 0 2px #176b4320;
        }

        .btn {
            display: inline-block;
            padding: 12px 20px;
            border: none;
            border-radius: 7px;
            background: #176b43;
            color: #fff;
            font-size: 15px;
            font-weight: bold;
            text-decoration: none;
            cursor: pointer;
            text-align: center;
        }

        .btn:hover:not(:disabled) {
            background: #267447;
        }

        .btn:disabled {
            background: #94a3b8;
            cursor: not-allowed;
        }

        .btn-full {
            width: 100%;
        }

        .notice {
            padding: 12px 15px;
            border-radius: 8px;
            margin-bottom: 18px;
            line-height: 1.6;
        }

        .notice.error {
            background: #ffe8e8;
            color: #a40000;
        }

        .notice.success {
            background: #e0f4e8;
            color: #176b43;
        }

        .notice.warning {
            background: #fff4d6;
            color: #795500;
        }

        .payment-section-label {
            margin-bottom: 10px;
        }

        .payment-method-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 11px;
            margin-bottom: 17px;
        }

        .payment-option {
            position: relative;
            display: flex;
            align-items: center;
            gap: 11px;
            min-height: 76px;
            padding: 12px;
            margin: 0;
            border: 1px solid #dce5df;
            border-radius: 10px;
            background: #fff;
            cursor: pointer;
            transition: border-color 0.2s, background 0.2s, box-shadow 0.2s;
        }

        .payment-option:hover:not(.disabled) {
            border-color: #176b43;
            background: #f7fbf8;
        }

        .payment-option.selected {
            border: 2px solid #176b43;
            padding: 11px;
            background: #f0f8f2;
            box-shadow: 0 0 0 2px #176b4310;
        }

        .payment-option input[type="radio"] {
            width: 17px;
            height: 17px;
            margin: 0;
            padding: 0;
            flex-shrink: 0;
            accent-color: #176b43;
            cursor: pointer;
        }

        .payment-brand {
            display: flex;
            justify-content: center;
            align-items: center;
            width: 55px;
            height: 42px;
            padding: 2px;
            flex-shrink: 0;
            background: transparent;
            border: none;
            border-radius: 5px;
            overflow: hidden;
        }

        .payment-brand img {
            display: block;
            width: 100%;
            height: 100%;
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
            object-position: center;
        }

        .payment-option-info {
            display: flex;
            flex-direction: column;
            gap: 4px;
            min-width: 0;
        }

        .payment-option-name {
            color: #24352c;
            font-size: 14px;
            font-weight: bold;
            line-height: 1.3;
        }

        .payment-option-status {
            color: #64746a;
            font-size: 11px;
            font-weight: normal;
            line-height: 1.3;
        }

        .payment-option.disabled {
            background: #f6f7f7;
            border-color: #e4e8e5;
            cursor: not-allowed;
            opacity: 0.68;
        }

        .payment-option.disabled .payment-option-name {
            color: #65716a;
        }

        .coming-soon {
            display: inline-block;
            width: fit-content;
            padding: 2px 6px;
            border-radius: 4px;
            background: #edf0f2;
            color: #66736a;
            font-size: 10px;
            font-weight: bold;
        }

        .payment-instructions {
            display: none;
            padding: 14px;
            margin: 0 0 18px;
            background: #eaf5ee;
            border-left: 4px solid #176b43;
            border-radius: 7px;
            line-height: 1.6;
        }

        .payment-instructions p {
            margin-bottom: 8px;
        }

        .payment-instructions p:last-child {
            margin-bottom: 0;
        }

        .payment-note {
            font-size: 13px;
            color: #66736a;
            line-height: 1.6;
            margin-top: 12px;
        }

        .product-item {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 13px 0;
            border-bottom: 1px solid #e5eae6;
        }

        .product-item:last-child {
            border-bottom: none;
        }

        .product-image {
            width: 65px;
            height: 65px;
            object-fit: contain;
            border: 1px solid #eee;
            border-radius: 8px;
            padding: 5px;
            background: #fff;
            flex-shrink: 0;
        }

        .product-info {
            flex: 1;
            min-width: 0;
        }

        .product-name {
            font-weight: bold;
            margin-bottom: 5px;
            overflow-wrap: anywhere;
        }

        .product-details {
            font-size: 13px;
            color: #66736a;
            line-height: 1.5;
        }

        .product-subtotal {
            font-weight: bold;
            color: #176b43;
            white-space: nowrap;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 12px 0;
            border-top: 1px solid #e5eae6;
            font-size: 15px;
        }

        .grand-total {
            color: #176b43;
            font-size: 20px;
            font-weight: bold;
        }

        .success-box {
            border-left: 5px solid #176b43;
        }

        .success-box h2 {
            margin-top: 0;
        }

        .success-details {
            background: #f3f8f4;
            padding: 15px;
            border-radius: 8px;
            margin: 18px 0;
            line-height: 1.8;
            overflow-wrap: anywhere;
        }

        .success-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 20px;
        }

        .secondary-btn {
            display: inline-block;
            padding: 11px 17px;
            border: 1px solid #176b43;
            border-radius: 7px;
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
        }

        .secondary-btn:hover {
            background: #eaf5ee;
        }

        .empty-message {
            padding: 20px;
            text-align: center;
            color: #66736a;
            line-height: 1.6;
        }

        .text-link {
            color: #176b43;
            font-weight: bold;
            text-decoration: none;
        }

        .text-link:hover {
            text-decoration: underline;
        }

        footer {
            text-align: center;
            color: #718078;
            font-size: 13px;
            margin-top: 25px;
        }

        @media (max-width: 850px) {
            .checkout-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 700px) {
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

            .language-switcher {
                width: 150px;
                margin: 0;
            }

            .form-box,
            .summary-box,
            .success-box {
                padding: 18px;
            }
        }

        @media (max-width: 420px) {
            .product-image {
                width: 52px;
                height: 52px;
            }

            .product-item {
                gap: 8px;
            }

            .product-subtotal {
                font-size: 13px;
            }

            .success-actions {
                flex-direction: column;
            }

            .success-actions a {
                text-align: center;
            }

            .payment-method-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>

</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>



    <?php if ($error !== ""): ?>
        <div class="notice error" role="alert">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <?php if (is_array($success)): ?>

        <div class="success-box">

            <h2>
                <?= e(checkoutText("order_success_heading", "Order Placed Successfully!", "অর্ডার সফলভাবে সম্পন্ন হয়েছে!")) ?>
            </h2>

            <p>
                <?= e(checkoutText(
                    "order_success_message",
                    "Thank you for shopping with SolarMan. Your order has been received successfully.",
                    "SolarMan থেকে কেনাকাটা করার জন্য ধন্যবাদ। আপনার অর্ডারটি সফলভাবে গ্রহণ করা হয়েছে।"
                )) ?>
            </p>

            <div class="success-details">

                <strong><?= e(checkoutText("order_id", "Order ID:", "অর্ডার আইডি:")) ?></strong>
                #<?= e($success["order_id"] ?? "") ?><br>

                <strong><?= e(checkoutText("total_products", "Total Products:", "মোট পণ্য:")) ?></strong>
                <?= e($success["quantity"] ?? 0) ?><br>

                <strong><?= e(checkoutText("total_amount", "Total Amount:", "মোট মূল্য:")) ?></strong>
                ৳<?= number_format((float)($success["total"] ?? 0), 2) ?><br>

                <strong><?= e(checkoutText("payment_method", "Payment Method:", "পেমেন্ট পদ্ধতি:")) ?></strong>
                <?= e($success["payment_method"] ?? "") ?><br>

                <strong><?= e(checkoutText("order_status", "Order Status:", "অর্ডারের অবস্থা:")) ?></strong>
                <?= e(checkoutText("pending", "Pending", "অপেক্ষমাণ")) ?><br>

                <strong><?= e(checkoutText("payment_status", "Payment Status:", "পেমেন্টের অবস্থা:")) ?></strong>
                <?= e(checkoutText("pending", "Pending", "অপেক্ষমাণ")) ?>

            </div>

            <?php if (
                isset($success["payment_method"]) &&
                $success["payment_method"] !== "Cash on Delivery"
            ): ?>

                <div class="notice warning">
                    <?= e(languageText(
                        "Your order is placed. Please submit your " .
                        $success["payment_method"] .
                        " payment details to complete payment verification.",
                        "আপনার অর্ডারটি সম্পন্ন হয়েছে। পেমেন্ট যাচাই সম্পন্ন করার জন্য অনুগ্রহ করে আপনার " .
                        $success["payment_method"] .
                        " পেমেন্টের তথ্য জমা দিন।"
                    )) ?>
                </div>

                <div class="success-actions">

                    <a
                        href="submit_payment.php?order_id=<?= (int)($success["order_id"] ?? 0) ?>&lang=<?= e(rawurlencode($lang)) ?>"
                        class="btn"
                    >
                        <?= e(checkoutText("submit_payment_details", "Submit Payment Details", "পেমেন্টের তথ্য জমা দিন")) ?>
                    </a>

                    <a href="my_orders.php?lang=<?= e(rawurlencode($lang)) ?>" class="secondary-btn">
                        <?= e(checkoutText("view_my_orders", "View My Orders", "আমার অর্ডার দেখুন")) ?>
                    </a>

                    <a href="<?= e($productsUrl) ?>" class="secondary-btn">
                        <?= e(checkoutText("continue_shopping", "Continue Shopping", "কেনাকাটা চালিয়ে যান")) ?>
                    </a>

                </div>

            <?php else: ?>

                <div class="notice success">
                    <?= e(checkoutText(
                        "cod_success_message",
                        "You selected Cash on Delivery. You can pay when your order is delivered.",
                        "আপনি ক্যাশ অন ডেলিভারি নির্বাচন করেছেন। পণ্য ডেলিভারির সময় মূল্য পরিশোধ করতে পারবেন।"
                    )) ?>
                </div>

                <div class="success-actions">

                    <a href="my_orders.php?lang=<?= e(rawurlencode($lang)) ?>" class="btn">
                        <?= e(checkoutText("view_my_orders", "View My Orders", "আমার অর্ডার দেখুন")) ?>
                    </a>

                    <a href="<?= e($productsUrl) ?>" class="secondary-btn">
                        <?= e(checkoutText("continue_shopping", "Continue Shopping", "কেনাকাটা চালিয়ে যান")) ?>
                    </a>

                </div>

            <?php endif; ?>

        </div>

    <?php else: ?>

        <?php if (!$checkoutCart["available"]): ?>

            <div class="notice warning">

                <?= e(checkoutText(
                    "checkout_stock_warning",
                    "Some products in your cart are unavailable or have insufficient stock. Please review your cart before placing your order.",
                    "আপনার কার্টের কিছু পণ্য উপলব্ধ নেই অথবা পর্যাপ্ত স্টক নেই। অর্ডার দেওয়ার আগে অনুগ্রহ করে কার্ট যাচাই করুন।"
                )) ?>

                <br><br>

                <a href="<?= e($cartUrl) ?>" class="text-link">
                    <?= e(checkoutText("go_to_cart", "Go to Cart", "কার্টে যান")) ?>
                </a>

            </div>

        <?php endif; ?>

        <div class="checkout-grid">

            <div class="form-box">

                <h2>
                    <?= e(checkoutText("delivery_information", "Delivery Information", "ডেলিভারির তথ্য")) ?>
                </h2>

                <form method="POST" action="<?= e($checkoutUrl) ?>">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($_SESSION["checkout_csrf"]) ?>"
                    >

                    <label for="customer_name">
                        <?= e(checkoutText("customer_name", "Customer Name", "গ্রাহকের নাম")) ?>
                    </label>

                    <input
                        type="text"
                        id="customer_name"
                        name="customer_name"
                        value="<?= e($customerName) ?>"
                        minlength="2"
                        maxlength="150"
                        autocomplete="name"
                        required
                    >

                    <label for="phone">
                        <?= e(checkoutText("phone_number", "Phone Number", "ফোন নম্বর")) ?>
                    </label>

                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        value="<?= e($phone) ?>"
                        maxlength="20"
                        autocomplete="tel"
                        placeholder="<?= e(checkoutText("phone_placeholder", "Enter your phone number", "আপনার ফোন নম্বর লিখুন")) ?>"
                        required
                    >

                    <label for="address">
                        <?= e(checkoutText("delivery_address", "Delivery Address", "ডেলিভারি ঠিকানা")) ?>
                    </label>

                    <textarea
                        id="address"
                        name="address"
                        minlength="10"
                        maxlength="2000"
                        autocomplete="street-address"
                        placeholder="<?= e(checkoutText("address_placeholder", "Enter your complete delivery address", "আপনার সম্পূর্ণ ডেলিভারি ঠিকানা লিখুন")) ?>"
                        required
                    ><?= e($address) ?></textarea>

                    <label class="payment-section-label">
                        <?= e(checkoutText("select_payment_method", "Select Payment Method", "পেমেন্ট পদ্ধতি নির্বাচন করুন")) ?>
                    </label>

                    <div class="payment-method-grid">

                        <!-- Cash on Delivery -->

                        <label class="payment-option" data-payment-option>
                            <input
                                type="radio"
                                name="payment_method"
                                value="Cash on Delivery"
                                <?= $paymentMethod === "Cash on Delivery" ? "checked" : "" ?>
                                required
                            >

                            <span class="payment-brand">
                                <img
                                    src="<?= e($paymentLogos["cod"]) ?>"
                                    alt="Cash on Delivery"
                                >
                            </span>

                            <span class="payment-option-info">
                                <span class="payment-option-name">
                                    <?= e(checkoutText("cash_on_delivery", "Cash on Delivery", "ক্যাশ অন ডেলিভারি")) ?>
                                </span>
                            </span>
                        </label>

                        <!-- bKash -->

                        <?php if (in_array("bKash", $allowedPaymentMethods, true)): ?>
                        <label class="payment-option" data-payment-option>
                            <input
                                type="radio"
                                name="payment_method"
                                value="bKash"
                                <?= $paymentMethod === "bKash" ? "checked" : "" ?>
                            >

                            <span class="payment-brand">
                                <img
                                    src="<?= e($paymentLogos["bkash"]) ?>"
                                    alt="bKash"
                                >
                            </span>

                            <span class="payment-option-info">
                                <span class="payment-option-name">bKash</span>
                            </span>
                        </label>
                        <?php endif; ?>

                        <!-- Nagad -->

                        <?php if (in_array("Nagad", $allowedPaymentMethods, true)): ?>
                        <label class="payment-option" data-payment-option>
                            <input
                                type="radio"
                                name="payment_method"
                                value="Nagad"
                                <?= $paymentMethod === "Nagad" ? "checked" : "" ?>
                            >

                            <span class="payment-brand">
                                <img
                                    src="<?= e($paymentLogos["nagad"]) ?>"
                                    alt="Nagad"
                                >
                            </span>

                            <span class="payment-option-info">
                                <span class="payment-option-name">Nagad</span>
                            </span>
                        </label>
                        <?php endif; ?>

                        <!-- Rocket -->

                        <?php if (in_array("Rocket", $allowedPaymentMethods, true)): ?>
                        <label class="payment-option" data-payment-option>
                            <input
                                type="radio"
                                name="payment_method"
                                value="Rocket"
                                <?= $paymentMethod === "Rocket" ? "checked" : "" ?>
                            >

                            <span class="payment-brand">
                                <img
                                    src="<?= e($paymentLogos["rocket"]) ?>"
                                    alt="Rocket"
                                >
                            </span>

                            <span class="payment-option-info">
                                <span class="payment-option-name">Rocket</span>
                            </span>
                        </label>
                        <?php endif; ?>

                        <!-- Bank Transfer -->

                        <?php if (in_array("Bank Transfer", $allowedPaymentMethods, true)): ?>
                        <label class="payment-option" data-payment-option>
                            <input
                                type="radio"
                                name="payment_method"
                                value="Bank Transfer"
                                <?= $paymentMethod === "Bank Transfer" ? "checked" : "" ?>
                            >

                            <span class="payment-brand">
                                <img
                                    src="<?= e($paymentLogos["bank"]) ?>"
                                    alt="Bank Transfer"
                                >
                            </span>

                            <span class="payment-option-info">
                                <span class="payment-option-name">Bank Transfer</span>
                            </span>
                        </label>
                        <?php endif; ?>

                        <!-- upay -->

                        <?php if (in_array("upay", $allowedPaymentMethods, true)): ?>
                        <label class="payment-option" data-payment-option>
                            <input
                                type="radio"
                                name="payment_method"
                                value="upay"
                                <?= $paymentMethod === "upay" ? "checked" : "" ?>
                            >

                            <span class="payment-brand">
                                <img
                                    src="<?= e($paymentLogos["upay"]) ?>"
                                    alt="upay"
                                >
                            </span>

                            <span class="payment-option-info">
                                <span class="payment-option-name">upay</span>
                            </span>
                        </label>
                        <?php endif; ?>

                        <!-- Google Pay - Coming Soon -->

                        <div class="payment-option disabled" aria-disabled="true">

                            <span class="payment-brand">
                                <img
                                    src="<?= e($paymentLogos["gpay"]) ?>"
                                    alt="Google Pay"
                                >
                            </span>

                            <span class="payment-option-info">
                                <span class="payment-option-name">
                                    Google Pay
                                </span>

                                <span class="coming-soon">
                                    <?= e(checkoutText(
                                        "coming_soon",
                                        "Coming Soon",
                                        "শীঘ্রই আসছে"
                                    )) ?>
                                </span>
                            </span>

                        </div>

                        <!-- Debit / Credit Card - Coming Soon -->

                        <div class="payment-option disabled" aria-disabled="true">

                            <span class="payment-brand">
                                <img
                                    src="<?= e($paymentLogos["card"]) ?>"
                                    alt="Debit and Credit Cards"
                                >
                            </span>

                            <span class="payment-option-info">
                                <span class="payment-option-name">
                                    <?= e(checkoutText("debit_credit_card", "Debit / Credit Card", "ডেবিট / ক্রেডিট কার্ড")) ?>
                                </span>

                                <span class="coming-soon">
                                    <?= e(checkoutText("coming_soon", "Coming Soon", "শীঘ্রই আসছে")) ?>
                                </span>
                            </span>

                        </div>

                    </div>

                    <div
                        class="payment-instructions"
                        id="paymentInstructions"
                    >

                        <strong>
                            <?= e(checkoutText("mobile_payment_instructions", "Mobile Payment Instructions", "মোবাইল পেমেন্ট নির্দেশনা")) ?>
                        </strong>

                        <p>
                            <?= e(checkoutText(
                                "mobile_payment_step_one",
                                "After placing your order, open the payment submission page and provide your sender number and transaction ID.",
                                "অর্ডার দেওয়ার পর পেমেন্ট জমা দেওয়ার পৃষ্ঠায় গিয়ে আপনার প্রেরকের নম্বর এবং ট্রানজেকশন আইডি প্রদান করুন।"
                            )) ?>
                        </p>

                        <p>
                            <?= e(checkoutText(
                                "mobile_payment_step_two",
                                "Your payment will remain pending until the administrator verifies it.",
                                "অ্যাডমিন পেমেন্ট যাচাই না করা পর্যন্ত আপনার পেমেন্ট অপেক্ষমাণ থাকবে।"
                            )) ?>
                        </p>

                    </div>

                    <p class="payment-note">
                        <?= e(checkoutText(
                            "payment_note",
                            "For bKash, Nagad, Rocket, upay or bank transfer, submit your transfer reference after placing the order. Debit/Credit Card will be enabled after a real gateway integration is configured.",
                            "bKash, Nagad, Rocket, upay অথবা ব্যাংক ট্রান্সফারের ক্ষেত্রে অর্ডারের পর ট্রান্সফার রেফারেন্স জমা দিন। বাস্তব গেটওয়ে যুক্ত হলে কার্ড পেমেন্ট চালু হবে।"
                        )) ?>
                    </p>

                    <button
                        type="submit"
                        class="btn btn-full"
                        <?= !$canCheckout ? "disabled" : "" ?>
                    >
                        <?= e(checkoutText("place_order", "Place Order", "অর্ডার নিশ্চিত করুন")) ?>
                    </button>

                </form>

            </div>

            <div class="summary-box">

                <h2>
                    <?= e(checkoutText("order_summary", "Order Summary", "অর্ডারের সারসংক্ষেপ")) ?>
                </h2>

                <?php if (!empty($checkoutCart["items"])): ?>

                    <?php foreach ($checkoutCart["items"] as $item): ?>

                        <div class="product-item">

                            <img
                                src="<?= e(checkoutProductImageUrl($item["image"])) ?>"
                                alt="<?= e($item["name"]) ?>"
                                class="product-image"
                                onerror="this.onerror=null;this.src='/SolarMan/assets/images/solarman-logo.png';"
                            >

                            <div class="product-info">

                                <div class="product-name">
                                    <?= e($item["name"]) ?>
                                </div>

                                <div class="product-details">
                                    ৳<?= number_format($item["price"], 2) ?>
                                    × <?= e($item["quantity"]) ?>
                                </div>

                            </div>

                            <div class="product-subtotal">
                                ৳<?= number_format($item["subtotal"], 2) ?>
                            </div>

                        </div>

                    <?php endforeach; ?>

                    <div class="total-row">

                        <span>
                            <?= e(checkoutText("total_quantity", "Total Quantity", "মোট পরিমাণ")) ?>
                        </span>

                        <strong>
                            <?= e($checkoutCart["total_quantity"]) ?>
                        </strong>

                    </div>

                    <div class="total-row grand-total">

                        <span>
                            <?= e(checkoutText("total_amount", "Total Amount", "মোট মূল্য")) ?>
                        </span>

                        <span>
                            ৳<?= number_format($checkoutCart["total"], 2) ?>
                        </span>

                    </div>

                <?php else: ?>

                    <div class="empty-message">

                        <?= e(checkoutText(
                            "no_available_products",
                            "No available products found in your cart.",
                            "আপনার কার্টে কোনো উপলব্ধ পণ্য পাওয়া যায়নি।"
                        )) ?>

                        <br><br>

                        <a href="<?= e($cartUrl) ?>" class="text-link">
                            <?= e(checkoutText("return_to_cart", "Return to Cart", "কার্টে ফিরে যান")) ?>
                        </a>

                    </div>

                <?php endif; ?>

            </div>

        </div>

    <?php endif; ?>

    <footer>
        © <?= date("Y") ?> SolarMan.
        <?= e(checkoutText("all_rights_reserved", "All Rights Reserved.", "সর্বস্বত্ব সংরক্ষিত।")) ?>
    </footer>

</div>

<script>
    const paymentRadios = document.querySelectorAll(
        'input[name="payment_method"]'
    );

    const paymentInstructions = document.getElementById(
        "paymentInstructions"
    );

    const mobilePaymentMethods = [
        "bKash",
        "Nagad",
        "Rocket",
        "upay",
        "Bank Transfer"
    ];

    function updatePaymentSelection() {
        let selectedMethod = "";

        paymentRadios.forEach(function (radio) {
            const option = radio.closest("[data-payment-option]");

            if (option) {
                option.classList.toggle("selected", radio.checked);
            }

            if (radio.checked) {
                selectedMethod = radio.value;
            }
        });

        if (paymentInstructions) {
            paymentInstructions.style.display =
                mobilePaymentMethods.includes(selectedMethod)
                    ? "block"
                    : "none";
        }
    }

    paymentRadios.forEach(function (radio) {
        radio.addEventListener("change", updatePaymentSelection);
    });

    updatePaymentSelection();
</script>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
