<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// PAGE CONFIGURATION
// ---------------------------------------------------------

$manageProductsUrl = "/SolarMan/admin/manage_products.php?lang=" . rawurlencode($lang);
$addProductUrl = "/SolarMan/admin/add_product.php?lang=" . rawurlencode($lang);

if (!function_exists("addProductEscape")) {
    function addProductEscape($value): string
    {
        return htmlspecialchars(
            (string)($value ?? ""),
            ENT_QUOTES,
            "UTF-8"
        );
    }
}

function addProductText(
    string $key,
    string $english,
    string $bangla
): string {
    global $t;

    if (
        isset($t[$key]) &&
        is_string($t[$key]) &&
        $t[$key] !== ""
    ) {
        return $t[$key];
    }

    return languageText($english, $bangla);
}

function addProductError(string $message): string
{
    $translations = [
        "Invalid image upload." => "অবৈধ ছবি আপলোড।",
        "Image upload failed. Please try again." => "ছবি আপলোড ব্যর্থ হয়েছে। আবার চেষ্টা করুন।",
        "Invalid uploaded image." => "আপলোড করা ছবিটি বৈধ নয়।",
        "Image size must be greater than zero and must not exceed 5 MB." => "ছবির আকার শূন্যের বেশি এবং সর্বোচ্চ ৫ এমবি হতে হবে।",
        "Only valid JPG, PNG and WEBP images are allowed." => "শুধুমাত্র বৈধ JPG, PNG এবং WEBP ছবি অনুমোদিত।",
        "Unable to create the uploads directory." => "আপলোড ফোল্ডার তৈরি করা যায়নি।",
        "The uploads directory is not writable." => "আপলোড ফোল্ডারে লেখার অনুমতি নেই।",
        "Unable to save the product image." => "পণ্যের ছবি সংরক্ষণ করা যায়নি।",
        "Invalid form request. Please refresh and try again." => "ফর্মের অনুরোধটি বৈধ নয়। পৃষ্ঠাটি রিফ্রেশ করে আবার চেষ্টা করুন।",
        "Please enter the product name." => "পণ্যের নাম লিখুন।",
        "Product name must not exceed 255 characters." => "পণ্যের নাম ২৫৫ অক্ষরের বেশি হতে পারবে না।",
        "Please select a valid category." => "সঠিক ক্যাটাগরি নির্বাচন করুন।",
        "Capacity must be a valid non-negative whole number." => "ধারণক্ষমতা শূন্য বা তার বেশি পূর্ণসংখ্যা হতে হবে।",
        "Enter a valid price with up to two decimal places." => "সর্বোচ্চ দুই দশমিক ঘরসহ সঠিক মূল্য লিখুন।",
        "Product price must be greater than zero." => "পণ্যের মূল্য শূন্যের বেশি হতে হবে।",
        "Stock quantity must be a non-negative whole number." => "স্টকের পরিমাণ শূন্য বা তার বেশি পূর্ণসংখ্যা হতে হবে।",
        "Low-stock threshold must be a non-negative whole number." => "কম স্টকের সীমা শূন্য বা তার বেশি পূর্ণসংখ্যা হতে হবে।",
        "Product description must not exceed 10,000 characters." => "পণ্যের বিবরণ ১০,০০০ অক্ষরের বেশি হতে পারবে না।",
        "Invalid product status." => "পণ্যের স্ট্যাটাস সঠিক নয়।",
        "A database error occurred while adding the product. Please try again." => "পণ্য যোগ করার সময় ডেটাবেজে সমস্যা হয়েছে। আবার চেষ্টা করুন।",
        "Unable to add the product. Please check the information and try again." => "পণ্য যোগ করা যায়নি। তথ্য যাচাই করে আবার চেষ্টা করুন।"
    ];

    if (!isset($translations[$message])) {
        return $message;
    }

    return languageText($message, $translations[$message]);
}

function addProductPostString(
    string $key,
    string $default = ""
): string {
    $value = $_POST[$key] ?? $default;

    return is_string($value) ? trim($value) : $default;
}

// ---------------------------------------------------------
// CSRF
// ---------------------------------------------------------

if (
    empty($_SESSION["product_csrf"]) ||
    !is_string($_SESSION["product_csrf"])
) {
    $_SESSION["product_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["product_csrf"];

// ---------------------------------------------------------
// FORM DEFAULTS
// ---------------------------------------------------------

$form = [
    "name" => "",
    "category" => "Solar Panel",
    "capacity_watt" => "",
    "price" => "",
    "stock_quantity" => "0",
    "low_stock_threshold" => "5",
    "description" => "",
    "status" => "active"
];

$categories = [
    "Solar Panel",
    "Battery",
    "Inverter",
    "Other"
];

$error = "";

$success = (
    isset($_GET["added"]) &&
    $_GET["added"] === "1"
);

// ---------------------------------------------------------
// IMAGE UPLOAD
// ---------------------------------------------------------

function uploadProductImage(array $file): ?string
{
    $fileError = $file["error"] ?? null;

    if (!is_int($fileError)) {
        throw new RuntimeException("Invalid image upload.");
    }

    if ($fileError === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($fileError !== UPLOAD_ERR_OK) {
        throw new RuntimeException(
            "Image upload failed. Please try again."
        );
    }

    if (
        !isset($file["tmp_name"], $file["size"]) ||
        !is_string($file["tmp_name"]) ||
        !is_uploaded_file($file["tmp_name"])
    ) {
        throw new RuntimeException("Invalid uploaded image.");
    }

    if (
        !is_int($file["size"]) ||
        $file["size"] <= 0 ||
        $file["size"] > 5 * 1024 * 1024
    ) {
        throw new RuntimeException(
            "Image size must be greater than zero and must not exceed 5 MB."
        );
    }

    $allowedTypes = [
        "image/jpeg" => "jpg",
        "image/png" => "png",
        "image/webp" => "webp"
    ];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file["tmp_name"]);

    $imageInfo = @getimagesize($file["tmp_name"]);

    if (
        !is_string($mimeType) ||
        !isset($allowedTypes[$mimeType]) ||
        $imageInfo === false ||
        ($imageInfo["mime"] ?? "") !== $mimeType
    ) {
        throw new RuntimeException(
            "Only valid JPG, PNG and WEBP images are allowed."
        );
    }

    $uploadDirectory = __DIR__ . "/../uploads/";

    if (!is_dir($uploadDirectory)) {
        if (
            !mkdir($uploadDirectory, 0755, true) &&
            !is_dir($uploadDirectory)
        ) {
            throw new RuntimeException(
                "Unable to create the uploads directory."
            );
        }
    }

    if (!is_writable($uploadDirectory)) {
        throw new RuntimeException(
            "The uploads directory is not writable."
        );
    }

    $fileName = bin2hex(random_bytes(16))
        . "."
        . $allowedTypes[$mimeType];

    $destination = $uploadDirectory . $fileName;

    if (!move_uploaded_file($file["tmp_name"], $destination)) {
        throw new RuntimeException(
            "Unable to save the product image."
        );
    }

    return "uploads/" . $fileName;
}

// ---------------------------------------------------------
// PROCESS FORM
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    foreach ($form as $key => $value) {
        $form[$key] = addProductPostString($key, $value);
    }

    $imagePath = null;

    try {

        // CSRF validation

        $submittedToken = $_POST["csrf_token"] ?? "";

        if (
            !is_string($submittedToken) ||
            !hash_equals($csrfToken, $submittedToken)
        ) {
            throw new RuntimeException(
                "Invalid form request. Please refresh and try again."
            );
        }

        // Product name

        $name = $form["name"];

        if ($name === "") {
            throw new RuntimeException(
                "Please enter the product name."
            );
        }

        if (mb_strlen($name, "UTF-8") > 255) {
            throw new RuntimeException(
                "Product name must not exceed 255 characters."
            );
        }

        // Category

        $category = $form["category"];

        if (!in_array($category, $categories, true)) {
            throw new RuntimeException(
                "Please select a valid category."
            );
        }

        // Capacity

        $capacity = null;

        if ($form["capacity_watt"] !== "") {

            $capacity = filter_var(
                $form["capacity_watt"],
                FILTER_VALIDATE_INT,
                ["options" => ["min_range" => 0]]
            );

            if ($capacity === false) {
                throw new RuntimeException(
                    "Capacity must be a valid non-negative whole number."
                );
            }
        }

        // Price

        $price = $form["price"];

        if (
            $price === "" ||
            !preg_match('/^\d+(?:\.\d{1,2})?$/', $price)
        ) {
            throw new RuntimeException(
                "Enter a valid price with up to two decimal places."
            );
        }

        if ((float)$price <= 0) {
            throw new RuntimeException(
                "Product price must be greater than zero."
            );
        }

        // Stock

        $stockQuantity = filter_var(
            $form["stock_quantity"],
            FILTER_VALIDATE_INT,
            ["options" => ["min_range" => 0]]
        );

        if ($stockQuantity === false) {
            throw new RuntimeException(
                "Stock quantity must be a non-negative whole number."
            );
        }

        // Low-stock threshold

        $lowStockThreshold = filter_var(
            $form["low_stock_threshold"],
            FILTER_VALIDATE_INT,
            ["options" => ["min_range" => 0]]
        );

        if ($lowStockThreshold === false) {
            throw new RuntimeException(
                "Low-stock threshold must be a non-negative whole number."
            );
        }

        // Description

        $description = $form["description"];

        if (mb_strlen($description, "UTF-8") > 10000) {
            throw new RuntimeException(
                "Product description must not exceed 10,000 characters."
            );
        }

        // Status

        $status = $form["status"];

        if (!in_array($status, ["active", "inactive"], true)) {
            throw new RuntimeException("Invalid product status.");
        }

        // Image

        if (
            isset($_FILES["image"]) &&
            is_array($_FILES["image"])
        ) {
            $imagePath = uploadProductImage($_FILES["image"]);
        }

        // Insert product

        $stmt = $pdo->prepare("
            INSERT INTO products (
                name,
                category,
                capacity_watt,
                price,
                description,
                image,
                status,
                stock_quantity,
                low_stock_threshold
            )
            VALUES (
                :name,
                :category,
                :capacity_watt,
                :price,
                :description,
                :image,
                :status,
                :stock_quantity,
                :low_stock_threshold
            )
        ");

        $stmt->execute([
            ":name" => $name,
            ":category" => $category,
            ":capacity_watt" => $capacity,
            ":price" => $price,
            ":description" => $description,
            ":image" => $imagePath,
            ":status" => $status,
            ":stock_quantity" => $stockQuantity,
            ":low_stock_threshold" => $lowStockThreshold
        ]);

        // Rotate token

        $_SESSION["product_csrf"] = bin2hex(random_bytes(32));

        header("Location: " . $manageProductsUrl . "&added=1");
        exit;

    } catch (PDOException $exception) {

        error_log(
            "[SolarMan Add Product Database Error] " .
            $exception->getMessage()
        );

        $error = addProductError(
            "A database error occurred while adding the product. Please try again."
        );

    } catch (RuntimeException $exception) {

        $error = addProductError($exception->getMessage());

    } catch (Throwable $exception) {

        error_log(
            "[SolarMan Add Product Error] " .
            $exception->getMessage()
        );

        $error = addProductError(
            "Unable to add the product. Please check the information and try again."
        );

    } finally {

        if ($imagePath !== null && $error !== "") {

            $uploadedFile = __DIR__ . "/../" . $imagePath;

            if (is_file($uploadedFile)) {
                @unlink($uploadedFile);
            }
        }
    }
}

// ---------------------------------------------------------
// TRANSLATED LABELS
// ---------------------------------------------------------

$pageTitle = addProductText(
    "add_product_title",
    "Add Product | SolarMan Admin",
    "পণ্য যোগ করুন | SolarMan অ্যাডমিন"
);

$productNameLabel = addProductText(
    "product_name",
    "Product Name",
    "পণ্যের নাম"
);

$categoryLabel = addProductText(
    "category",
    "Category",
    "ক্যাটাগরি"
);

$capacityLabel = addProductText(
    "capacity_watt",
    "Capacity (Watt)",
    "ধারণক্ষমতা (ওয়াট)"
);

$priceLabel = addProductText(
    "price_bdt",
    "Price (BDT)",
    "মূল্য (টাকা)"
);

$stockLabel = addProductText(
    "initial_stock",
    "Initial Stock Quantity",
    "প্রাথমিক স্টকের পরিমাণ"
);

$thresholdLabel = addProductText(
    "low_stock_threshold",
    "Low Stock Alert Threshold",
    "কম স্টকের সতর্কতা সীমা"
);

$descriptionLabel = addProductText(
    "product_description",
    "Product Description",
    "পণ্যের বিবরণ"
);

$imageLabel = addProductText(
    "product_image",
    "Product Image",
    "পণ্যের ছবি"
);

?>
<!DOCTYPE html>
<html lang="<?= addProductEscape($lang === "en" ? "en" : "bn") ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta
        name="description"
        content="<?= addProductEscape(addProductText(
            "add_product_meta",
            "Add a new product to SolarMan inventory.",
            "SolarMan ইনভেন্টরিতে নতুন পণ্য যোগ করুন।"
        )) ?>"
    >

    <title><?= addProductEscape($pageTitle) ?></title>

    <link
        rel="icon"
        href="/SolarMan/assets/images/solarman-logo.png"
    >


    <style>
        .sm-add-product {
            --sm-green: #176b43;
            --sm-green-dark: #105535;
            --sm-text: #20352a;
            --sm-muted: #718078;
            --sm-border: #e1e9e3;
            --sm-surface: #ffffff;

            width: 100%;
            max-width: 1250px;
            margin: 0 auto;
            padding: 26px 28px 36px;
            color: var(--sm-text);
        }

        .sm-add-product *,
        .sm-add-product *::before,
        .sm-add-product *::after {
            box-sizing: border-box;
        }

        .sm-add-product .sm-breadcrumb {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 9px;
            margin-bottom: 22px;
            color: var(--sm-muted);
            font-size: 13px;
        }

        .sm-add-product .sm-breadcrumb a {
            color: var(--sm-green);
            text-decoration: none;
            font-weight: 650;
        }

        .sm-add-product .sm-breadcrumb a:hover {
            text-decoration: underline;
        }

        .sm-add-product .sm-hero {
            position: relative;
            overflow: hidden;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 24px;
            padding: 30px 32px;
            margin-bottom: 24px;
            border: 1px solid #dce9df;
            border-radius: 18px;
            background:
                radial-gradient(circle at 90% 10%, #d9eee0 0, transparent 34%),
                linear-gradient(115deg, #f8fcf8 0%, #edf6ef 100%);
        }

        .sm-add-product .sm-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 11px;
            color: var(--sm-green);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.4px;
            text-transform: uppercase;
        }

        .sm-add-product .sm-eyebrow::before {
            content: "";
            width: 21px;
            height: 2px;
            border-radius: 5px;
            background: var(--sm-green);
        }

        .sm-add-product .sm-hero h1 {
            margin: 0 0 9px;
            color: #183d2a;
            font-size: clamp(25px, 3vw, 34px);
            line-height: 1.2;
            font-weight: 800;
            letter-spacing: -0.8px;
        }

        .sm-add-product .sm-hero p {
            max-width: 650px;
            margin: 0;
            color: #66776c;
            font-size: 14px;
            line-height: 1.75;
        }

        .sm-add-product .sm-hero-icon {
            display: flex;
            flex: 0 0 76px;
            align-items: center;
            justify-content: center;
            width: 76px;
            height: 76px;
            border: 1px solid #d0e5d5;
            border-radius: 22px;
            background: #ffffffc9;
            color: var(--sm-green);
            font-size: 35px;
        }

        .sm-add-product .sm-alert {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 15px 17px;
            margin-bottom: 20px;
            border: 1px solid;
            border-radius: 12px;
            font-size: 14px;
            line-height: 1.6;
        }

        .sm-add-product .sm-alert-error {
            border-color: #f1c6c3;
            background: #fff5f4;
            color: #a12c25;
        }

        .sm-add-product .sm-alert-success {
            border-color: #c7e6d0;
            background: #f0faf3;
            color: #176b43;
        }

        .sm-add-product .sm-alert-icon {
            flex: 0 0 auto;
            font-weight: 800;
        }

        .sm-add-product .sm-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 285px;
            align-items: start;
            gap: 22px;
        }

        .sm-add-product .sm-card {
            overflow: hidden;
            border: 1px solid var(--sm-border);
            border-radius: 16px;
            background: var(--sm-surface);
            box-shadow: 0 5px 20px rgba(26, 60, 39, 0.045);
        }

        .sm-add-product .sm-card-header {
            padding: 22px 25px;
            border-bottom: 1px solid #edf1ee;
        }

        .sm-add-product .sm-card-header h2 {
            margin: 0 0 5px;
            color: #20392b;
            font-size: 17px;
            font-weight: 750;
        }

        .sm-add-product .sm-card-header p {
            margin: 0;
            color: var(--sm-muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .sm-add-product .sm-form-body {
            padding: 25px;
        }

        .sm-add-product .sm-section-title {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 2px 0 18px;
            color: #294b36;
            font-size: 13px;
            font-weight: 800;
        }

        .sm-add-product .sm-section-title:not(:first-child) {
            padding-top: 24px;
            margin-top: 25px;
            border-top: 1px solid #edf1ee;
        }

        .sm-add-product .sm-section-number {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 25px;
            height: 25px;
            border-radius: 8px;
            background: #eaf5ed;
            color: var(--sm-green);
            font-size: 11px;
            font-weight: 800;
        }

        .sm-add-product .sm-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .sm-add-product .sm-field {
            display: flex;
            flex-direction: column;
            min-width: 0;
            gap: 8px;
        }

        .sm-add-product .sm-field-full {
            grid-column: 1 / -1;
        }

        .sm-add-product .sm-field label {
            color: #34483a;
            font-size: 13px;
            font-weight: 700;
        }

        .sm-add-product .sm-required {
            color: #c33b35;
        }

        .sm-add-product .sm-field input,
        .sm-add-product .sm-field select,
        .sm-add-product .sm-field textarea {
            display: block;
            width: 100%;
            min-height: 45px;
            padding: 11px 13px;
            border: 1px solid #d7e1d9;
            border-radius: 9px;
            outline: none;
            background: #ffffff;
            color: #263a2d;
            font-family: inherit;
            font-size: 13px;
            transition: border-color .18s ease, box-shadow .18s ease;
        }

        .sm-add-product .sm-field input::placeholder,
        .sm-add-product .sm-field textarea::placeholder {
            color: #a0aaa3;
        }

        .sm-add-product .sm-field input:focus,
        .sm-add-product .sm-field select:focus,
        .sm-add-product .sm-field textarea:focus {
            border-color: #4c9870;
            box-shadow: 0 0 0 3px rgba(23, 107, 67, 0.10);
        }

        .sm-add-product .sm-field textarea {
            min-height: 130px;
            resize: vertical;
            line-height: 1.7;
        }

        .sm-add-product .sm-help {
            color: #829087;
            font-size: 11px;
            line-height: 1.55;
        }

        .sm-add-product .sm-file-input {
            padding: 9px !important;
            background: #f9fbf9 !important;
        }

        .sm-add-product .sm-preview-wrap {
            display: none;
            padding: 10px;
            margin-top: 3px;
            border: 1px dashed #cbdccf;
            border-radius: 11px;
            background: #f8fbf8;
        }

        .sm-add-product .sm-preview-wrap img {
            display: block;
            max-width: 100%;
            width: auto;
            max-height: 190px;
            margin: 0 auto;
            object-fit: contain;
            border-radius: 7px;
        }

        .sm-add-product .sm-form-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 11px;
            padding-top: 22px;
            margin-top: 26px;
            border-top: 1px solid #edf1ee;
        }

        .sm-add-product .sm-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            min-height: 44px;
            padding: 11px 19px;
            border: 1px solid transparent;
            border-radius: 9px;
            cursor: pointer;
            font-family: inherit;
            font-size: 13px;
            font-weight: 750;
            text-decoration: none;
            transition: background .18s ease, border-color .18s ease, transform .18s ease;
        }

        .sm-add-product .sm-button:hover {
            transform: translateY(-1px);
        }

        .sm-add-product .sm-button-primary {
            background: var(--sm-green);
            color: #ffffff;
        }

        .sm-add-product .sm-button-primary:hover {
            background: var(--sm-green-dark);
        }

        .sm-add-product .sm-button-secondary {
            border-color: #dce5de;
            background: #ffffff;
            color: #526359;
        }

        .sm-add-product .sm-button-secondary:hover {
            border-color: #a9c9b2;
            background: #f6faf7;
        }

        .sm-add-product .sm-button:focus-visible {
            outline: 3px solid #a9d8b8;
            outline-offset: 3px;
        }

        .sm-add-product .sm-side-card {
            padding: 21px;
        }

        .sm-add-product .sm-side-card + .sm-side-card {
            margin-top: 17px;
        }

        .sm-add-product .sm-side-card h3 {
            margin: 0 0 15px;
            color: #294332;
            font-size: 14px;
            font-weight: 800;
        }

        .sm-add-product .sm-tip {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 12px 0;
            border-bottom: 1px solid #edf1ee;
        }

        .sm-add-product .sm-tip:last-child {
            padding-bottom: 0;
            border-bottom: 0;
        }

        .sm-add-product .sm-tip-icon {
            display: flex;
            flex: 0 0 30px;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: #edf6ef;
            color: var(--sm-green);
            font-size: 14px;
        }

        .sm-add-product .sm-tip strong {
            display: block;
            margin-bottom: 4px;
            color: #405448;
            font-size: 12px;
        }

        .sm-add-product .sm-tip span {
            display: block;
            color: #849087;
            font-size: 11px;
            line-height: 1.6;
        }

        .sm-add-product .sm-status-note {
            padding: 13px;
            border: 1px solid #dcebe0;
            border-radius: 10px;
            background: #f5faf6;
            color: #64766a;
            font-size: 11px;
            line-height: 1.7;
        }

        .sm-add-product .sm-footer {
            padding: 22px 0 0;
            color: #87928a;
            text-align: center;
            font-size: 11px;
        }

        @media (max-width: 950px) {
            .sm-add-product .sm-layout {
                grid-template-columns: minmax(0, 1fr);
            }

            .sm-add-product .sm-aside-col {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 16px;
            }

            .sm-add-product .sm-side-card + .sm-side-card {
                margin-top: 0;
            }
        }

        @media (max-width: 650px) {
            .sm-add-product {
                padding: 18px 14px 28px;
            }

            .sm-add-product .sm-hero {
                padding: 23px 20px;
                border-radius: 14px;
            }

            .sm-add-product .sm-hero-icon {
                flex-basis: 52px;
                width: 52px;
                height: 52px;
                border-radius: 15px;
                font-size: 25px;
            }

            .sm-add-product .sm-form-grid {
                grid-template-columns: minmax(0, 1fr);
                gap: 17px;
            }

            .sm-add-product .sm-field-full {
                grid-column: auto;
            }

            .sm-add-product .sm-card-header,
            .sm-add-product .sm-form-body {
                padding: 19px;
            }

            .sm-add-product .sm-aside-col {
                grid-template-columns: minmax(0, 1fr);
            }

            .sm-add-product .sm-form-actions {
                flex-direction: column-reverse;
                align-items: stretch;
            }

            .sm-add-product .sm-button {
                width: 100%;
            }
        }

        @media (max-width: 390px) {
            .sm-add-product .sm-hero-icon {
                display: none;
            }
        }
    </style>
</head>

<body>



<?php require_once __DIR__ . "/../includes/navigation.php"; ?>

<div class="sm-add-product">

    <div class="sm-breadcrumb">
        <a href="<?= addProductEscape($manageProductsUrl) ?>">
            <?= addProductEscape(addProductText(
                "manage_products",
                "Manage Products",
                "পণ্য পরিচালনা"
            )) ?>
        </a>

        <span aria-hidden="true">/</span>

        <span>
            <?= addProductEscape(addProductText(
                "add_new_product",
                "Add New Product",
                "নতুন পণ্য যোগ করুন"
            )) ?>
        </span>
    </div>

    <?php if ($success): ?>
        <div class="sm-alert sm-alert-success" role="status">
            <span class="sm-alert-icon">✓</span>
            <span>
                <?= addProductEscape(addProductText(
                    "product_added_success",
                    "Product added successfully. Your inventory has been updated.",
                    "পণ্য সফলভাবে যোগ করা হয়েছে। আপনার ইনভেন্টরি আপডেট হয়েছে।"
                )) ?>
            </span>
        </div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="sm-alert sm-alert-error" role="alert">
            <span class="sm-alert-icon">!</span>
            <span><?= addProductEscape($error) ?></span>
        </div>
    <?php endif; ?>

    <div class="sm-layout">

        <section class="sm-card">

            <div class="sm-card-header">
                <h2>
                    <?= addProductEscape(addProductText(
                        "product_information",
                        "Product Information",
                        "পণ্যের তথ্য"
                    )) ?>
                </h2>

                <p>
                    <?= addProductEscape(addProductText(
                        "product_form_intro",
                        "Complete the required fields below to create your product.",
                        "নতুন পণ্য তৈরি করতে নিচের প্রয়োজনীয় তথ্য পূরণ করুন।"
                    )) ?>
                </p>
            </div>

            <div class="sm-form-body">

                <form
                    method="POST"
                    action="<?= addProductEscape($addProductUrl) ?>"
                    enctype="multipart/form-data"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= addProductEscape($csrfToken) ?>"
                    >

                    <div class="sm-section-title">
                        <span class="sm-section-number">01</span>
                        <?= addProductEscape(addProductText(
                            "basic_information",
                            "Basic Information",
                            "প্রাথমিক তথ্য"
                        )) ?>
                    </div>

                    <div class="sm-form-grid">

                        <div class="sm-field">

                            <label for="name">
                                <?= addProductEscape($productNameLabel) ?>
                                <span class="sm-required">*</span>
                            </label>

                            <input
                                type="text"
                                id="name"
                                name="name"
                                maxlength="255"
                                value="<?= addProductEscape($form["name"]) ?>"
                                placeholder="<?= addProductEscape(addProductText(
                                    "name_placeholder",
                                    "Example: Solar Panel 550W",
                                    "উদাহরণ: Solar Panel 550W"
                                )) ?>"
                                autocomplete="off"
                                required
                            >

                        </div>

                        <div class="sm-field">

                            <label for="category">
                                <?= addProductEscape($categoryLabel) ?>
                                <span class="sm-required">*</span>
                            </label>

                            <select id="category" name="category" required>

                                <?php foreach ($categories as $categoryOption): ?>

                                    <?php
                                    $categoryNames = [
                                        "Solar Panel" => addProductText("category_solar_panel", "Solar Panel", "সোলার প্যানেল"),
                                        "Battery" => addProductText("category_battery", "Battery", "ব্যাটারি"),
                                        "Inverter" => addProductText("category_inverter", "Inverter", "ইনভার্টার"),
                                        "Other" => addProductText("category_other", "Other", "অন্যান্য")
                                    ];
                                    ?>

                                    <option
                                        value="<?= addProductEscape($categoryOption) ?>"
                                        <?= $form["category"] === $categoryOption ? "selected" : "" ?>
                                    >
                                        <?= addProductEscape($categoryNames[$categoryOption]) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="sm-field">

                            <label for="capacity_watt">
                                <?= addProductEscape($capacityLabel) ?>
                            </label>

                            <input
                                type="number"
                                id="capacity_watt"
                                name="capacity_watt"
                                min="0"
                                step="1"
                                value="<?= addProductEscape($form["capacity_watt"]) ?>"
                                placeholder="<?= addProductEscape(addProductText(
                                    "capacity_placeholder",
                                    "Example: 550",
                                    "উদাহরণ: ৫৫০"
                                )) ?>"
                            >

                            <span class="sm-help">
                                <?= addProductEscape(addProductText(
                                    "capacity_help",
                                    "Leave blank if capacity does not apply.",
                                    "প্রযোজ্য না হলে ফাঁকা রাখুন।"
                                )) ?>
                            </span>

                        </div>

                        <div class="sm-field">

                            <label for="price">
                                <?= addProductEscape($priceLabel) ?>
                                <span class="sm-required">*</span>
                            </label>

                            <input
                                type="number"
                                id="price"
                                name="price"
                                min="0.01"
                                step="0.01"
                                value="<?= addProductEscape($form["price"]) ?>"
                                placeholder="<?= addProductEscape(addProductText(
                                    "price_placeholder",
                                    "Example: 25000.00",
                                    "উদাহরণ: ২৫০০০.০০"
                                )) ?>"
                                required
                            >

                            <span class="sm-help">
                                <?= addProductEscape(addProductText(
                                    "price_help",
                                    "Enter the selling price in Bangladeshi Taka (৳).",
                                    "বাংলাদেশি টাকায় (৳) বিক্রয়মূল্য লিখুন।"
                                )) ?>
                            </span>

                        </div>

                    </div>

                    <div class="sm-section-title">
                        <span class="sm-section-number">02</span>
                        <?= addProductEscape(addProductText(
                            "inventory_settings",
                            "Inventory Settings",
                            "ইনভেন্টরি সেটিংস"
                        )) ?>
                    </div>

                    <div class="sm-form-grid">

                        <div class="sm-field">

                            <label for="stock_quantity">
                                <?= addProductEscape($stockLabel) ?>
                                <span class="sm-required">*</span>
                            </label>

                            <input
                                type="number"
                                id="stock_quantity"
                                name="stock_quantity"
                                min="0"
                                step="1"
                                value="<?= addProductEscape($form["stock_quantity"]) ?>"
                                required
                            >

                        </div>

                        <div class="sm-field">

                            <label for="low_stock_threshold">
                                <?= addProductEscape($thresholdLabel) ?>
                                <span class="sm-required">*</span>
                            </label>

                            <input
                                type="number"
                                id="low_stock_threshold"
                                name="low_stock_threshold"
                                min="0"
                                step="1"
                                value="<?= addProductEscape($form["low_stock_threshold"]) ?>"
                                required
                            >

                            <span class="sm-help">
                                <?= addProductEscape(addProductText(
                                    "stock_help",
                                    "A low-stock alert is triggered when stock reaches this quantity or lower.",
                                    "স্টক এই পরিমাণে বা এর নিচে নামলে সতর্কবার্তা দেখানো হবে।"
                                )) ?>
                            </span>

                        </div>

                        <div class="sm-field">

                            <label for="status">
                                <?= addProductEscape(addProductText(
                                    "product_status",
                                    "Product Status",
                                    "পণ্যের অবস্থা"
                                )) ?>
                                <span class="sm-required">*</span>
                            </label>

                            <select id="status" name="status" required>

                                <option
                                    value="active"
                                    <?= $form["status"] === "active" ? "selected" : "" ?>
                                >
                                    <?= addProductEscape(addProductText(
                                        "active",
                                        "Active",
                                        "সক্রিয়"
                                    )) ?>
                                </option>

                                <option
                                    value="inactive"
                                    <?= $form["status"] === "inactive" ? "selected" : "" ?>
                                >
                                    <?= addProductEscape(addProductText(
                                        "inactive",
                                        "Inactive",
                                        "নিষ্ক্রিয়"
                                    )) ?>
                                </option>

                            </select>

                            <span class="sm-help">
                                <?= addProductEscape(addProductText(
                                    "status_help",
                                    "Inactive products are not available for normal customer purchasing.",
                                    "নিষ্ক্রিয় পণ্য সাধারণ গ্রাহক কেনাকাটার জন্য উপলব্ধ থাকবে না।"
                                )) ?>
                            </span>

                        </div>

                    </div>

                    <div class="sm-section-title">
                        <span class="sm-section-number">03</span>
                        <?= addProductEscape(addProductText(
                            "media_description",
                            "Media & Description",
                            "ছবি ও বিবরণ"
                        )) ?>
                    </div>

                    <div class="sm-form-grid">

                        <div class="sm-field sm-field-full">

                            <label for="image">
                                <?= addProductEscape($imageLabel) ?>
                            </label>

                            <input
                                class="sm-file-input"
                                type="file"
                                id="image"
                                name="image"
                                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                            >

                            <span class="sm-help">
                                <?= addProductEscape(addProductText(
                                    "image_help",
                                    "Optional. JPG, PNG or WEBP format. Maximum file size: 5 MB.",
                                    "ঐচ্ছিক। JPG, PNG অথবা WEBP ফরম্যাট। সর্বোচ্চ ফাইল সাইজ: ৫ এমবি।"
                                )) ?>
                            </span>

                            <div class="sm-preview-wrap" id="previewWrap">
                                <img
                                    id="imagePreview"
                                    alt="<?= addProductEscape(addProductText(
                                        "image_preview_alt",
                                        "Product image preview",
                                        "পণ্যের ছবির প্রিভিউ"
                                    )) ?>"
                                >
                            </div>

                        </div>

                        <div class="sm-field sm-field-full">

                            <label for="description">
                                <?= addProductEscape($descriptionLabel) ?>
                            </label>

                            <textarea
                                id="description"
                                name="description"
                                maxlength="10000"
                                placeholder="<?= addProductEscape(addProductText(
                                    "description_placeholder",
                                    "Enter product specifications, features and other details...",
                                    "পণ্যের বৈশিষ্ট্য, স্পেসিফিকেশন এবং অন্যান্য বিস্তারিত লিখুন..."
                                )) ?>"
                            ><?= addProductEscape($form["description"]) ?></textarea>

                            <span class="sm-help">
                                <?= addProductEscape(addProductText(
                                    "description_help",
                                    "Maximum 10,000 characters.",
                                    "সর্বোচ্চ ১০,০০০ অক্ষর।"
                                )) ?>
                            </span>

                        </div>

                    </div>

                    <div class="sm-form-actions">

                        <a
                            href="<?= addProductEscape($manageProductsUrl) ?>"
                            class="sm-button sm-button-secondary"
                        >
                            <?= addProductEscape(addProductText(
                                "cancel",
                                "Cancel",
                                "বাতিল"
                            )) ?>
                        </a>

                        <button
                            type="submit"
                            class="sm-button sm-button-primary"
                        >
                            <span aria-hidden="true">＋</span>
                            <?= addProductEscape(addProductText(
                                "add_product_button",
                                "Add Product",
                                "পণ্য যোগ করুন"
                            )) ?>
                        </button>

                    </div>

                </form>

            </div>

        </section>

        <aside class="sm-aside-col">

            <section class="sm-card sm-side-card">

                <h3>
                    <?= addProductEscape(addProductText(
                        "product_guidelines",
                        "Product Guidelines",
                        "পণ্য যোগ করার নির্দেশনা"
                    )) ?>
                </h3>

                <div class="sm-tip">
                    <div class="sm-tip-icon">✓</div>
                    <div>
                        <strong>
                            <?= addProductEscape(addProductText(
                                "accurate_details",
                                "Accurate Details",
                                "সঠিক তথ্য"
                            )) ?>
                        </strong>
                        <span>
                            <?= addProductEscape(addProductText(
                                "accurate_details_help",
                                "Use a clear product name and correct specifications.",
                                "পণ্যের স্পষ্ট নাম এবং সঠিক বৈশিষ্ট্য ব্যবহার করুন।"
                            )) ?>
                        </span>
                    </div>
                </div>

                <div class="sm-tip">
                    <div class="sm-tip-icon">৳</div>
                    <div>
                        <strong>
                            <?= addProductEscape(addProductText(
                                "pricing",
                                "Pricing",
                                "মূল্য নির্ধারণ"
                            )) ?>
                        </strong>
                        <span>
                            <?= addProductEscape(addProductText(
                                "pricing_help",
                                "Double-check the selling price before publishing.",
                                "প্রকাশ করার আগে বিক্রয়মূল্য যাচাই করুন।"
                            )) ?>
                        </span>
                    </div>
                </div>

                <div class="sm-tip">
                    <div class="sm-tip-icon">▦</div>
                    <div>
                        <strong>
                            <?= addProductEscape(addProductText(
                                "stock_tracking",
                                "Stock Tracking",
                                "স্টক পর্যবেক্ষণ"
                            )) ?>
                        </strong>
                        <span>
                            <?= addProductEscape(addProductText(
                                "stock_tracking_help",
                                "Set the correct stock quantity and alert threshold.",
                                "সঠিক স্টক পরিমাণ এবং সতর্কতা সীমা নির্ধারণ করুন।"
                            )) ?>
                        </span>
                    </div>
                </div>

                <div class="sm-tip">
                    <div class="sm-tip-icon">▧</div>
                    <div>
                        <strong>
                            <?= addProductEscape(addProductText(
                                "quality_image",
                                "Quality Image",
                                "মানসম্মত ছবি"
                            )) ?>
                        </strong>
                        <span>
                            <?= addProductEscape(addProductText(
                                "quality_image_help",
                                "Use a clear product image to help customers identify the item.",
                                "গ্রাহকদের পণ্য চিনতে সাহায্য করার জন্য পরিষ্কার ছবি ব্যবহার করুন।"
                            )) ?>
                        </span>
                    </div>
                </div>

            </section>

            <section class="sm-card sm-side-card">

                <h3>
                    <?= addProductEscape(addProductText(
                        "publishing_note",
                        "Publishing Note",
                        "প্রকাশ সংক্রান্ত তথ্য"
                    )) ?>
                </h3>

                <div class="sm-status-note">
                    <?= addProductEscape(addProductText(
                        "publishing_note_help",
                        "Products marked Active can be made available to customers according to your existing product visibility rules. Inactive products remain unavailable for normal purchasing.",
                        "Active হিসেবে চিহ্নিত পণ্য আপনার বিদ্যমান পণ্য প্রদর্শনের নিয়ম অনুযায়ী গ্রাহকদের জন্য উপলব্ধ হতে পারে। Inactive পণ্য সাধারণ কেনাকাটার জন্য উপলব্ধ থাকবে না।"
                    )) ?>
                </div>

            </section>

        </aside>

    </div>

    <footer class="sm-footer">
        <?= addProductEscape(addProductText(
            "admin_panel",
            "SolarMan Admin Panel",
            "SolarMan অ্যাডমিন প্যানেল"
        )) ?>
    </footer>

</div>

<script>
(function () {
    "use strict";

    const imageInput = document.getElementById("image");
    const previewWrap = document.getElementById("previewWrap");
    const imagePreview = document.getElementById("imagePreview");

    if (!imageInput || !previewWrap || !imagePreview) {
        return;
    }

    let previewUrl = null;

    const allowedTypes = [
        "image/jpeg",
        "image/png",
        "image/webp"
    ];

    const typeError = <?= json_encode(
        addProductText(
            "js_image_types",
            "Only JPG, PNG and WEBP images are allowed.",
            "শুধুমাত্র JPG, PNG এবং WEBP ছবি অনুমোদিত।"
        ),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ) ?>;

    const sizeError = <?= json_encode(
        addProductText(
            "js_image_size",
            "Image size must be greater than zero and must not exceed 5 MB.",
            "ছবির আকার শূন্যের বেশি এবং সর্বোচ্চ ৫ এমবি হতে হবে।"
        ),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ) ?>;

    function clearPreview() {
        if (previewUrl !== null) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }

        imagePreview.removeAttribute("src");
        previewWrap.style.display = "none";
    }

    imageInput.addEventListener("change", function () {
        clearPreview();

        const file = this.files && this.files[0];

        if (!file) {
            return;
        }

        if (!allowedTypes.includes(file.type)) {
            alert(typeError);
            this.value = "";
            return;
        }

        if (file.size <= 0 || file.size > 5 * 1024 * 1024) {
            alert(sizeError);
            this.value = "";
            return;
        }

        previewUrl = URL.createObjectURL(file);
        imagePreview.src = previewUrl;
        previewWrap.style.display = "block";
    });

    window.addEventListener("beforeunload", clearPreview);
})();
</script>

</body>
</html>
