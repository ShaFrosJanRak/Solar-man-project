<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function orderText(
    string $key,
    string $english,
    string $bangla
): string {
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Translate known order errors
// ---------------------------------------------------------

function orderErrorText(string $error): string
{
    $translations = [
        "Your session has expired. Please refresh the page and try again." =>
            "আপনার সেশনের মেয়াদ শেষ হয়েছে। অনুগ্রহ করে পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।",

        "Please enter your full name." =>
            "অনুগ্রহ করে আপনার পূর্ণ নাম লিখুন।",

        "Your name is too long." =>
            "আপনার নামটি অনেক বড়।",

        "Please enter your phone number." =>
            "অনুগ্রহ করে আপনার ফোন নম্বর লিখুন।",

        "Please enter a valid phone number." =>
            "অনুগ্রহ করে একটি সঠিক ফোন নম্বর লিখুন।",

        "Please enter your delivery address." =>
            "অনুগ্রহ করে আপনার ডেলিভারির ঠিকানা লিখুন।",

        "Your delivery address is too long." =>
            "আপনার ডেলিভারির ঠিকানাটি অনেক বড়।",

        "Please enter a valid quantity." =>
            "অনুগ্রহ করে সঠিক পরিমাণ লিখুন।",

        "Please select a valid payment method." =>
            "অনুগ্রহ করে একটি সঠিক পেমেন্ট পদ্ধতি নির্বাচন করুন।",

        "Unable to load product information. Please try again." =>
            "পণ্যের তথ্য লোড করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।",

        "This product is unavailable or no longer active." =>
            "এই পণ্যটি বর্তমানে পাওয়া যাচ্ছে না অথবা সক্রিয় নেই।",

        "This product is currently unavailable." =>
            "এই পণ্যটি বর্তমানে পাওয়া যাচ্ছে না।",

        "The product price is currently invalid." =>
            "পণ্যটির মূল্য বর্তমানে সঠিক নয়।",

        "Unable to place your order. Please try again." =>
            "আপনার অর্ডার সম্পন্ন করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।",

        "The available stock has changed. Please try again." =>
            "পণ্যের স্টকের পরিমাণ পরিবর্তিত হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।",

        "Something went wrong while placing your order. Please try again." =>
            "অর্ডার করার সময় একটি সমস্যা হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।",

        "Unable to refresh product information." =>
            "পণ্যের তথ্য আপডেট করা সম্ভব হয়নি।",

        "Product information is not available." =>
            "পণ্যের তথ্য পাওয়া যাচ্ছে না।"
    ];

    if (isset($translations[$error])) {
        return languageText($error, $translations[$error]);
    }

    if (
        preg_match(
            '/^Sorry, only ([0-9]+) item\\(s\\) are currently available\\.$/',
            $error,
            $matches
        )
    ) {
        $english = $error;

        $bangla = "দুঃখিত, বর্তমানে মাত্র " .
            $matches[1] .
            "টি পণ্য স্টকে রয়েছে।";

        return languageText($english, $bangla);
    }

    return $error;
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
// Navigation paths
// ---------------------------------------------------------

$dashboardUrl = "/SolarMan/user/user.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/user/profile.php?lang=" . rawurlencode($lang);
$cartUrl = "/SolarMan/user/cart.php?lang=" . rawurlencode($lang);
$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);
$exploreUrl = "/SolarMan/view_products.php?lang=" . rawurlencode($lang);
$ordersUrl = "/SolarMan/user/my_orders.php?lang=" . rawurlencode($lang);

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
    "card" => $paymentLogoPath . "card.png"
];

// ---------------------------------------------------------
// Dynamic cart count
// ---------------------------------------------------------

$cartCount = 0;
$cart = $_SESSION["cart"] ?? [];

if (is_array($cart)) {
    foreach ($cart as $item) {
        if (is_array($item)) {
            $quantityInCart = filter_var(
                $item["quantity"] ?? 1,
                FILTER_VALIDATE_INT
            );
        } else {
            $quantityInCart = filter_var(
                $item,
                FILTER_VALIDATE_INT
            );
        }

        if ($quantityInCart !== false && $quantityInCart > 0) {
            $cartCount += $quantityInCart;
        }
    }
}

// ---------------------------------------------------------
// Product ID
// ---------------------------------------------------------

$product_id = filter_input(
    INPUT_GET,
    "product_id",
    FILTER_VALIDATE_INT
);

if (!$product_id || $product_id < 1) {
    header("Location: " . $exploreUrl);
    exit;
}

$product_id = (int)$product_id;

// ---------------------------------------------------------
// CSRF token
// ---------------------------------------------------------

if (
    !isset($_SESSION["order_csrf"]) ||
    !is_string($_SESSION["order_csrf"]) ||
    strlen($_SESSION["order_csrf"]) !== 64
) {
    $_SESSION["order_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["order_csrf"];

// ---------------------------------------------------------
// Allowed payment methods
// ---------------------------------------------------------

$allowedPaymentMethods = [
    "Cash on Delivery",
    "bKash",
    "Nagad",
    "Rocket",
    "upay"
];

// ---------------------------------------------------------
// Messages and form values
// ---------------------------------------------------------

$message = "";
$error = "";

$customerName = "";
$phone = "";
$address = "";
$quantity = 1;
$paymentMethod = "Cash on Delivery";

$orderSuccess = $_SESSION["order_success"] ?? null;
unset($_SESSION["order_success"]);

// ---------------------------------------------------------
// Fetch product
// ---------------------------------------------------------

$product = null;

try {
    $stmt = $pdo->prepare("
        SELECT *
        FROM products
        WHERE id = ?
          AND LOWER(status) = 'active'
        LIMIT 1
    ");

    $stmt->execute([$product_id]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log(
        "Order product fetch error: " . $exception->getMessage()
    );

    $error = "Unable to load product information. Please try again.";
}

if (!$product && !$error) {
    $error = "This product is unavailable or no longer active.";
}

// ---------------------------------------------------------
// Handle order submission
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST" && $product) {

    $postedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($postedToken) ||
        !is_string($csrfToken) ||
        !hash_equals($csrfToken, $postedToken)
    ) {
        $error = "Your session has expired. Please refresh the page and try again.";

    } else {

        // Read scalar form values safely

        $customerName = isset($_POST["customer_name"]) && is_string($_POST["customer_name"])
            ? trim($_POST["customer_name"])
            : "";

        $phone = isset($_POST["phone"]) && is_string($_POST["phone"])
            ? trim($_POST["phone"])
            : "";

        $address = isset($_POST["address"]) && is_string($_POST["address"])
            ? trim($_POST["address"])
            : "";

        $quantityInput = $_POST["quantity"] ?? 1;

        $quantity = filter_var(
            $quantityInput,
            FILTER_VALIDATE_INT
        );

        $paymentMethod = isset($_POST["payment_method"]) && is_string($_POST["payment_method"])
            ? trim($_POST["payment_method"])
            : "";

        // Validate customer name

        if ($customerName === "") {
            $error = "Please enter your full name.";

        } elseif (mb_strlen($customerName) > 150) {
            $error = "Your name is too long.";

        // Validate phone

        } elseif ($phone === "") {
            $error = "Please enter your phone number.";

        } elseif (!preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
            $error = "Please enter a valid phone number.";

        // Validate address

        } elseif ($address === "") {
            $error = "Please enter your delivery address.";

        } elseif (mb_strlen($address) > 1000) {
            $error = "Your delivery address is too long.";

        // Validate quantity

        } elseif ($quantity === false || $quantity < 1 || $quantity > 100) {
            $error = "Please enter a valid quantity.";

        // Validate payment method

        } elseif (!in_array($paymentMethod, $allowedPaymentMethods, true)) {
            $error = "Please select a valid payment method.";

        } else {

            try {
                $pdo->beginTransaction();

                // Lock product row to prevent simultaneous overselling

                $stmt = $pdo->prepare("
                    SELECT id, name, price, stock_quantity, status
                    FROM products
                    WHERE id = ?
                    FOR UPDATE
                ");

                $stmt->execute([$product_id]);
                $lockedProduct = $stmt->fetch(PDO::FETCH_ASSOC);

                if (
                    !$lockedProduct ||
                    strtolower((string)$lockedProduct["status"]) !== "active"
                ) {
                    throw new RuntimeException(
                        "This product is currently unavailable."
                    );
                }

                // Always use stock_quantity

                $currentStock = (int)$lockedProduct["stock_quantity"];
                $unitPrice = (float)$lockedProduct["price"];

                // Validate current stock

                if ($currentStock <= 0) {
                    throw new RuntimeException(
                        "This product is currently unavailable."
                    );
                }

                if ($currentStock < $quantity) {
                    throw new RuntimeException(
                        "Sorry, only " . $currentStock . " item(s) are currently available."
                    );
                }

                if ($unitPrice <= 0) {
                    throw new RuntimeException(
                        "The product price is currently invalid."
                    );
                }

                $totalPrice = round($unitPrice * $quantity, 2);

                // Insert order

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
                        payment_status,
                        created_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, ?, ?,
                        'Pending', ?, 'Pending', NOW()
                    )
                ");

                $stmt->execute([
                    (int)$_SESSION["user_id"],
                    $product_id,
                    $customerName,
                    $phone,
                    $address,
                    $quantity,
                    $unitPrice,
                    $totalPrice,
                    $paymentMethod
                ]);

                $orderId = (int)$pdo->lastInsertId();

                // Insert order item

                $stmt = $pdo->prepare("
                    INSERT INTO order_items (
                        order_id,
                        product_id,
                        quantity,
                        unit_price,
                        subtotal,
                        created_at
                    ) VALUES (?, ?, ?, ?, ?, NOW())
                ");

                $stmt->execute([
                    $orderId,
                    $product_id,
                    $quantity,
                    $unitPrice,
                    $totalPrice
                ]);

                // Deduct stock using the correct database column

                $stmt = $pdo->prepare("
                    UPDATE products
                    SET stock_quantity = stock_quantity - ?
                    WHERE id = ?
                      AND stock_quantity >= ?
                ");

                $stmt->execute([
                    $quantity,
                    $product_id,
                    $quantity
                ]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        "The available stock has changed. Please try again."
                    );
                }

                // Commit order and stock update together

                $pdo->commit();

                // Regenerate CSRF token after successful submission

                $_SESSION["order_csrf"] = bin2hex(random_bytes(32));

                // Store success information for redirect

                $_SESSION["order_success"] = [
                    "order_id" => $orderId,
                    "total_price" => $totalPrice,
                    "payment_method" => $paymentMethod
                ];

                // Prevent duplicate order submission and preserve language

                header(
                    "Location: /SolarMan/user/order.php?product_id=" .
                    $product_id .
                    "&lang=" . rawurlencode($lang)
                );

                exit;

            } catch (PDOException $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Order database error: " . $exception->getMessage()
                );

                $error = "Unable to place your order. Please try again.";

            } catch (RuntimeException $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = $exception->getMessage();

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "Unexpected order error: " . $exception->getMessage()
                );

                $error = "Something went wrong while placing your order. Please try again.";
            }

            // Refresh product information after submission attempt

            try {
                $stmt = $pdo->prepare("
                    SELECT *
                    FROM products
                    WHERE id = ?
                      AND LOWER(status) = 'active'
                    LIMIT 1
                ");

                $stmt->execute([$product_id]);
                $product = $stmt->fetch(PDO::FETCH_ASSOC);

            } catch (PDOException $exception) {

                error_log(
                    "Order product refresh error: " . $exception->getMessage()
                );

                $product = null;

                if ($error === "") {
                    $error = "Unable to refresh product information.";
                }
            }
        }
    }
}

// ---------------------------------------------------------
// Product display values
// ---------------------------------------------------------

$productName = $product["name"] ?? orderText(
    "product",
    "Product",
    "পণ্য"
);

$productPrice = isset($product["price"])
    ? (float)$product["price"]
    : 0;

// IMPORTANT: Read stock_quantity, not stock

$productStock = isset($product["stock_quantity"])
    ? max(0, (int)$product["stock_quantity"])
    : 0;

// Dynamic product availability

$productAvailable = $product !== null
    && strtolower((string)($product["status"] ?? "")) === "active"
    && $productStock > 0;

$productImage = trim((string)($product["image"] ?? ""));

if ($productImage === "") {
    $productImageUrl = "/SolarMan/assets/images/solarman-logo.png";

} elseif (preg_match('/^https?:\/\//i', $productImage)) {
    $productImageUrl = $productImage;

} elseif (str_starts_with($productImage, "/")) {
    $productImageUrl = $productImage;

} else {
    $productImageUrl = "/SolarMan/uploads/products/" .
        rawurlencode(basename($productImage));
}

$displayTotal = $productPrice * max(1, (int)$quantity);

// ---------------------------------------------------------
// Payment method display labels
// ---------------------------------------------------------

$paymentMethodLabels = [
    "Cash on Delivery" => orderText(
        "cash_on_delivery",
        "Cash on Delivery",
        "ক্যাশ অন ডেলিভারি"
    ),
    "bKash" => "bKash",
    "Nagad" => "Nagad",
    "Rocket" => "Rocket",
    "upay" => "upay"
];

?>

<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(orderText(
            "place_order",
            "Place Order",
            "অর্ডার করুন"
        )) ?> | SolarMan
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

        /* -------------------------------------------------
           Customer Header
        ------------------------------------------------- */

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
            color: white;
            font-size: 11px;
            border-radius: 20px;
            text-align: center;
        }

        /* -------------------------------------------------
           Standard Sliding Language Switcher
        ------------------------------------------------- */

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
            margin: 0;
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

        /* -------------------------------------------------
           Explore Products
        ------------------------------------------------- */

        .explore-link-wrapper {
            margin-bottom: 22px;
        }

        .explore-link {
            display: inline-block;
            color: #176b43;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .explore-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        .page-title {
            margin: 0 0 8px;
            color: #176b43;
            font-size: 28px;
        }

        .page-description {
            margin: 0 0 25px;
            color: #65746a;
            font-size: 14px;
        }

        .alert {
            padding: 14px 17px;
            margin-bottom: 20px;
            border-radius: 8px;
            font-size: 14px;
            line-height: 1.5;
        }

        .alert-error {
            color: #842029;
            background: #f8d7da;
            border: 1px solid #f1aeb5;
        }

        .alert-success {
            color: #0f5132;
            background: #d1e7dd;
            border: 1px solid #a3cfbb;
        }

        .order-layout {
            display: grid;
            grid-template-columns: 0.9fr 1.1fr;
            gap: 25px;
            align-items: start;
        }

        .card {
            background: #fff;
            border: 1px solid #e0e9e3;
            border-radius: 12px;
            padding: 25px;
            box-shadow: 0 4px 15px rgba(30, 70, 45, 0.05);
        }

        .card h2 {
            margin: 0 0 20px;
            color: #176b43;
            font-size: 20px;
        }

        .product-image {
            width: 100%;
            height: 250px;
            object-fit: contain;
            background: #f8faf8;
            border-radius: 9px;
            padding: 15px;
            margin-bottom: 18px;
        }

        .product-name {
            margin: 0 0 12px;
            color: #24352c;
            font-size: 21px;
        }

        .product-detail {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 11px 0;
            border-bottom: 1px solid #edf1ed;
            font-size: 14px;
        }

        .product-detail:last-child {
            border-bottom: none;
        }

        .product-detail span:first-child {
            color: #68776d;
        }

        .product-detail strong {
            color: #176b43;
            text-align: right;
        }

        .product-detail strong.stock-unavailable {
            color: #b42318;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {
            display: block;
            margin-bottom: 7px;
            color: #34483a;
            font-size: 14px;
            font-weight: bold;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #cedbd1;
            border-radius: 7px;
            background: #fff;
            color: #24352c;
            font-family: Arial, sans-serif;
            font-size: 14px;
            outline: none;
        }

        .form-group input:focus,
        .form-group textarea:focus {
            border-color: #238653;
            box-shadow: 0 0 0 3px rgba(35, 134, 83, 0.10);
        }

        .form-group textarea {
            min-height: 100px;
            resize: vertical;
        }

        .payment-title {
            margin: 23px 0 12px;
            color: #176b43;
            font-size: 16px;
        }

        .payment-options {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }

        .payment-option {
            position: relative;
            min-width: 0;
        }

        .payment-option input {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }

        .payment-label {
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 65px;
            padding: 12px;
            border: 1px solid #d7e2da;
            border-radius: 8px;
            cursor: pointer;
            transition: 0.2s;
            background: #fff;
        }

        .payment-label:hover {
            border-color: #238653;
            background: #f7fbf8;
        }

        .payment-option input:checked + .payment-label {
            border: 2px solid #176b43;
            background: #f0f8f2;
        }

        .payment-option input:focus-visible + .payment-label {
            outline: 3px solid rgba(35, 134, 83, 0.2);
        }

        /* -------------------------------------------------
           Original Payment Provider Logos
        ------------------------------------------------- */

        .payment-logo {
            display: block;
            width: 58px;
            height: 40px;
            flex-shrink: 0;
            object-fit: contain;
            object-position: center;
        }

        .payment-name {
            color: #34483a;
            font-size: 13px;
            font-weight: bold;
            line-height: 1.4;
        }

        .payment-option.disabled .payment-label {
            opacity: 0.55;
            cursor: not-allowed;
            background: #f5f6f5;
        }

        .payment-option.disabled .payment-label:hover {
            border-color: #d7e2da;
            background: #f5f6f5;
        }

        .coming-soon {
            display: block;
            margin-top: 3px;
            color: #9a5b13;
            font-size: 11px;
            font-weight: normal;
        }

        .total-box {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-top: 22px;
            padding: 16px;
            background: #f0f8f2;
            border: 1px solid #d5e8d9;
            border-radius: 8px;
        }

        .total-box span {
            color: #34483a;
            font-size: 15px;
            font-weight: bold;
        }

        .total-box strong {
            color: #176b43;
            font-size: 22px;
        }

        .submit-btn {
            width: 100%;
            margin-top: 20px;
            padding: 14px 18px;
            border: none;
            border-radius: 7px;
            background: #176b43;
            color: #fff;
            font-size: 15px;
            font-weight: bold;
            cursor: pointer;
            transition: 0.2s;
        }

        .submit-btn:hover {
            background: #125635;
        }

        .submit-btn:disabled {
            background: #9aa9a0;
            cursor: not-allowed;
        }

        .back-link {
            display: inline-block;
            margin-top: 20px;
            color: #176b43;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .back-link:hover {
            text-decoration: underline;
        }

        .success-card {
            max-width: 650px;
            margin: 35px auto;
            text-align: center;
        }

        .success-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 65px;
            height: 65px;
            margin: 0 auto 18px;
            border-radius: 50%;
            background: #d1e7dd;
            color: #176b43;
            font-size: 34px;
            font-weight: bold;
        }

        .success-card h2 {
            color: #176b43;
            margin-bottom: 10px;
        }

        .success-card p {
            color: #65746a;
            line-height: 1.6;
        }

        .success-details {
            margin: 22px 0;
            padding: 15px;
            background: #f3f8f4;
            border-radius: 8px;
            text-align: left;
        }

        .success-details div {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            padding: 9px 0;
            border-bottom: 1px solid #dfe9e1;
            font-size: 14px;
        }

        .success-details div:last-child {
            border-bottom: none;
        }

        .success-details strong {
            color: #176b43;
            text-align: right;
        }

        .success-actions {
            display: flex;
            justify-content: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 22px;
        }

        .action-btn {
            display: inline-block;
            padding: 12px 18px;
            border-radius: 7px;
            background: #176b43;
            color: white;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .action-btn:hover {
            background: #125635;
        }

        .action-secondary {
            background: #e8f1eb;
            color: #176b43;
        }

        .action-secondary:hover {
            background: #dcebe0;
        }

        /* -------------------------------------------------
           Tablet
        ------------------------------------------------- */

        @media (max-width: 800px) {
            .order-layout {
                grid-template-columns: 1fr;
            }
        }

        /* -------------------------------------------------
           Mobile
        ------------------------------------------------- */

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

            .explore-link-wrapper {
                text-align: center;
            }

            .card {
                padding: 18px;
            }

            .payment-options {
                grid-template-columns: 1fr;
            }

            .page-title {
                font-size: 24px;
            }
        }

    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <?php if ($orderSuccess && is_array($orderSuccess)): ?>

        <!-- Order Success -->

        <div class="card success-card">

            <div class="success-icon">✓</div>

            <h2>
                <?= e(orderText(
                    "order_placed_successfully",
                    "Order Placed Successfully!",
                    "আপনার অর্ডার সফলভাবে সম্পন্ন হয়েছে!"
                )) ?>
            </h2>

            <p>
                <?= e(orderText(
                    "order_success_message",
                    "Thank you for choosing SolarMan. Your order has been received and is waiting for confirmation.",
                    "SolarMan বেছে নেওয়ার জন্য ধন্যবাদ। আপনার অর্ডারটি গ্রহণ করা হয়েছে এবং নিশ্চিতকরণের অপেক্ষায় রয়েছে।"
                )) ?>
            </p>

            <div class="success-details">

                <div>
                    <span>
                        <?= e(orderText(
                            "order_id",
                            "Order ID",
                            "অর্ডার আইডি"
                        )) ?>
                    </span>

                    <strong>
                        #<?= (int)($orderSuccess["order_id"] ?? 0) ?>
                    </strong>
                </div>

                <div>
                    <span>
                        <?= e(orderText(
                            "total_amount",
                            "Total Amount",
                            "মোট মূল্য"
                        )) ?>
                    </span>

                    <strong>
                        ৳<?= number_format(
                            (float)($orderSuccess["total_price"] ?? 0),
                            2
                        ) ?>
                    </strong>
                </div>

                <div>
                    <span>
                        <?= e(orderText(
                            "payment_method",
                            "Payment Method",
                            "পেমেন্ট পদ্ধতি"
                        )) ?>
                    </span>

                    <strong>
                        <?= e(
                            $paymentMethodLabels[
                                $orderSuccess["payment_method"] ?? ""
                            ] ?? ($orderSuccess["payment_method"] ?? "")
                        ) ?>
                    </strong>
                </div>

                <div>
                    <span>
                        <?= e(orderText(
                            "order_status",
                            "Order Status",
                            "অর্ডারের অবস্থা"
                        )) ?>
                    </span>

                    <strong>
                        <?= e(orderText(
                            "pending",
                            "Pending",
                            "অপেক্ষমাণ"
                        )) ?>
                    </strong>
                </div>

            </div>

            <?php if (
                in_array(
                    $orderSuccess["payment_method"] ?? "",
                    ["bKash", "Nagad", "Rocket", "upay"],
                    true
                )
            ): ?>

                <p>
                    <?= e(orderText(
                        "submit_payment_after_order",
                        "Please submit your payment details after placing your order.",
                        "অর্ডার করার পর অনুগ্রহ করে আপনার পেমেন্টের তথ্য জমা দিন।"
                    )) ?>
                </p>

            <?php endif; ?>

            <div class="success-actions">

                <?php if (
                    in_array(
                        $orderSuccess["payment_method"] ?? "",
                        ["bKash", "Nagad", "Rocket", "upay"],
                        true
                    )
                ): ?>

                    <a
                        href="/SolarMan/user/submit_payment.php?order_id=<?= (int)($orderSuccess["order_id"] ?? 0) ?>&lang=<?= e(rawurlencode($lang)) ?>"
                        class="action-btn"
                    >
                        <?= e(orderText(
                            "submit_payment_details",
                            "Submit Payment Details",
                            "পেমেন্টের তথ্য জমা দিন"
                        )) ?>
                    </a>

                <?php endif; ?>

                <a href="<?= e($ordersUrl) ?>" class="action-btn">

                    <?= e(orderText(
                        "view_my_orders",
                        "View My Orders",
                        "আমার অর্ডার দেখুন"
                    )) ?>

                </a>

                <a href="<?= e($exploreUrl) ?>" class="action-btn action-secondary">

                    <?= e(orderText(
                        "continue_shopping",
                        "Continue Shopping",
                        "কেনাকাটা চালিয়ে যান"
                    )) ?>

                </a>

            </div>

        </div>

    <?php else: ?>



        <?php if ($error !== ""): ?>

            <div class="alert alert-error">
                <?= e(orderErrorText($error)) ?>
            </div>

        <?php endif; ?>

        <?php if ($message !== ""): ?>

            <div class="alert alert-success">
                <?= e($message) ?>
            </div>

        <?php endif; ?>

        <?php if ($product): ?>

            <div class="order-layout">

                <!-- Product Information -->

                <section class="card">

                    <h2>
                        <?= e(orderText(
                            "product_information",
                            "Product Information",
                            "পণ্যের তথ্য"
                        )) ?>
                    </h2>

                    <img
                        src="<?= e($productImageUrl) ?>"
                        alt="<?= e($productName) ?>"
                        class="product-image"
                        onerror="this.onerror=null;this.src='/SolarMan/assets/images/solarman-logo.png';"
                    >

                    <h3 class="product-name">
                        <?= e($productName) ?>
                    </h3>

                    <div class="product-detail">

                        <span>
                            <?= e(orderText(
                                "unit_price",
                                "Unit Price",
                                "একক মূল্য"
                            )) ?>
                        </span>

                        <strong>
                            ৳<?= number_format($productPrice, 2) ?>
                        </strong>

                    </div>

                    <div class="product-detail">

                        <span>
                            <?= e(orderText(
                                "available_stock",
                                "Available Stock",
                                "বর্তমান স্টক"
                            )) ?>
                        </span>

                        <strong>
                            <?= (int)$productStock ?>

                            <?= e(orderText(
                                "items",
                                "item(s)",
                                "টি"
                            )) ?>
                        </strong>

                    </div>

                    <div class="product-detail">

                        <span>
                            <?= e(orderText(
                                "product_status",
                                "Product Status",
                                "পণ্যের অবস্থা"
                            )) ?>
                        </span>

                        <strong class="<?= $productAvailable ? "" : "stock-unavailable" ?>">

                            <?php if ($productAvailable): ?>

                                <?= e(orderText(
                                    "available",
                                    "Available",
                                    "পাওয়া যাচ্ছে"
                                )) ?>

                            <?php else: ?>

                                <?= e(orderText(
                                    "out_of_stock",
                                    "Out of Stock",
                                    "স্টক শেষ"
                                )) ?>

                            <?php endif; ?>

                        </strong>

                    </div>

                </section>

                <!-- Order Form -->

                <section class="card">

                    <h2>
                        <?= e(orderText(
                            "delivery_information",
                            "Delivery Information",
                            "ডেলিভারির তথ্য"
                        )) ?>
                    </h2>

                    <form
                        method="POST"
                        action="/SolarMan/user/order.php?product_id=<?= (int)$product_id ?>&lang=<?= e(rawurlencode($lang)) ?>"
                        id="orderForm"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($csrfToken) ?>"
                        >

                        <div class="form-group">

                            <label for="customer_name">

                                <?= e(orderText(
                                    "full_name",
                                    "Full Name",
                                    "সম্পূর্ণ নাম"
                                )) ?>

                            </label>

                            <input
                                type="text"
                                id="customer_name"
                                name="customer_name"
                                maxlength="150"
                                value="<?= e($customerName) ?>"
                                placeholder="<?= e(orderText(
                                    "enter_full_name",
                                    "Enter your full name",
                                    "আপনার সম্পূর্ণ নাম লিখুন"
                                )) ?>"
                                required
                            >

                        </div>

                        <div class="form-group">

                            <label for="phone">

                                <?= e(orderText(
                                    "phone_number",
                                    "Phone Number",
                                    "ফোন নম্বর"
                                )) ?>

                            </label>

                            <input
                                type="tel"
                                id="phone"
                                name="phone"
                                maxlength="20"
                                value="<?= e($phone) ?>"
                                placeholder="<?= e(orderText(
                                    "enter_phone_number",
                                    "Enter your phone number",
                                    "আপনার ফোন নম্বর লিখুন"
                                )) ?>"
                                required
                            >

                        </div>

                        <div class="form-group">

                            <label for="address">

                                <?= e(orderText(
                                    "delivery_address",
                                    "Delivery Address",
                                    "ডেলিভারির ঠিকানা"
                                )) ?>

                            </label>

                            <textarea
                                id="address"
                                name="address"
                                maxlength="1000"
                                placeholder="<?= e(orderText(
                                    "enter_delivery_address",
                                    "Enter your complete delivery address",
                                    "আপনার সম্পূর্ণ ডেলিভারির ঠিকানা লিখুন"
                                )) ?>"
                                required
                            ><?= e($address) ?></textarea>

                        </div>

                        <div class="form-group">

                            <label for="quantity">

                                <?= e(orderText(
                                    "quantity",
                                    "Quantity",
                                    "পরিমাণ"
                                )) ?>

                            </label>

                            <input
                                type="number"
                                id="quantity"
                                name="quantity"
                                min="1"
                                max="<?= (int)$productStock ?>"
                                value="<?= e($quantity) ?>"
                                <?= !$productAvailable ? "disabled" : "" ?>
                                required
                            >

                        </div>

                        <h3 class="payment-title">

                            <?= e(orderText(
                                "select_payment_method",
                                "Select Payment Method",
                                "পেমেন্ট পদ্ধতি নির্বাচন করুন"
                            )) ?>

                        </h3>

                        <div class="payment-options">

                            <!-- Cash on Delivery -->

                            <div class="payment-option">

                                <input
                                    type="radio"
                                    id="payment_cod"
                                    name="payment_method"
                                    value="Cash on Delivery"
                                    <?= $paymentMethod === "Cash on Delivery" ? "checked" : "" ?>
                                    required
                                >

                                <label for="payment_cod" class="payment-label">

                                    <img
                                        src="<?= e($paymentLogos["cod"]) ?>"
                                        alt="Cash on Delivery"
                                        class="payment-logo"
                                    >

                                    <span class="payment-name">

                                        <?= e(orderText(
                                            "cash_on_delivery",
                                            "Cash on Delivery",
                                            "ক্যাশ অন ডেলিভারি"
                                        )) ?>

                                    </span>

                                </label>

                            </div>

                            <!-- bKash -->

                            <div class="payment-option">

                                <input
                                    type="radio"
                                    id="payment_bkash"
                                    name="payment_method"
                                    value="bKash"
                                    <?= $paymentMethod === "bKash" ? "checked" : "" ?>
                                >

                                <label for="payment_bkash" class="payment-label">

                                    <img
                                        src="<?= e($paymentLogos["bkash"]) ?>"
                                        alt="bKash"
                                        class="payment-logo"
                                    >

                                    <span class="payment-name">bKash</span>

                                </label>

                            </div>

                            <!-- Nagad -->

                            <div class="payment-option">

                                <input
                                    type="radio"
                                    id="payment_nagad"
                                    name="payment_method"
                                    value="Nagad"
                                    <?= $paymentMethod === "Nagad" ? "checked" : "" ?>
                                >

                                <label for="payment_nagad" class="payment-label">

                                    <img
                                        src="<?= e($paymentLogos["nagad"]) ?>"
                                        alt="Nagad"
                                        class="payment-logo"
                                    >

                                    <span class="payment-name">Nagad</span>

                                </label>

                            </div>

                            <!-- Rocket -->

                            <div class="payment-option">

                                <input
                                    type="radio"
                                    id="payment_rocket"
                                    name="payment_method"
                                    value="Rocket"
                                    <?= $paymentMethod === "Rocket" ? "checked" : "" ?>
                                >

                                <label for="payment_rocket" class="payment-label">

                                    <img
                                        src="<?= e($paymentLogos["rocket"]) ?>"
                                        alt="Rocket"
                                        class="payment-logo"
                                    >

                                    <span class="payment-name">Rocket</span>

                                </label>

                            </div>

                            <!-- upay -->

                            <div class="payment-option">

                                <input
                                    type="radio"
                                    id="payment_upay"
                                    name="payment_method"
                                    value="upay"
                                    <?= $paymentMethod === "upay" ? "checked" : "" ?>
                                >

                                <label for="payment_upay" class="payment-label">

                                    <img
                                        src="<?= e($paymentLogos["upay"]) ?>"
                                        alt="upay"
                                        class="payment-logo"
                                    >

                                    <span class="payment-name">upay</span>

                                </label>

                            </div>

                            <!-- Google Pay / GPay - Coming Soon -->

                            <div class="payment-option disabled">

                                <input
                                    type="radio"
                                    id="payment_gpay"
                                    disabled
                                >

                                <label for="payment_gpay" class="payment-label">

                                    <img
                                        src="<?= e($paymentLogos["gpay"]) ?>"
                                        alt="Google Pay"
                                        class="payment-logo"
                                    >

                                    <span class="payment-name">

                                        Google Pay

                                        <span class="coming-soon">

                                            <?= e(orderText(
                                                "coming_soon",
                                                "Coming Soon",
                                                "শীঘ্রই আসছে"
                                            )) ?>

                                        </span>

                                    </span>

                                </label>

                            </div>

                            <!-- Debit / Credit Card - Coming Soon -->

                            <div class="payment-option disabled">

                                <input
                                    type="radio"
                                    id="payment_card"
                                    disabled
                                >

                                <label for="payment_card" class="payment-label">

                                    <img
                                        src="<?= e($paymentLogos["card"]) ?>"
                                        alt="Debit or Credit Card"
                                        class="payment-logo"
                                    >

                                    <span class="payment-name">

                                        <?= e(orderText(
                                            "debit_credit_card",
                                            "Debit / Credit Card",
                                            "ডেবিট / ক্রেডিট কার্ড"
                                        )) ?>

                                        <span class="coming-soon">

                                            <?= e(orderText(
                                                "coming_soon",
                                                "Coming Soon",
                                                "শীঘ্রই আসছে"
                                            )) ?>

                                        </span>

                                    </span>

                                </label>

                            </div>

                        </div>

                        <div class="total-box">

                            <span>

                                <?= e(orderText(
                                    "total_amount",
                                    "Total Amount",
                                    "মোট মূল্য"
                                )) ?>

                            </span>

                            <strong id="totalAmount">
                                ৳<?= number_format($displayTotal, 2) ?>
                            </strong>

                        </div>

                        <?php if ($productAvailable): ?>

                            <button
                                type="submit"
                                class="submit-btn"
                                id="submitButton"
                            >

                                <?= e(orderText(
                                    "place_order",
                                    "Place Order",
                                    "অর্ডার করুন"
                                )) ?>

                            </button>

                        <?php else: ?>

                            <button
                                type="button"
                                class="submit-btn"
                                disabled
                            >

                                <?= e(orderText(
                                    "out_of_stock",
                                    "Out of Stock",
                                    "স্টক শেষ"
                                )) ?>

                            </button>

                        <?php endif; ?>

                    </form>

                </section>

            </div>

        <?php else: ?>

            <div class="card">

                <div class="alert alert-error">

                    <?= e(orderText(
                        "product_information_unavailable",
                        "Product information is not available.",
                        "পণ্যের তথ্য পাওয়া যাচ্ছে না।"
                    )) ?>

                </div>

                <a href="<?= e($exploreUrl) ?>" class="back-link">

                    ← <?= e(orderText(
                        "back_to_products",
                        "Back to Products",
                        "পণ্যের তালিকায় ফিরে যান"
                    )) ?>

                </a>

            </div>

        <?php endif; ?>

        <a href="<?= e($exploreUrl) ?>" class="back-link">

            ← <?= e(orderText(
                "back_to_products",
                "Back to Products",
                "পণ্যের তালিকায় ফিরে যান"
            )) ?>

        </a>

    <?php endif; ?>

</div>

<script>

document.addEventListener("DOMContentLoaded", function () {

    const quantityInput = document.getElementById("quantity");
    const totalAmount = document.getElementById("totalAmount");
    const orderForm = document.getElementById("orderForm");
    const submitButton = document.getElementById("submitButton");

    const unitPrice = <?= json_encode($productPrice) ?>;
    const availableStock = <?= json_encode($productStock) ?>;

    const processingText = <?= json_encode(
        orderText(
            "processing_order",
            "Processing Order...",
            "অর্ডার প্রক্রিয়াকরণ হচ্ছে..."
        ),
        JSON_UNESCAPED_UNICODE
    ) ?>;

    function updateTotal() {

        if (!quantityInput || !totalAmount) {
            return;
        }

        let quantity = parseInt(quantityInput.value, 10);

        if (!Number.isInteger(quantity) || quantity < 1) {
            quantity = 1;
        }

        if (quantity > availableStock) {
            quantity = availableStock;
            quantityInput.value = availableStock;
        }

        if (quantity < 1) {
            quantity = 1;
        }

        const total = unitPrice * quantity;

        totalAmount.textContent = "৳" + total.toLocaleString(
            "en-BD",
            {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }
        );
    }

    if (quantityInput) {
        quantityInput.addEventListener("input", updateTotal);
        quantityInput.addEventListener("change", updateTotal);
    }

    if (orderForm && submitButton) {

        orderForm.addEventListener("submit", function (event) {

            if (!orderForm.checkValidity()) {
                return;
            }

            if (submitButton.disabled) {
                event.preventDefault();
                return;
            }

            submitButton.disabled = true;
            submitButton.textContent = processingText;

        });
    }

    updateTotal();

});

</script>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
