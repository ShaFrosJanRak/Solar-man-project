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
$formAction = "/SolarMan/admin/admin_products.php?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// HELPERS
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

if (!function_exists("adminProductsText")) {
    function adminProductsText(string $english, string $bangla): string
    {
        return languageText($english, $bangla);
    }
}

function adminProductsError(string $message): string
{
    $translations = [
        "Invalid image upload." => "অবৈধ ছবি আপলোড।",
        "Image upload failed. Please try again." => "ছবি আপলোড ব্যর্থ হয়েছে। আবার চেষ্টা করুন।",
        "Invalid uploaded image." => "আপলোড করা ছবিটি বৈধ নয়।",
        "Image size must be greater than zero and must not exceed 5 MB." => "ছবির আকার শূন্যের বেশি এবং সর্বোচ্চ ৫ এমবি হতে হবে।",
        "Only valid JPG, PNG and WEBP images are allowed." => "শুধুমাত্র বৈধ JPG, PNG এবং WEBP ছবি অনুমোদিত।",
        "Unable to create the uploads directory." => "আপলোড ফোল্ডার তৈরি করা যায়নি।",
        "The uploads directory is not writable." => "আপলোড ফোল্ডারে লেখার অনুমতি নেই।",
        "Unable to save the uploaded image." => "আপলোড করা ছবি সংরক্ষণ করা যায়নি।",
        "Invalid request. Please refresh the page and try again." => "অনুরোধটি সঠিক নয়। পৃষ্ঠাটি রিফ্রেশ করে আবার চেষ্টা করুন।",
        "Please enter a valid product name (maximum 255 characters)." => "সঠিক পণ্যের নাম লিখুন (সর্বোচ্চ ২৫৫ অক্ষর)।",
        "Please select a valid product category." => "সঠিক পণ্য ক্যাটাগরি নির্বাচন করুন।",
        "Please enter a valid positive watt capacity." => "সঠিক ধনাত্মক ওয়াট ধারণক্ষমতা লিখুন।",
        "Please enter a valid product price with up to two decimal places." => "সর্বোচ্চ দুই দশমিক ঘরসহ সঠিক পণ্যের মূল্য লিখুন।",
        "Please enter a valid non-negative stock quantity." => "শূন্য বা তার বেশি সঠিক স্টকের পরিমাণ লিখুন।",
        "Please enter a valid low-stock threshold." => "সঠিক কম স্টকের সতর্কতা সীমা লিখুন।",
        "Product description must not exceed 10,000 characters." => "পণ্যের বিবরণ ১০,০০০ অক্ষরের বেশি হতে পারবে না।",
        "A database error occurred while adding the product. Please try again." => "পণ্য যোগ করার সময় ডেটাবেজে সমস্যা হয়েছে। আবার চেষ্টা করুন।",
        "Unable to add the product. Please check the information and try again." => "পণ্য যোগ করা যায়নি। তথ্য যাচাই করে আবার চেষ্টা করুন।"
    ];

    if (!isset($translations[$message])) {
        return $message;
    }

    return languageText($message, $translations[$message]);
}

function adminProductsPostString(string $key, string $default = ""): string
{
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
    "category" => "",
    "capacity" => "",
    "price" => "",
    "stock_quantity" => "0",
    "low_stock_threshold" => "5",
    "description" => ""
];

$error = "";

$categories = [
    "Solar Panel",
    "Battery",
    "Inverter",
    "Other"
];

// ---------------------------------------------------------
// PRODUCT IMAGE UPLOAD
// ---------------------------------------------------------

function adminProductsUploadImage(array $file): ?string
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
        !is_int($file["size"]) ||
        !is_uploaded_file($file["tmp_name"])
    ) {
        throw new RuntimeException("Invalid uploaded image.");
    }

    if (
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
            "Unable to save the uploaded image."
        );
    }

    return "uploads/" . $fileName;
}

// ---------------------------------------------------------
// HANDLE PRODUCT CREATION
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    foreach ($form as $key => $default) {
        $form[$key] = adminProductsPostString($key, $default);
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
                "Invalid request. Please refresh the page and try again."
            );
        }

        // Product name

        $name = $form["name"];

        if (
            $name === "" ||
            mb_strlen($name, "UTF-8") > 255
        ) {
            throw new RuntimeException(
                "Please enter a valid product name (maximum 255 characters)."
            );
        }

        // Category

        $category = $form["category"];

        if (!in_array($category, $categories, true)) {
            throw new RuntimeException(
                "Please select a valid product category."
            );
        }

        // Capacity

        $capacity = null;

        if ($form["capacity"] !== "") {

            $capacity = filter_var(
                $form["capacity"],
                FILTER_VALIDATE_INT,
                [
                    "options" => [
                        "min_range" => 1,
                        "max_range" => 2147483647
                    ]
                ]
            );

            if ($capacity === false) {
                throw new RuntimeException(
                    "Please enter a valid positive watt capacity."
                );
            }
        }

        // Price

        $price = $form["price"];

        if (
            $price === "" ||
            !preg_match('/^\d+(?:\.\d{1,2})?$/', $price) ||
            (float)$price <= 0 ||
            (float)$price > 999999999
        ) {
            throw new RuntimeException(
                "Please enter a valid product price with up to two decimal places."
            );
        }

        // Stock quantity

        $stockQuantity = filter_var(
            $form["stock_quantity"],
            FILTER_VALIDATE_INT,
            [
                "options" => [
                    "min_range" => 0,
                    "max_range" => 2147483647
                ]
            ]
        );

        if ($stockQuantity === false) {
            throw new RuntimeException(
                "Please enter a valid non-negative stock quantity."
            );
        }

        // Low-stock threshold

        $lowStockThreshold = filter_var(
            $form["low_stock_threshold"],
            FILTER_VALIDATE_INT,
            [
                "options" => [
                    "min_range" => 0,
                    "max_range" => 2147483647
                ]
            ]
        );

        if ($lowStockThreshold === false) {
            throw new RuntimeException(
                "Please enter a valid low-stock threshold."
            );
        }

        // Description

        $description = $form["description"];

        if (mb_strlen($description, "UTF-8") > 10000) {
            throw new RuntimeException(
                "Product description must not exceed 10,000 characters."
            );
        }

        // Image upload

        if (
            isset($_FILES["image"]) &&
            is_array($_FILES["image"])
        ) {
            $imagePath = adminProductsUploadImage($_FILES["image"]);
        }

        // Insert product
        // Keep the existing database columns and relationships.

        $stmt = $pdo->prepare("
            INSERT INTO products (
                name,
                category,
                capacity_watt,
                price,
                description,
                image,
                stock_quantity,
                low_stock_threshold
            )
            VALUES (
                :name,
                :category,
                :capacity,
                :price,
                :description,
                :image,
                :stock_quantity,
                :low_stock_threshold
            )
        ");

        $stmt->execute([
            ":name" => $name,
            ":category" => $category,
            ":capacity" => $capacity,
            ":price" => $price,
            ":description" => $description,
            ":image" => $imagePath,
            ":stock_quantity" => $stockQuantity,
            ":low_stock_threshold" => $lowStockThreshold
        ]);

        // Rotate token after successful insertion.

        $_SESSION["product_csrf"] = bin2hex(random_bytes(32));

        header("Location: " . $manageProductsUrl . "&added=1");
        exit;

    } catch (PDOException $exception) {

        error_log(
            "[SolarMan Admin Products Database Error] " .
            $exception->getMessage()
        );

        $error = adminProductsError(
            "A database error occurred while adding the product. Please try again."
        );

    } catch (RuntimeException $exception) {

        $error = adminProductsError($exception->getMessage());

    } catch (Throwable $exception) {

        error_log(
            "[SolarMan Admin Products Error] " .
            $exception->getMessage()
        );

        $error = adminProductsError(
            "Unable to add the product. Please check the information and try again."
        );

    } finally {

        // Remove the uploaded image if the database insert failed.

        if ($imagePath !== null && $error !== "") {

            $uploadedFile = __DIR__ . "/../" . $imagePath;

            if (is_file($uploadedFile)) {
                @unlink($uploadedFile);
            }
        }
    }
}

// ---------------------------------------------------------
// PAGE TEXT
// ---------------------------------------------------------

$pageTitle = adminProductsText(
    "Add New Product",
    "নতুন পণ্য যোগ করুন"
);

$pageDescription = adminProductsText(
    "Create a product listing and configure its pricing, specifications and inventory.",
    "নতুন পণ্য যুক্ত করুন এবং এর মূল্য, বৈশিষ্ট্য ও স্টকের তথ্য নির্ধারণ করুন।"
);

?>
<!DOCTYPE html>
<html lang="<?= e($lang === "en" ? "en" : "bn") ?>">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta
        name="description"
        content="<?= e($pageDescription) ?>"
    >

    <title><?= e($pageTitle) ?> | SolarMan Admin</title>

    <link
        rel="icon"
        href="/SolarMan/assets/images/solarman-logo.png"
    >


    <style>

        .sm-add-product {
            width: 100%;
            max-width: 1240px;
            margin: 0 auto;
            padding: 24px 28px 40px;
            color: #24352c;
        }

        .sm-add-product *,
        .sm-add-product *::before,
        .sm-add-product *::after {
            box-sizing: border-box;
        }

        .sm-add-product .sm-page-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 20px;
            margin: 18px 0 28px;
        }

        .sm-add-product .sm-heading-copy {
            max-width: 720px;
        }

        .sm-add-product .sm-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
            color: #176b43;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .sm-add-product .sm-eyebrow::before {
            content: "";
            width: 22px;
            height: 2px;
            background: #27945d;
            border-radius: 5px;
        }

        .sm-add-product .sm-page-heading h1 {
            margin: 0 0 9px;
            color: #173d2b;
            font-size: clamp(26px, 3vw, 36px);
            line-height: 1.2;
            font-weight: 800;
            letter-spacing: -0.8px;
        }

        .sm-add-product .sm-page-heading p {
            margin: 0;
            color: #718078;
            font-size: 14px;
            line-height: 1.7;
        }

        .sm-add-product .sm-back-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            min-height: 43px;
            padding: 0 16px;
            border: 1px solid #d9e5dc;
            border-radius: 9px;
            background: #ffffff;
            color: #285d40;
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
            transition: 0.2s ease;
        }

        .sm-add-product .sm-back-link:hover {
            border-color: #a8cbb4;
            background: #f4faf6;
            color: #176b43;
        }

        .sm-add-product .sm-form-card {
            overflow: hidden;
            border: 1px solid #e2eae4;
            border-radius: 16px;
            background: #ffffff;
            box-shadow: 0 8px 28px rgba(24, 65, 43, 0.055);
        }

        .sm-add-product .sm-card-header {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 23px 28px;
            border-bottom: 1px solid #edf1ee;
            background: linear-gradient(110deg, #fbfdfb, #f5faf6);
        }

        .sm-add-product .sm-card-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 44px;
            height: 44px;
            flex: 0 0 44px;
            border-radius: 12px;
            background: #e8f4ec;
            color: #176b43;
        }

        .sm-add-product .sm-card-icon svg {
            width: 22px;
            height: 22px;
        }

        .sm-add-product .sm-card-header h2 {
            margin: 0 0 4px;
            color: #214331;
            font-size: 17px;
            font-weight: 800;
        }

        .sm-add-product .sm-card-header p {
            margin: 0;
            color: #829087;
            font-size: 12px;
            line-height: 1.5;
        }

        .sm-add-product .sm-form-body {
            padding: 28px;
        }

        .sm-add-product .sm-alert {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            margin-bottom: 23px;
            padding: 14px 16px;
            border: 1px solid #f0caca;
            border-radius: 10px;
            background: #fff5f4;
            color: #a52a2a;
            font-size: 13px;
            line-height: 1.6;
        }

        .sm-add-product .sm-alert svg {
            width: 19px;
            height: 19px;
            flex: 0 0 19px;
            margin-top: 1px;
        }

        .sm-add-product .sm-section {
            margin-bottom: 28px;
        }

        .sm-add-product .sm-section-heading {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 18px;
            padding-bottom: 12px;
            border-bottom: 1px solid #edf1ee;
        }

        .sm-add-product .sm-section-heading svg {
            width: 19px;
            height: 19px;
            color: #27804f;
            flex: 0 0 19px;
        }

        .sm-add-product .sm-section-heading h3 {
            margin: 0;
            color: #254734;
            font-size: 14px;
            font-weight: 800;
        }

        .sm-add-product .sm-section-heading span {
            margin-left: auto;
            color: #99a49d;
            font-size: 11px;
        }

        .sm-add-product .sm-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px 22px;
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
            color: #354b3d;
            font-size: 12px;
            font-weight: 750;
        }

        .sm-add-product .sm-required {
            color: #c04444;
        }

        .sm-add-product .sm-field input,
        .sm-add-product .sm-field select,
        .sm-add-product .sm-field textarea {
            display: block;
            width: 100%;
            min-height: 45px;
            padding: 11px 13px;
            border: 1px solid #dce5de;
            border-radius: 9px;
            outline: none;
            background: #ffffff;
            color: #263b2e;
            font-family: inherit;
            font-size: 13px;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .sm-add-product .sm-field input::placeholder,
        .sm-add-product .sm-field textarea::placeholder {
            color: #a5afa8;
        }

        .sm-add-product .sm-field input:focus,
        .sm-add-product .sm-field select:focus,
        .sm-add-product .sm-field textarea:focus {
            border-color: #42976a;
            box-shadow: 0 0 0 3px rgba(39, 128, 79, 0.10);
        }

        .sm-add-product .sm-field textarea {
            min-height: 130px;
            resize: vertical;
            line-height: 1.7;
        }

        .sm-add-product .sm-help {
            color: #8a978e;
            font-size: 11px;
            line-height: 1.6;
        }

        .sm-add-product .sm-stock-panel {
            padding: 20px;
            border: 1px solid #dfece2;
            border-radius: 12px;
            background: #f7fbf8;
        }

        .sm-add-product .sm-stock-panel-header {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin-bottom: 19px;
        }

        .sm-add-product .sm-stock-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 37px;
            height: 37px;
            flex: 0 0 37px;
            border-radius: 10px;
            background: #e5f2e9;
            color: #176b43;
        }

        .sm-add-product .sm-stock-icon svg {
            width: 19px;
            height: 19px;
        }

        .sm-add-product .sm-stock-panel-header h4 {
            margin: 1px 0 5px;
            color: #28563a;
            font-size: 13px;
            font-weight: 800;
        }

        .sm-add-product .sm-stock-panel-header p {
            margin: 0;
            color: #829087;
            font-size: 11px;
            line-height: 1.6;
        }

        .sm-add-product .sm-image-upload {
            padding: 18px;
            border: 1px dashed #cbdcd0;
            border-radius: 11px;
            background: #fbfdfb;
        }

        .sm-add-product .sm-image-upload input {
            padding: 9px;
            background: #ffffff;
        }

        .sm-add-product .sm-image-preview {
            display: none;
            width: 180px;
            height: 150px;
            margin-top: 14px;
            padding: 6px;
            border: 1px solid #dce7df;
            border-radius: 10px;
            background: #ffffff;
            object-fit: contain;
        }

        .sm-add-product .sm-form-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 14px;
            margin-top: 28px;
            padding-top: 22px;
            border-top: 1px solid #edf1ee;
        }

        .sm-add-product .sm-footer-note {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #849188;
            font-size: 11px;
        }

        .sm-add-product .sm-footer-note svg {
            width: 16px;
            height: 16px;
            color: #39865a;
        }

        .sm-add-product .sm-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .sm-add-product .sm-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 44px;
            padding: 0 19px;
            border: 1px solid transparent;
            border-radius: 9px;
            cursor: pointer;
            text-decoration: none;
            font-family: inherit;
            font-size: 12px;
            font-weight: 800;
            transition: 0.2s ease;
        }

        .sm-add-product .sm-button svg {
            width: 16px;
            height: 16px;
        }

        .sm-add-product .sm-button-primary {
            background: #176b43;
            color: #ffffff;
            box-shadow: 0 3px 8px rgba(23, 107, 67, 0.15);
        }

        .sm-add-product .sm-button-primary:hover {
            background: #105735;
            transform: translateY(-1px);
        }

        .sm-add-product .sm-button-secondary {
            border-color: #dce5de;
            background: #ffffff;
            color: #617168;
        }

        .sm-add-product .sm-button-secondary:hover {
            border-color: #bdcec2;
            background: #f7faf8;
        }

        .sm-add-product .sm-button:focus-visible,
        .sm-add-product .sm-back-link:focus-visible {
            outline: 3px solid #b9dfc7;
            outline-offset: 3px;
        }

        .sm-add-product .sm-page-footer {
            padding: 25px 0 5px;
            color: #98a39b;
            text-align: center;
            font-size: 11px;
        }

        @media (max-width: 760px) {

            .sm-add-product {
                padding: 18px 16px 30px;
            }

            .sm-add-product .sm-page-heading {
                align-items: flex-start;
                flex-direction: column;
                margin-top: 14px;
            }

            .sm-add-product .sm-back-link {
                width: 100%;
            }

            .sm-add-product .sm-card-header {
                padding: 19px;
            }

            .sm-add-product .sm-form-body {
                padding: 20px;
            }

            .sm-add-product .sm-form-grid {
                grid-template-columns: 1fr;
                gap: 17px;
            }

            .sm-add-product .sm-field-full {
                grid-column: auto;
            }

            .sm-add-product .sm-form-footer {
                align-items: stretch;
                flex-direction: column;
            }

            .sm-add-product .sm-actions {
                width: 100%;
                flex-direction: column-reverse;
            }

            .sm-add-product .sm-button {
                width: 100%;
            }
        }

        @media (max-width: 420px) {

            .sm-add-product {
                padding-right: 12px;
                padding-left: 12px;
            }

            .sm-add-product .sm-form-body {
                padding: 16px;
            }

            .sm-add-product .sm-stock-panel {
                padding: 15px;
            }

            .sm-add-product .sm-section-heading span {
                display: none;
            }
        }

    </style>

</head>

<body>



<?php require_once __DIR__ . "/../includes/navigation.php"; ?>

<div class="sm-add-product">

    <main>

        <div class="sm-back-row" style="display:flex;justify-content:flex-end;margin-bottom:18px">

            <a
                href="<?= e($manageProductsUrl) ?>"
                class="sm-back-link"
            >
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m15 18-6-6 6-6"/>
                    <path d="M20 12H9"/>
                </svg>

                <?= e(adminProductsText("Back to Products", "পণ্যের তালিকায় ফিরুন")) ?>
            </a>

        </div>

        <section class="sm-form-card">

            <div class="sm-card-header">

                <div class="sm-card-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 5v14"/>
                        <path d="M5 12h14"/>
                        <rect x="3" y="3" width="18" height="18" rx="4"/>
                    </svg>
                </div>

                <div>
                    <h2>
                        <?= e(adminProductsText("Product Information", "পণ্যের তথ্য")) ?>
                    </h2>

                    <p>
                        <?= e(adminProductsText(
                            "Complete the information below to create a new inventory item.",
                            "নতুন পণ্য যুক্ত করতে নিচের তথ্যগুলো পূরণ করুন।"
                        )) ?>
                    </p>
                </div>

            </div>

            <div class="sm-form-body">

                <?php if ($error !== ""): ?>

                    <div class="sm-alert" role="alert">

                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="12" cy="12" r="10"/>
                            <path d="M12 8v4"/>
                            <path d="M12 16h.01"/>
                        </svg>

                        <div><?= e($error) ?></div>

                    </div>

                <?php endif; ?>

                <form
                    method="POST"
                    action="<?= e($formAction) ?>"
                    enctype="multipart/form-data"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($csrfToken) ?>"
                    >

                    <!-- BASIC PRODUCT INFORMATION -->

                    <section class="sm-section">

                        <div class="sm-section-heading">

                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="3" y="3" width="18" height="18" rx="3"/>
                                <path d="M3 9h18"/>
                                <path d="M9 21V9"/>
                            </svg>

                            <h3>
                                <?= e(adminProductsText("Basic Product Details", "পণ্যের প্রাথমিক তথ্য")) ?>
                            </h3>

                            <span>01 / 03</span>

                        </div>

                        <div class="sm-form-grid">

                            <div class="sm-field">

                                <label for="name">
                                    <?= e(adminProductsText("Product Name", "পণ্যের নাম")) ?>
                                    <span class="sm-required">*</span>
                                </label>

                                <input
                                    type="text"
                                    id="name"
                                    name="name"
                                    maxlength="255"
                                    required
                                    value="<?= e($form["name"]) ?>"
                                    placeholder="<?= e(adminProductsText("Example: Solar Panel 550W", "উদাহরণ: Solar Panel 550W")) ?>"
                                >

                            </div>

                            <div class="sm-field">

                                <label for="category">
                                    <?= e(adminProductsText("Product Category", "পণ্যের ক্যাটাগরি")) ?>
                                    <span class="sm-required">*</span>
                                </label>

                                <select id="category" name="category" required>

                                    <option value="">
                                        <?= e(adminProductsText("Select a category", "ক্যাটাগরি নির্বাচন করুন")) ?>
                                    </option>

                                    <?php foreach ($categories as $categoryOption): ?>

                                        <option
                                            value="<?= e($categoryOption) ?>"
                                            <?= $form["category"] === $categoryOption ? "selected" : "" ?>
                                        >
                                            <?= e(match ($categoryOption) {
                                                "Solar Panel" => adminProductsText("Solar Panel", "সোলার প্যানেল"),
                                                "Battery" => adminProductsText("Battery", "ব্যাটারি"),
                                                "Inverter" => adminProductsText("Inverter", "ইনভার্টার"),
                                                default => adminProductsText("Other", "অন্যান্য")
                                            }) ?>
                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>

                            <div class="sm-field">

                                <label for="capacity">
                                    <?= e(adminProductsText("Capacity (Watt)", "ধারণক্ষমতা (ওয়াট)")) ?>
                                </label>

                                <input
                                    type="number"
                                    id="capacity"
                                    name="capacity"
                                    min="1"
                                    max="2147483647"
                                    step="1"
                                    value="<?= e($form["capacity"]) ?>"
                                    placeholder="<?= e(adminProductsText("Example: 550", "উদাহরণ: ৫৫০")) ?>"
                                >

                                <span class="sm-help">
                                    <?= e(adminProductsText(
                                        "Leave blank if capacity does not apply.",
                                        "প্রযোজ্য না হলে ফাঁকা রাখুন।"
                                    )) ?>
                                </span>

                            </div>

                            <div class="sm-field">

                                <label for="price">
                                    <?= e(adminProductsText("Price (BDT)", "মূল্য (টাকা)")) ?>
                                    <span class="sm-required">*</span>
                                </label>

                                <input
                                    type="number"
                                    id="price"
                                    name="price"
                                    min="0.01"
                                    max="999999999"
                                    step="0.01"
                                    required
                                    value="<?= e($form["price"]) ?>"
                                    placeholder="<?= e(adminProductsText("Example: 25000.00", "উদাহরণ: ২৫০০০.০০")) ?>"
                                >

                                <span class="sm-help">
                                    <?= e(adminProductsText(
                                        "Enter the selling price in Bangladeshi Taka.",
                                        "বাংলাদেশি টাকায় বিক্রয় মূল্য লিখুন।"
                                    )) ?>
                                </span>

                            </div>

                        </div>

                    </section>

                    <!-- STOCK MANAGEMENT -->

                    <section class="sm-section">

                        <div class="sm-section-heading">

                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="m3 7 9-4 9 4-9 4-9-4Z"/>
                                <path d="M3 7v10l9 4 9-4V7"/>
                                <path d="M12 11v10"/>
                            </svg>

                            <h3>
                                <?= e(adminProductsText("Inventory & Stock Settings", "ইনভেন্টরি ও স্টক সেটিংস")) ?>
                            </h3>

                            <span>02 / 03</span>

                        </div>

                        <div class="sm-stock-panel">

                            <div class="sm-stock-panel-header">

                                <div class="sm-stock-icon">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M3 7h18"/>
                                        <path d="M5 7V4h14v3"/>
                                        <rect x="4" y="7" width="16" height="14" rx="2"/>
                                        <path d="M9 12h6"/>
                                    </svg>
                                </div>

                                <div>
                                    <h4>
                                        <?= e(adminProductsText("Stock Configuration", "স্টক কনফিগারেশন")) ?>
                                    </h4>

                                    <p>
                                        <?= e(adminProductsText(
                                            "Configure available inventory and the quantity that triggers a low-stock warning.",
                                            "পণ্যের মজুত এবং কম স্টকের সতর্কতা সীমা নির্ধারণ করুন।"
                                        )) ?>
                                    </p>
                                </div>

                            </div>

                            <div class="sm-form-grid">

                                <div class="sm-field">

                                    <label for="stock_quantity">
                                        <?= e(adminProductsText("Initial Stock Quantity", "প্রাথমিক স্টকের পরিমাণ")) ?>
                                        <span class="sm-required">*</span>
                                    </label>

                                    <input
                                        type="number"
                                        id="stock_quantity"
                                        name="stock_quantity"
                                        min="0"
                                        max="2147483647"
                                        step="1"
                                        required
                                        value="<?= e($form["stock_quantity"]) ?>"
                                        placeholder="20"
                                    >

                                    <span class="sm-help">
                                        <?= e(adminProductsText(
                                            "Number of units currently available.",
                                            "বর্তমানে কতটি পণ্য মজুত রয়েছে।"
                                        )) ?>
                                    </span>

                                </div>

                                <div class="sm-field">

                                    <label for="low_stock_threshold">
                                        <?= e(adminProductsText("Low Stock Warning Level", "কম স্টকের সতর্কতা সীমা")) ?>
                                        <span class="sm-required">*</span>
                                    </label>

                                    <input
                                        type="number"
                                        id="low_stock_threshold"
                                        name="low_stock_threshold"
                                        min="0"
                                        max="2147483647"
                                        step="1"
                                        required
                                        value="<?= e($form["low_stock_threshold"]) ?>"
                                        placeholder="5"
                                    >

                                    <span class="sm-help">
                                        <?= e(adminProductsText(
                                            "The system flags the product when stock reaches this level or lower.",
                                            "স্টক এই পরিমাণে বা এর নিচে নামলে সিস্টেম সতর্ক করবে।"
                                        )) ?>
                                    </span>

                                </div>

                            </div>

                        </div>

                    </section>

                    <!-- DESCRIPTION AND IMAGE -->

                    <section class="sm-section">

                        <div class="sm-section-heading">

                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/>
                                <path d="M14 2v6h6"/>
                                <path d="M8 13h8"/>
                                <path d="M8 17h8"/>
                            </svg>

                            <h3>
                                <?= e(adminProductsText("Product Description & Media", "পণ্যের বিবরণ ও ছবি")) ?>
                            </h3>

                            <span>03 / 03</span>

                        </div>

                        <div class="sm-form-grid">

                            <div class="sm-field sm-field-full">

                                <label for="description">
                                    <?= e(adminProductsText("Product Description", "পণ্যের বিবরণ")) ?>
                                </label>

                                <textarea
                                    id="description"
                                    name="description"
                                    maxlength="10000"
                                    placeholder="<?= e(adminProductsText(
                                        "Describe the product, its specifications, features and important details...",
                                        "পণ্যের বৈশিষ্ট্য, স্পেসিফিকেশন এবং গুরুত্বপূর্ণ তথ্য লিখুন..."
                                    )) ?>"
                                ><?= e($form["description"]) ?></textarea>

                                <span class="sm-help">
                                    <?= e(adminProductsText(
                                        "Maximum 10,000 characters.",
                                        "সর্বোচ্চ ১০,০০০ অক্ষর।"
                                    )) ?>
                                </span>

                            </div>

                            <div class="sm-field sm-field-full">

                                <label for="image">
                                    <?= e(adminProductsText("Product Image", "পণ্যের ছবি")) ?>
                                </label>

                                <div class="sm-image-upload">

                                    <input
                                        type="file"
                                        id="image"
                                        name="image"
                                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                                    >

                                    <span class="sm-help">
                                        <?= e(adminProductsText(
                                            "Optional. Supported formats: JPG, PNG and WEBP. Maximum size: 5 MB.",
                                            "ঐচ্ছিক। অনুমোদিত ফরম্যাট: JPG, PNG এবং WEBP। সর্বোচ্চ আকার: ৫ এমবি।"
                                        )) ?>
                                    </span>

                                    <img
                                        id="imagePreview"
                                        class="sm-image-preview"
                                        alt="<?= e(adminProductsText("Product image preview", "পণ্যের ছবির প্রিভিউ")) ?>"
                                    >

                                </div>

                            </div>

                        </div>

                    </section>

                    <!-- ACTIONS -->

                    <div class="sm-form-footer">

                        <div class="sm-footer-note">

                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/>
                                <path d="m9 12 2 2 4-4"/>
                            </svg>

                            <?= e(adminProductsText(
                                "Your product information will be securely submitted.",
                                "আপনার পণ্যের তথ্য নিরাপদভাবে জমা দেওয়া হবে।"
                            )) ?>

                        </div>

                        <div class="sm-actions">

                            <a
                                href="<?= e($manageProductsUrl) ?>"
                                class="sm-button sm-button-secondary"
                            >
                                <?= e(adminProductsText("Cancel", "বাতিল")) ?>
                            </a>

                            <button
                                type="submit"
                                class="sm-button sm-button-primary"
                            >

                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 5v14"/>
                                    <path d="M5 12h14"/>
                                </svg>

                                <?= e(adminProductsText("Create Product", "পণ্য তৈরি করুন")) ?>

                            </button>

                        </div>

                    </div>

                </form>

            </div>

        </section>

    </main>

    <footer class="sm-page-footer">
        <?= e(adminProductsText(
            "SolarMan Inventory Management",
            "SolarMan ইনভেন্টরি ব্যবস্থাপনা"
        )) ?>
    </footer>

</div>

<script>

(function () {

    "use strict";

    const imageInput = document.getElementById("image");
    const imagePreview = document.getElementById("imagePreview");

    if (!imageInput || !imagePreview) {
        return;
    }

    let previewUrl = null;

    const allowedTypes = [
        "image/jpeg",
        "image/png",
        "image/webp"
    ];

    const invalidTypeMessage = <?= json_encode(
        adminProductsText(
            "Only JPG, PNG and WEBP images are allowed.",
            "শুধুমাত্র JPG, PNG এবং WEBP ছবি অনুমোদিত।"
        ),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ) ?>;

    const invalidSizeMessage = <?= json_encode(
        adminProductsText(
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

        imagePreview.style.display = "none";
        imagePreview.removeAttribute("src");
    }

    imageInput.addEventListener("change", function () {

        clearPreview();

        const file = this.files && this.files[0];

        if (!file) {
            return;
        }

        if (!allowedTypes.includes(file.type)) {

            alert(invalidTypeMessage);

            this.value = "";
            return;
        }

        if (
            file.size <= 0 ||
            file.size > 5 * 1024 * 1024
        ) {

            alert(invalidSizeMessage);

            this.value = "";
            return;
        }

        previewUrl = URL.createObjectURL(file);

        imagePreview.src = previewUrl;
        imagePreview.style.display = "block";
    });

    window.addEventListener("beforeunload", clearPreview);

})();

</script>

</body>
</html>
