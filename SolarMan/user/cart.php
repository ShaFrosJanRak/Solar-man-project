<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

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
// Translation helper
// ---------------------------------------------------------

if (!function_exists("cartText")) {
    function cartText(
        string $key,
        string $english,
        string $bangla
    ): string {
        return languageText($english, $bangla);
    }
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$homeUrl = "/SolarMan/index.php";
$dashboardUrl = "/SolarMan/user/user.php";
$profileUrl = "/SolarMan/user/profile.php";
$cartUrl = "/SolarMan/user/cart.php";
$logoutUrl = "/SolarMan/logout.php";
$productsUrl = "/SolarMan/view_products.php";
$checkoutUrl = "/SolarMan/user/checkout.php";

// Preserve selected language in navigation links.
$langQuery = "?lang=" . rawurlencode($lang);

$homeUrl .= $langQuery;
$dashboardUrl .= $langQuery;
$profileUrl .= $langQuery;
$cartUrl .= $langQuery;
$logoutUrl .= $langQuery;
$productsUrl .= $langQuery;
$checkoutUrl .= $langQuery;

// Language switcher URLs.
$englishLanguageUrl = languageUrl("en");
$banglaLanguageUrl = languageUrl("bn");

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["cart_csrf"]) ||
    !is_string($_SESSION["cart_csrf"])
) {
    $_SESSION["cart_csrf"] = bin2hex(random_bytes(32));
}

// ---------------------------------------------------------
// Initialize cart
// ---------------------------------------------------------

if (
    !isset($_SESSION["cart"]) ||
    !is_array($_SESSION["cart"])
) {
    $_SESSION["cart"] = [];
}

$message = "";
$error = "";

// ---------------------------------------------------------
// Validate positive integer
// ---------------------------------------------------------

function cartPositiveInt($value): ?int
{
    if (
        !is_string($value) &&
        !is_int($value)
    ) {
        return null;
    }

    $validated = filter_var(
        $value,
        FILTER_VALIDATE_INT
    );

    if ($validated === false || $validated <= 0) {
        return null;
    }

    return (int)$validated;
}

// ---------------------------------------------------------
// Resolve product image URL
// ---------------------------------------------------------

function productImageUrl($image): string
{
    $image = trim((string)($image ?? ""));

    if ($image === "") {
        return "";
    }

    if (preg_match('/^https?:\/\//i', $image)) {
        return $image;
    }

    if (preg_match('/^[a-z][a-z0-9+\-.]*:/i', $image)) {
        return "";
    }

    if (strpos($image, "//") === 0) {
        return "";
    }

    if (strpos($image, "/") === 0) {
        return $image;
    }

    return "/SolarMan/" . ltrim($image, "/");
}

// ---------------------------------------------------------
// Get product information
// ---------------------------------------------------------

function getProduct(PDO $pdo, int $productId): ?array
{
    $stmt = $pdo->prepare("
        SELECT
            id,
            name,
            category,
            capacity_watt,
            price,
            image,
            stock_quantity,
            status
        FROM products
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->execute([$productId]);

    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    return $product ?: null;
}

// ---------------------------------------------------------
// Handle cart actions
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["cart_csrf"], $token)
    ) {
        $error = cartText(
            "cart_invalid_request",
            "Invalid request. Please refresh the page.",
            "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করুন।"
        );

    } else {
        $actionInput = $_POST["action"] ?? "";
        $action = is_string($actionInput) ? $actionInput : "";

        if ($action === "update") {
            $productId = cartPositiveInt(
                $_POST["product_id"] ?? null
            );

            $quantity = cartPositiveInt(
                $_POST["quantity"] ?? null
            );

            if (
                $productId === null ||
                !array_key_exists($productId, $_SESSION["cart"]) ||
                $quantity === null ||
                $quantity > 1000
            ) {
                $error = cartText(
                    "cart_invalid_product_quantity",
                    "Invalid product or quantity.",
                    "পণ্য অথবা পরিমাণ সঠিক নয়।"
                );

            } else {
                try {
                    $product = getProduct($pdo, $productId);

                    if (
                        !$product ||
                        $product["status"] !== "active"
                    ) {
                        unset($_SESSION["cart"][$productId]);

                        $error = cartText(
                            "cart_product_unavailable",
                            "This product is no longer available.",
                            "এই পণ্যটি বর্তমানে আর পাওয়া যাচ্ছে না।"
                        );

                    } else {
                        $stock = (int)$product["stock_quantity"];

                        if ($stock <= 0) {
                            $error = cartText(
                                "cart_out_of_stock",
                                "This product is currently out of stock.",
                                "এই পণ্যটি বর্তমানে স্টকে নেই।"
                            );

                        } elseif ($quantity > $stock) {
                            $error = cartText(
                                "cart_only_stock",
                                "Only " . $stock . " units are available.",
                                "মাত্র " . $stock . "টি পণ্য স্টকে রয়েছে।"
                            );

                        } else {
                            $_SESSION["cart"][$productId] = $quantity;

                            $message = cartText(
                                "cart_quantity_updated",
                                "Cart quantity updated successfully.",
                                "কার্টের পণ্যের পরিমাণ সফলভাবে আপডেট হয়েছে।"
                            );
                        }
                    }

                } catch (Throwable $exception) {
                    error_log(
                        "Cart update error: " .
                        $exception->getMessage()
                    );

                    $error = cartText(
                        "cart_update_error",
                        "Unable to update your cart. Please try again.",
                        "আপনার কার্ট আপডেট করা যাচ্ছে না। অনুগ্রহ করে আবার চেষ্টা করুন।"
                    );
                }
            }

        } elseif ($action === "remove") {
            $productId = cartPositiveInt(
                $_POST["product_id"] ?? null
            );

            if (
                $productId === null ||
                !array_key_exists($productId, $_SESSION["cart"])
            ) {
                $error = cartText(
                    "cart_invalid_item",
                    "Invalid cart item.",
                    "কার্টের পণ্যটি সঠিক নয়।"
                );

            } else {
                unset($_SESSION["cart"][$productId]);

                $message = cartText(
                    "cart_product_removed",
                    "Product removed from cart.",
                    "পণ্যটি কার্ট থেকে সরানো হয়েছে।"
                );
            }

        } elseif ($action === "clear") {
            $_SESSION["cart"] = [];

            $message = cartText(
                "cart_cleared",
                "Your cart has been cleared.",
                "আপনার কার্ট খালি করা হয়েছে।"
            );

        } else {
            $error = cartText(
                "cart_invalid_action",
                "Invalid cart action.",
                "কার্টের অনুরোধটি সঠিক নয়।"
            );
        }
    }
}

// ---------------------------------------------------------
// Fetch latest product information
// ---------------------------------------------------------

$cartItems = [];
$grandTotal = 0.0;
$totalItems = 0;
$cartLoadFailed = false;

try {
    foreach ($_SESSION["cart"] as $cartKey => $cartQuantity) {
        $productId = cartPositiveInt($cartKey);
        $quantity = cartPositiveInt($cartQuantity);

        if (
            $productId === null ||
            $quantity === null ||
            $quantity > 1000
        ) {
            unset($_SESSION["cart"][$cartKey]);
            continue;
        }

        $product = getProduct($pdo, $productId);

        if (
            !$product ||
            $product["status"] !== "active"
        ) {
            unset($_SESSION["cart"][$productId]);
            continue;
        }

        $stock = (int)$product["stock_quantity"];
        $price = (float)$product["price"];

        if (
            !is_finite($price) ||
            $price < 0
        ) {
            unset($_SESSION["cart"][$productId]);
            continue;
        }

        $subtotal = $price * $quantity;

        $cartItems[] = [
            "id" => $productId,
            "name" => $product["name"],
            "category" => $product["category"],
            "capacity_watt" => $product["capacity_watt"],
            "price" => $price,
            "image" => $product["image"],
            "stock" => $stock,
            "quantity" => $quantity,
            "subtotal" => $subtotal,
            "available" => (
                $stock >= $quantity &&
                $stock > 0
            )
        ];

        $grandTotal += $subtotal;
        $totalItems += $quantity;
    }

} catch (Throwable $exception) {
    error_log(
        "Cart loading error: " .
        $exception->getMessage()
    );

    $error = cartText(
        "cart_load_error",
        "Unable to load your cart. Please try again.",
        "আপনার কার্ট লোড করা যাচ্ছে না। অনুগ্রহ করে আবার চেষ্টা করুন।"
    );

    $cartLoadFailed = true;
}

// ---------------------------------------------------------
// Check checkout eligibility
// ---------------------------------------------------------

$canCheckout = (
    !empty($cartItems) &&
    !$cartLoadFailed
);

foreach ($cartItems as $item) {
    if (!$item["available"]) {
        $canCheckout = false;
        break;
    }
}

?>

<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>
        <?= e(cartText("cart_title", "Shopping Cart", "শপিং কার্ট")) ?>
        | SolarMan
    </title>

    <link rel="icon" href="/SolarMan/assets/images/solarman-logo.png">

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 30px 30px 140px;
            font-family: Arial, sans-serif;
            background: #f3f6f4;
            color: #24352c;
        }

        .container {
            max-width: 1500px;
            margin: auto;
            min-height: calc(100vh + 120px);
            padding-bottom: 160px;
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

        .header-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 18px;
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

        /* -------------------------------------------------
           STANDARD SLIDING LANGUAGE SWITCHER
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

        .explore-link {
            display: inline-block;
            margin: 8px 0 20px;
            color: #176b43;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .explore-link:hover {
            color: #267447;
            text-decoration: underline;
        }

        h1,
        h2 {
            color: #176b43;
        }

        h1 {
            margin: 0 0 8px;
            font-size: 27px;
        }

        .subtitle {
            color: #64746a;
            margin-bottom: 25px;
            line-height: 1.6;
        }

        .alert {
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 18px;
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

        .cart-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 420px;
            gap: 22px;
            align-items: start;
        }

        .cart-list {
            display: flex;
            flex-direction: column;
            gap: 15px;
            min-width: 0;
        }

        .cart-item {
            background: white;
            border-radius: 12px;
            padding: 20px;
            display: flex;
            gap: 20px;
            box-shadow: 0 3px 12px #0000000d;
            min-width: 0;
        }

        .product-image,
        .placeholder {
            width: 125px;
            height: 125px;
            flex-shrink: 0;
            border-radius: 8px;
            background: #f3f6f4;
            object-fit: contain;
            padding: 8px;
        }

        .placeholder {
            display: flex;
            align-items: center;
            justify-content: center;
            text-align: center;
            color: #64746a;
            font-size: 12px;
        }

        .item-details {
            flex: 1;
            min-width: 0;
        }

        .item-details h3 {
            color: #176b43;
            margin: 0 0 10px;
            overflow-wrap: anywhere;
        }

        .item-details p {
            margin: 7px 0;
            color: #64746a;
            font-size: 14px;
            line-height: 1.5;
        }

        .item-subtotal {
            font-weight: bold;
            color: #176b43 !important;
            font-size: 17px !important;
        }

        .item-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 14px;
        }

        .item-actions form {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .quantity-input {
            width: 85px;
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 7px;
            font-size: 14px;
        }

        .update-btn,
        .remove-btn {
            padding: 10px 14px;
            border: none;
            border-radius: 7px;
            cursor: pointer;
            color: white;
            font-weight: bold;
        }

        .update-btn {
            background: #176b43;
        }

        .update-btn:hover {
            background: #267447;
        }

        .remove-btn {
            background: #b42318;
        }

        .remove-btn:hover {
            background: #921c14;
        }

        .summary {
            background: white;
            border-radius: 12px;
            padding: 28px;
            font-size: 16px;
            box-shadow: 0 3px 12px #0000000d;
            position: static;
            align-self: start;
            /* extra room so the floating assistant never covers Clear Cart */
            margin-bottom: 120px;
        }

        .summary h2 {
            margin-top: 0;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            margin: 15px 0;
            color: #64746a;
        }

        .grand-total {
            border-top: 1px solid #e5eae7;
            padding-top: 15px;
            font-size: 19px;
            font-weight: bold;
            color: #176b43;
        }

        .checkout-btn,
        .continue-btn,
        .clear-btn {
            display: block;
            width: 100%;
            padding: 16px;
            text-align: center;
            text-decoration: none;
            border: none;
            border-radius: 9px;
            color: white;
            font-weight: bold;
            margin-top: 14px;
            cursor: pointer;
            font-size: 16px;
        }

        .checkout-btn {
            background: #176b43;
        }

        .checkout-btn:hover:not(:disabled) {
            background: #267447;
        }

        .continue-btn {
            background: #176b43;
            color: #ffffff !important;
        }

        .continue-btn:hover {
            background: #267447;
        }

        .clear-btn {
            background: #b42318;
        }

        .clear-btn:hover {
            background: #921c14;
        }

        .checkout-btn:disabled {
            background: #94a3b8;
            cursor: not-allowed;
        }

        .modal-backdrop {
            position: fixed;
            inset: 0;
            z-index: 100000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(10, 30, 20, .55);
        }

        .modal-backdrop[hidden] {
            display: none;
        }

        .modal-box {
            width: 100%;
            max-width: 420px;
            padding: 28px;
            border-radius: 14px;
            background: #fff;
            text-align: center;
            box-shadow: 0 20px 50px #00000040;
        }

        .modal-box p {
            margin: 0 0 22px;
            font-size: 16px;
            line-height: 1.6;
        }

        .modal-actions {
            display: flex;
            gap: 10px;
        }

        .modal-actions button {
            flex: 1;
            padding: 13px;
            border: 0;
            border-radius: 9px;
            font-weight: bold;
            font-size: 15px;
            cursor: pointer;
        }

        .modal-cancel { background: #e9efeb; color: #24352c; }
        .modal-confirm { background: #b42318; color: #fff; }

        .stock-warning {
            color: #a40000 !important;
            font-weight: bold;
            line-height: 1.5;
        }

        .empty {
            background: white;
            padding: 55px 20px;
            text-align: center;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .empty h2 {
            margin-top: 0;
        }

        .empty p {
            color: #64746a;
            line-height: 1.6;
        }

        .empty .continue-btn {
            max-width: 220px;
            margin: 20px auto 0;
        }

        @media (max-width: 1000px) {
            .topbar {
                flex-direction: column;
                justify-content: center;
                text-align: center;
            }

            .header-actions {
                justify-content: center;
            }

            .header-right {
                justify-content: center;
            }
        }

        @media (max-width: 850px) {
            .cart-layout {
                grid-template-columns: 1fr;
            }

            .summary {
                position: static;
                max-height: none;
                overflow: visible;
            }
        }

        @media (max-width: 600px) {
            body {
                padding: 15px 15px 120px;
            }

            .topbar {
                justify-content: center;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            .header-actions {
                justify-content: center;
                gap: 14px;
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
                margin: 0 ;
            }

            .cart-item {
                flex-direction: column;
                padding: 16px;
            }

            .product-image,
            .placeholder {
                width: 100%;
                height: 180px;
            }

            .summary {
                padding: 18px;
            }
        }

    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <!-- PAGE HEADING -->



    <!-- ALERT MESSAGES -->

    <?php if ($message !== ""): ?>

        <div class="alert success" role="status">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <?php if ($error !== ""): ?>

        <div class="alert error" role="alert">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- CART CONTENT -->

    <?php if (!empty($cartItems)): ?>

        <div class="cart-layout">

            <div class="cart-list">

                <?php foreach ($cartItems as $item): ?>

                    <article class="cart-item">

                        <?php
                        $imageUrl = productImageUrl($item["image"]);
                        ?>

                        <?php if ($imageUrl !== ""): ?>

                            <img
                                src="<?= e($imageUrl) ?>"
                                alt="<?= e($item["name"]) ?>"
                                class="product-image"
                                onerror="this.style.display='none';this.nextElementSibling.style.display='flex';"
                            >

                            <div
                                class="placeholder"
                                style="display:none;"
                            >
                                <?= e(cartText(
                                    "product_image_unavailable",
                                    "Product Image Not Available",
                                    "পণ্যের ছবি পাওয়া যায়নি"
                                )) ?>
                            </div>

                        <?php else: ?>

                            <div class="placeholder">
                                <?= e(cartText(
                                    "product_image_unavailable",
                                    "Product Image Not Available",
                                    "পণ্যের ছবি পাওয়া যায়নি"
                                )) ?>
                            </div>

                        <?php endif; ?>

                        <div class="item-details">

                            <h3><?= e($item["name"]) ?></h3>

                            <p>
                                <?= e(cartText("category", "Category:", "ক্যাটাগরি:")) ?>
                                <?= e($item["category"]) ?>
                            </p>

                            <p>
                                <?= e(cartText("capacity", "Capacity:", "ক্ষমতা:")) ?>

                                <?= $item["capacity_watt"] !== null
                                    ? e($item["capacity_watt"]) . " W"
                                    : e(cartText("not_specified", "Not specified", "উল্লেখ করা হয়নি")) ?>
                            </p>

                            <p>
                                <?= e(cartText("unit_price", "Unit Price:", "একক মূল্য:")) ?>
                                ৳<?= number_format($item["price"], 2) ?>
                            </p>

                            <p>
                                <?= e(cartText("available_stock", "Available Stock:", "স্টকে রয়েছে:")) ?>
                                <?= (int)$item["stock"] ?>
                                <?= e(cartText("units", "units", "টি")) ?>
                            </p>

                            <?php if (!$item["available"]): ?>

                                <p class="stock-warning">
                                    <?= e(cartText(
                                        "cart_stock_warning",
                                        "Stock is insufficient. Please update the quantity or remove this product.",
                                        "পর্যাপ্ত স্টক নেই। অনুগ্রহ করে পরিমাণ পরিবর্তন করুন অথবা পণ্যটি সরিয়ে ফেলুন।"
                                    )) ?>
                                </p>

                            <?php endif; ?>

                            <p class="item-subtotal">
                                <?= e(cartText("subtotal", "Subtotal:", "সাবটোটাল:")) ?>
                                ৳<?= number_format($item["subtotal"], 2) ?>
                            </p>

                            <div class="item-actions">

                                <form
                                    method="POST"
                                    action="<?= e($cartUrl) ?>"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION["cart_csrf"]) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="update"
                                    >

                                    <input
                                        type="hidden"
                                        name="product_id"
                                        value="<?= (int)$item["id"] ?>"
                                    >

                                    <input
                                        type="number"
                                        name="quantity"
                                        class="quantity-input"
                                        min="1"
                                        max="1000"
                                        value="<?= (int)$item["quantity"] ?>"
                                        required
                                        aria-label="<?= e(cartText(
                                            "quantity_for",
                                            "Quantity for",
                                            "পরিমাণ"
                                        )) ?> <?= e($item["name"]) ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="update-btn"
                                    >
                                        <?= e(cartText("update", "Update", "আপডেট")) ?>
                                    </button>

                                </form>

                                <form
                                    method="POST"
                                    action="<?= e($cartUrl) ?>"
                                    onsubmit="return confirm(cartConfirmRemove);"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION["cart_csrf"]) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="remove"
                                    >

                                    <input
                                        type="hidden"
                                        name="product_id"
                                        value="<?= (int)$item["id"] ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="remove-btn"
                                    >
                                        <?= e(cartText("remove", "Remove", "সরিয়ে ফেলুন")) ?>
                                    </button>

                                </form>

                            </div>

                        </div>

                    </article>

                <?php endforeach; ?>

            </div>

            <!-- ORDER SUMMARY -->

            <aside class="summary">

                <h2>
                    <?= e(cartText("order_summary", "Order Summary", "অর্ডারের সারসংক্ষেপ")) ?>
                </h2>

                <div class="summary-row">

                    <span>
                        <?= e(cartText("total_products", "Total Products", "মোট পণ্য")) ?>
                    </span>

                    <strong>
                        <?= count($cartItems) ?>
                    </strong>

                </div>

                <div class="summary-row">

                    <span>
                        <?= e(cartText("total_quantity", "Total Quantity", "মোট পরিমাণ")) ?>
                    </span>

                    <strong>
                        <?= (int)$totalItems ?>
                    </strong>

                </div>

                <div class="summary-row grand-total">

                    <span>
                        <?= e(cartText("total", "Total", "সর্বমোট")) ?>
                    </span>

                    <span>
                        ৳<?= number_format($grandTotal, 2) ?>
                    </span>

                </div>

                <button
                    type="button"
                    class="checkout-btn"
                    <?= !$canCheckout ? "disabled" : "" ?>
                    onclick="window.location.href=<?= e(json_encode($checkoutUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>"
                >
                    <?= e(cartText(
                        "proceed_checkout",
                        "Proceed to Checkout",
                        "চেকআউট করুন"
                    )) ?>
                </button>

                <?php if (!$canCheckout): ?>

                    <p class="stock-warning">
                        <?= e(cartText(
                            "checkout_stock_warning",
                            "Please fix the stock issues before checkout.",
                            "চেকআউট করার আগে স্টকের সমস্যাগুলো সমাধান করুন।"
                        )) ?>
                    </p>

                <?php endif; ?>

                <a
                    href="<?= e($productsUrl) ?>"
                    class="continue-btn"
                >
                    <?= e(cartText(
                        "continue_shopping",
                        "Continue Shopping",
                        "কেনাকাটা চালিয়ে যান"
                    )) ?>
                </a>

                <form
                    method="POST"
                    action="<?= e($cartUrl) ?>"
                    id="clearCartForm"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($_SESSION["cart_csrf"]) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="clear"
                    >

                    <button
                        type="submit"
                        class="clear-btn"
                    >
                        <?= e(cartText("clear_cart", "Clear Cart", "কার্ট খালি করুন")) ?>
                    </button>

                </form>

            </aside>

        </div>

    <?php else: ?>

        <div class="empty">

            <h2>
                <?= e(cartText("empty_cart", "Your Cart Is Empty", "আপনার কার্ট খালি")) ?>
            </h2>

            <p>
                <?= e(cartText(
                    "empty_cart_description",
                    "You haven't added any solar products to your cart yet.",
                    "আপনি এখনো আপনার কার্টে কোনো সোলার পণ্য যোগ করেননি।"
                )) ?>
            </p>

            <a
                href="<?= e($productsUrl) ?>"
                class="continue-btn"
            >
                <?= e(cartText("browse_products", "Browse Products", "পণ্য দেখুন")) ?>
            </a>

        </div>

    <?php endif; ?>

</div>

<script>

const cartConfirmRemove = <?= json_encode(
    cartText(
        "confirm_remove_product",
        "Remove this product from your cart?",
        "আপনি কি এই পণ্যটি কার্ট থেকে সরাতে চান?"
    ),
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
) ?>;

const cartConfirmClear = <?= json_encode(
    cartText(
        "confirm_clear_cart",
        "Are you sure you want to clear your entire cart?",
        "আপনি কি নিশ্চিত যে সম্পূর্ণ কার্ট খালি করতে চান?"
    ),
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
) ?>;

</script>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<div class="modal-backdrop" id="clearModal" hidden>
    <div class="modal-box" role="dialog" aria-modal="true">
        <p id="clearModalText"></p>
        <div class="modal-actions">
            <button type="button" class="modal-cancel" id="clearCancel">
                <?= e(cartText("cancel", "Cancel", "বাতিল")) ?>
            </button>
            <button type="button" class="modal-confirm" id="clearConfirm">
                <?= e(cartText("clear_cart", "Clear Cart", "কার্ট খালি করুন")) ?>
            </button>
        </div>
    </div>
</div>

<script>
(function () {
    const form = document.getElementById("clearCartForm");
    const modal = document.getElementById("clearModal");

    if (!form || !modal) {
        return;
    }

    document.getElementById("clearModalText").textContent = cartConfirmClear;

    form.addEventListener("submit", function (event) {
        event.preventDefault();
        modal.hidden = false;
    });

    document.getElementById("clearCancel").addEventListener("click", function () {
        modal.hidden = true;
    });

    document.getElementById("clearConfirm").addEventListener("click", function () {
        form.submit();
    });

    modal.addEventListener("click", function (event) {
        if (event.target === modal) {
            modal.hidden = true;
        }
    });
})();
</script>

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
