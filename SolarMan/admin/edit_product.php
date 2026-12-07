<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Navigation
// ---------------------------------------------------------

$adminDashboard = "/SolarMan/admin/admin.php";
$manageProductsUrl = "/SolarMan/admin/manage_products.php";
$profileUrl = "/SolarMan/admin/admin_profile.php";
$homeUrl = "/SolarMan/index.php";
$logoutUrl = "/SolarMan/logout.php";

$adminDashboard .= "?lang=" . rawurlencode($lang);
$manageProductsUrl .= "?lang=" . rawurlencode($lang);
$profileUrl .= "?lang=" . rawurlencode($lang);
$homeUrl .= "?lang=" . rawurlencode($lang);
$logoutUrl .= "?lang=" . rawurlencode($lang);

// Preserve product ID and selected language in the form URL.
$formAction = "/SolarMan/admin/edit_product.php?" . http_build_query([
    "id" => (int)($_GET["id"] ?? 0),
    "lang" => $lang
]);

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["product_csrf"]) ||
    !is_string($_SESSION["product_csrf"])
) {
    $_SESSION["product_csrf"] = bin2hex(random_bytes(32));
}

$error = "";

// ---------------------------------------------------------
// Helpers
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

function getImageUrl($image): string
{
    $image = trim((string)($image ?? ""));

    if ($image === "") {
        return "";
    }

    // Allow external HTTP/HTTPS image URLs.
    if (filter_var($image, FILTER_VALIDATE_URL)) {
        $scheme = strtolower(
            (string)parse_url($image, PHP_URL_SCHEME)
        );

        if (in_array($scheme, ["http", "https"], true)) {
            return $image;
        }
    }

    // Allow only filenames inside uploads.
    if (preg_match('#^uploads/[a-zA-Z0-9._-]+$#', $image)) {
        return "/SolarMan/" . $image;
    }

    return "";
}

function deleteUploadedImage($image): void
{
    $image = (string)($image ?? "");

    // Never delete external URLs or arbitrary paths.
    if (!preg_match('#^uploads/[a-zA-Z0-9._-]+$#', $image)) {
        return;
    }

    $uploadsDir = realpath(__DIR__ . "/../uploads");

    if ($uploadsDir === false) {
        return;
    }

    $filePath = realpath(__DIR__ . "/../" . $image);

    if (
        $filePath !== false &&
        dirname($filePath) === $uploadsDir &&
        is_file($filePath)
    ) {
        if (!@unlink($filePath)) {
            error_log(
                "SolarMan: Unable to delete product image: " .
                $filePath
            );
        }
    }
}

function cleanupNewUpload(?string $filePath): void
{
    if (
        $filePath !== null &&
        is_file($filePath)
    ) {
        if (!@unlink($filePath)) {
            error_log(
                "SolarMan: Unable to clean up uploaded image: " .
                $filePath
            );
        }
    }
}

// ---------------------------------------------------------
// Validate product ID
// ---------------------------------------------------------

$id = filter_var(
    $_GET["id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if ($id === false || $id === null) {
    header("Location: " . $manageProductsUrl);
    exit;
}

$id = (int)$id;

// ---------------------------------------------------------
// Allowed values
// ---------------------------------------------------------

$categories = [
    "Solar Panel",
    "Battery",
    "Inverter",
    "Other"
];

$allowedStatuses = [
    "active",
    "inactive"
];

// ---------------------------------------------------------
// Fetch product
// ---------------------------------------------------------

try {
    $stmt = $pdo->prepare("
        SELECT *
        FROM products
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->execute([$id]);

    $product = $stmt->fetch(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log(
        "SolarMan Edit Product Fetch Error: " .
        $exception->getMessage()
    );

    http_response_code(500);
    exit(e(languageText(
        "Unable to load product information.",
        "পণ্যের তথ্য লোড করা সম্ভব হয়নি।"
    )));
}

if (!$product) {
    header("Location: " . $manageProductsUrl);
    exit;
}

// ---------------------------------------------------------
// Preserve existing category if it is not in the list
// ---------------------------------------------------------

$currentCategory = (string)($product["category"] ?? "");

if (
    $currentCategory !== "" &&
    !in_array($currentCategory, $categories, true)
) {
    $categories[] = $currentCategory;
}

// ---------------------------------------------------------
// Initial form values
// ---------------------------------------------------------

$form = [
    "name" => (string)($product["name"] ?? ""),
    "category" => $currentCategory,
    "capacity_watt" => (string)($product["capacity_watt"] ?? ""),
    "price" => (string)($product["price"] ?? ""),
    "stock_quantity" => (string)($product["stock_quantity"] ?? 0),
    "low_stock_threshold" => (string)($product["low_stock_threshold"] ?? 0),
    "description" => (string)($product["description"] ?? ""),
    "status" => (string)($product["status"] ?? "active")
];

// ---------------------------------------------------------
// Update product
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["product_csrf"], $token)
    ) {
        $error = languageText(
            "Invalid request. Please refresh the page and try again.",
            "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পৃষ্ঠাটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

    } else {

        // Collect submitted values.
        foreach ($form as $key => $value) {
            if (
                isset($_POST[$key]) &&
                is_string($_POST[$key])
            ) {
                $form[$key] = trim($_POST[$key]);
            }
        }

        $name = $form["name"];
        $category = $form["category"];
        $capacityInput = $form["capacity_watt"];
        $priceInput = $form["price"];
        $stockInput = $form["stock_quantity"];
        $thresholdInput = $form["low_stock_threshold"];
        $description = $form["description"];
        $status = $form["status"];

        // -------------------------------------------------
        // Validate numeric values
        // -------------------------------------------------

        $capacity = null;

        if ($capacityInput !== "") {
            $capacity = filter_var(
                $capacityInput,
                FILTER_VALIDATE_INT,
                ["options" => ["min_range" => 0]]
            );
        }

        $price = null;

        if (
            $priceInput !== "" &&
            preg_match('/^\d+(?:\.\d{1,2})?$/', $priceInput)
        ) {
            $price = (float)$priceInput;
        }

        $stockQuantity = filter_var(
            $stockInput,
            FILTER_VALIDATE_INT,
            ["options" => ["min_range" => 0]]
        );

        $lowStockThreshold = filter_var(
            $thresholdInput,
            FILTER_VALIDATE_INT,
            ["options" => ["min_range" => 0]]
        );

        // -------------------------------------------------
        // Validate fields
        // -------------------------------------------------

        if ($name === "") {
            $error = languageText(
                "Product name is required.",
                "পণ্যের নাম আবশ্যক।"
            );

        } elseif (mb_strlen($name, "UTF-8") > 255) {
            $error = languageText(
                "Product name cannot exceed 255 characters.",
                "পণ্যের নাম ২৫৫ অক্ষরের বেশি হতে পারবে না।"
            );

        } elseif (!in_array($category, $categories, true)) {
            $error = languageText(
                "Please select a valid product category.",
                "অনুগ্রহ করে একটি সঠিক পণ্যের ক্যাটাগরি নির্বাচন করুন।"
            );

        } elseif (
            $capacityInput !== "" &&
            $capacity === false
        ) {
            $error = languageText(
                "Capacity must be a valid non-negative whole number.",
                "ক্যাপাসিটি অবশ্যই শূন্য বা তার বেশি একটি পূর্ণসংখ্যা হতে হবে।"
            );

        } elseif (
            $price === null ||
            !is_finite($price) ||
            $price <= 0
        ) {
            $error = languageText(
                "Please enter a valid price with up to two decimal places.",
                "অনুগ্রহ করে সর্বোচ্চ দুই দশমিক ঘরসহ একটি সঠিক মূল্য লিখুন।"
            );

        } elseif ($stockQuantity === false) {
            $error = languageText(
                "Stock quantity must be a valid non-negative whole number.",
                "স্টকের পরিমাণ অবশ্যই শূন্য বা তার বেশি একটি পূর্ণসংখ্যা হতে হবে।"
            );

        } elseif ($lowStockThreshold === false) {
            $error = languageText(
                "Low-stock threshold must be a valid non-negative whole number.",
                "কম স্টকের সতর্কতা সীমা অবশ্যই শূন্য বা তার বেশি একটি পূর্ণসংখ্যা হতে হবে।"
            );

        } elseif (!in_array($status, $allowedStatuses, true)) {
            $error = languageText(
                "Invalid product status.",
                "পণ্যের স্ট্যাটাস সঠিক নয়।"
            );

        } elseif (mb_strlen($description, "UTF-8") > 10000) {
            $error = languageText(
                "Description cannot exceed 10,000 characters.",
                "বিবরণ ১০,০০০ অক্ষরের বেশি হতে পারবে না।"
            );
        }

        // -------------------------------------------------
        // Image upload
        // -------------------------------------------------

        $replacementImagePath = null;
        $uploadedFilePath = null;

        if ($error === "") {

            if (
                isset($_FILES["image"]) &&
                is_array($_FILES["image"])
            ) {
                $fileError = $_FILES["image"]["error"]
                    ?? UPLOAD_ERR_NO_FILE;

                if ($fileError !== UPLOAD_ERR_NO_FILE) {

                    if ($fileError !== UPLOAD_ERR_OK) {
                        $error = languageText(
                            "Image upload failed. Please try again.",
                            "ছবি আপলোড করা যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
                        );

                    } elseif (
                        !isset($_FILES["image"]["tmp_name"]) ||
                        !is_string($_FILES["image"]["tmp_name"]) ||
                        !is_uploaded_file($_FILES["image"]["tmp_name"])
                    ) {
                        $error = languageText(
                            "Invalid uploaded image.",
                            "আপলোড করা ছবিটি সঠিক নয়।"
                        );

                    } elseif (
                        (int)($_FILES["image"]["size"] ?? 0) >
                        5 * 1024 * 1024
                    ) {
                        $error = languageText(
                            "Image size must not exceed 5 MB.",
                            "ছবির আকার ৫ MB-এর বেশি হতে পারবে না।"
                        );

                    } else {

                        $tmpFile = $_FILES["image"]["tmp_name"];

                        $allowedMimeTypes = [
                            "image/jpeg" => "jpg",
                            "image/png" => "png",
                            "image/webp" => "webp"
                        ];

                        $finfo = new finfo(FILEINFO_MIME_TYPE);
                        $mimeType = $finfo->file($tmpFile);
                        $imageInfo = @getimagesize($tmpFile);

                        if (
                            !isset($allowedMimeTypes[$mimeType]) ||
                            $imageInfo === false ||
                            ($imageInfo["mime"] ?? "") !== $mimeType
                        ) {
                            $error = languageText(
                                "Only valid JPG, PNG and WEBP images are allowed.",
                                "শুধুমাত্র সঠিক JPG, PNG এবং WEBP ছবি আপলোড করা যাবে।"
                            );

                        } else {

                            $uploadsDir = __DIR__ . "/../uploads/";

                            if (!is_dir($uploadsDir)) {
                                $error = languageText(
                                    "Uploads folder does not exist.",
                                    "আপলোড ফোল্ডারটি পাওয়া যায়নি।"
                                );

                            } elseif (!is_writable($uploadsDir)) {
                                $error = languageText(
                                    "Uploads folder is not writable.",
                                    "আপলোড ফোল্ডারে ফাইল সংরক্ষণ করা যাচ্ছে না।"
                                );

                            } else {

                                try {
                                    $extension = $allowedMimeTypes[$mimeType];

                                    $fileName = bin2hex(random_bytes(16))
                                        . "." . $extension;

                                    $destination = $uploadsDir . $fileName;

                                    if (
                                        move_uploaded_file(
                                            $tmpFile,
                                            $destination
                                        )
                                    ) {
                                        $replacementImagePath =
                                            "uploads/" . $fileName;

                                        $uploadedFilePath = $destination;

                                    } else {
                                        $error = languageText(
                                            "Could not save the uploaded image.",
                                            "আপলোড করা ছবিটি সংরক্ষণ করা যায়নি।"
                                        );
                                    }

                                } catch (Throwable $exception) {

                                    error_log(
                                        "SolarMan Image Upload Error: " .
                                        $exception->getMessage()
                                    );

                                    $error = languageText(
                                        "Unable to process the uploaded image.",
                                        "আপলোড করা ছবিটি প্রক্রিয়া করা সম্ভব হয়নি।"
                                    );
                                }
                            }
                        }
                    }
                }
            }
        }

        // -------------------------------------------------
        // Database update
        // -------------------------------------------------

        if ($error === "") {

            $databaseUpdated = false;
            $commitAttempted = false;
            $oldImagePath = "";

            try {
                $pdo->beginTransaction();

                // Lock the latest product row.
                $lockStmt = $pdo->prepare("
                    SELECT id, image
                    FROM products
                    WHERE id = ?
                    FOR UPDATE
                ");

                $lockStmt->execute([$id]);

                $currentProduct = $lockStmt->fetch(PDO::FETCH_ASSOC);

                if (!$currentProduct) {
                    throw new RuntimeException(
                        "Product no longer exists."
                    );
                }

                $oldImagePath = (string)(
                    $currentProduct["image"] ?? ""
                );

                // If no replacement was uploaded, preserve the
                // latest image value from the locked database row.
                $imageToSave = $replacementImagePath !== null
                    ? $replacementImagePath
                    : $oldImagePath;

                $update = $pdo->prepare("
                    UPDATE products
                    SET
                        name = ?,
                        category = ?,
                        capacity_watt = ?,
                        price = ?,
                        stock_quantity = ?,
                        low_stock_threshold = ?,
                        description = ?,
                        image = ?,
                        status = ?
                    WHERE id = ?
                ");

                $update->execute([
                    $name,
                    $category,
                    $capacity,
                    $price,
                    $stockQuantity,
                    $lowStockThreshold,
                    $description,
                    $imageToSave,
                    $status,
                    $id
                ]);

                // Mark that commit is being attempted.
                // If commit outcome is uncertain, preserve the new
                // image rather than risk deleting a referenced file.
                $commitAttempted = true;

                $pdo->commit();

                $databaseUpdated = true;

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    try {
                        $pdo->rollBack();
                    } catch (Throwable $rollbackException) {
                        error_log(
                            "SolarMan Product Rollback Error: " .
                            $rollbackException->getMessage()
                        );
                    }
                }

                // Before commit is attempted, the new file cannot
                // be referenced by a committed update from this request.
                if (!$commitAttempted) {
                    cleanupNewUpload($uploadedFilePath);
                }

                error_log(
                    "SolarMan Product Update Error: " .
                    $exception->getMessage()
                );

                $error = languageText(
                    "Unable to update the product. Please try again.",
                    "পণ্য আপডেট করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );
            }

            // -------------------------------------------------
            // Post-commit actions
            // -------------------------------------------------

            if ($databaseUpdated) {

                // Delete the previous image only after the new
                // database value has been committed successfully.
                if (
                    $replacementImagePath !== null &&
                    $oldImagePath !== $replacementImagePath
                ) {
                    deleteUploadedImage($oldImagePath);
                }

                // Rotate CSRF token.
                $_SESSION["product_csrf"] = bin2hex(random_bytes(32));

                // Redirect after successful update.
                header(
                    "Location: " .
                    $manageProductsUrl .
                    "&updated=1"
                );
                exit;
            }
        }
    }
}

// ---------------------------------------------------------
// Current image
// ---------------------------------------------------------

$currentImageUrl = getImageUrl(
    $product["image"] ?? ""
);

// ---------------------------------------------------------
// Category translations
// ---------------------------------------------------------

$categoryLabels = [
    "Solar Panel" => languageText("Solar Panel", "সোলার প্যানেল"),
    "Battery" => languageText("Battery", "ব্যাটারি"),
    "Inverter" => languageText("Inverter", "ইনভার্টার"),
    "Other" => languageText("Other", "অন্যান্য")
];

$confirmImageSize = languageText(
    "Image size must not exceed 5 MB.",
    "ছবির আকার ৫ MB-এর বেশি হতে পারবে না।"
);

$confirmImageType = languageText(
    "Only JPG, PNG and WEBP images are allowed.",
    "শুধুমাত্র JPG, PNG এবং WEBP ছবি আপলোড করা যাবে।"
);

?>
<!DOCTYPE html>
<html lang="<?= e($lang === "en" ? "en" : "bn") ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e(languageText("Edit Product", "পণ্য সম্পাদনা")) ?> | SolarMan</title>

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

        /* Standard Admin Dashboard Header */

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

        /* Standard Sliding Language Switcher */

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

        /* Page Content */

        h1 {
            color: #176b43;
            text-align: center;
            margin: 25px 0;
        }

        .form-box {
            max-width: 700px;
            margin: 0 auto 25px;
            background: white;
            padding: 25px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        label {
            display: block;
            margin-top: 17px;
            font-weight: bold;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 12px;
            margin-top: 7px;
            border: 1px solid #ccc;
            border-radius: 7px;
            font-size: 15px;
            font-family: Arial, sans-serif;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: 2px solid #d2eadb;
            border-color: #176b43;
        }

        textarea {
            resize: vertical;
        }

        .update-btn {
            width: 100%;
            margin-top: 25px;
            padding: 13px;
            background: #176b43;
            color: white;
            border: none;
            border-radius: 7px;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
        }

        .update-btn:hover {
            background: #267447;
        }

        .notice {
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 15px;
            text-align: center;
            line-height: 1.5;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
        }

        .current-image,
        .new-image-preview {
            margin-top: 10px;
            padding: 12px;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            background: #f8fafc;
        }

        .current-image img,
        .new-image-preview img {
            display: block;
            width: 150px;
            height: 150px;
            object-fit: contain;
            border: 1px solid #ddd;
            border-radius: 6px;
            padding: 5px;
            background: white;
        }

        .help-text {
            font-size: 13px;
            color: #64748b;
            margin-top: 6px;
            line-height: 1.5;
        }

        .stock-section {
            margin-top: 22px;
            padding: 18px;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-radius: 8px;
        }

        .stock-section h3 {
            margin: 0 0 8px;
            color: #176b43;
        }

        .stock-section label {
            margin-top: 15px;
        }

        .new-image-preview {
            display: none;
            margin-top: 15px;
            border-color: #bbf7d0;
            background: #f0fdf4;
        }

        .new-image-preview p {
            font-weight: bold;
            color: #176b43;
        }

        .current-image p {
            margin-bottom: 0;
        }

        .back {
            display: block;
            max-width: 700px;
            margin: 0 auto;
            color: #176b43;
            text-decoration: none;
            font-weight: bold;
        }

        .back:hover {
            color: #267447;
            text-decoration: underline;
        }

        /* Responsive */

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

            .form-box {
                padding: 20px;
            }
        }
    </style>

</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>




    <div class="form-box">

        <?php if ($error !== ""): ?>
            <div class="notice error" role="alert">
                <?= e($error) ?>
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
                value="<?= e($_SESSION["product_csrf"]) ?>"
            >

            <label for="name">
                <?= e(languageText("Product Name", "পণ্যের নাম")) ?>
            </label>

            <input
                type="text"
                id="name"
                name="name"
                maxlength="255"
                value="<?= e($form["name"]) ?>"
                required
            >

            <label for="category">
                <?= e(languageText("Category", "ক্যাটাগরি")) ?>
            </label>

            <select
                id="category"
                name="category"
                required
            >

                <?php foreach ($categories as $categoryOption): ?>
                    <option
                        value="<?= e($categoryOption) ?>"
                        <?= $form["category"] === $categoryOption ? "selected" : "" ?>
                    >
                        <?= e(
                            $categoryLabels[$categoryOption]
                            ?? $categoryOption
                        ) ?>
                    </option>
                <?php endforeach; ?>

            </select>

            <label for="capacity_watt">
                <?= e(languageText("Capacity (Watt)", "ক্ষমতা (ওয়াট)")) ?>
            </label>

            <input
                type="number"
                id="capacity_watt"
                name="capacity_watt"
                min="0"
                step="1"
                value="<?= e($form["capacity_watt"]) ?>"
            >

            <label for="price">
                <?= e(languageText("Price (BDT)", "মূল্য (টাকা)")) ?>
            </label>

            <input
                type="number"
                id="price"
                name="price"
                min="0.01"
                step="0.01"
                value="<?= e($form["price"]) ?>"
                required
            >

            <div class="stock-section">

                <h3>
                    <?= e(languageText(
                        "Product Stock Management",
                        "পণ্যের স্টক ব্যবস্থাপনা"
                    )) ?>
                </h3>

                <p class="help-text">
                    <?= e(languageText(
                        "Update the available quantity of this product.",
                        "এই পণ্যের বর্তমানে উপলব্ধ পরিমাণ আপডেট করুন।"
                    )) ?>
                </p>

                <label for="stock_quantity">
                    <?= e(languageText(
                        "Available Stock Quantity",
                        "বর্তমানে উপলব্ধ স্টকের পরিমাণ"
                    )) ?>
                </label>

                <input
                    type="number"
                    id="stock_quantity"
                    name="stock_quantity"
                    min="0"
                    step="1"
                    value="<?= e($form["stock_quantity"]) ?>"
                    required
                >

                <p class="help-text">
                    <?= e(languageText(
                        "Enter the number of units currently available.",
                        "বর্তমানে কতটি পণ্য উপলব্ধ আছে তা লিখুন।"
                    )) ?>
                </p>

                <label for="low_stock_threshold">
                    <?= e(languageText(
                        "Low Stock Alert Threshold",
                        "কম স্টকের সতর্কতা সীমা"
                    )) ?>
                </label>

                <input
                    type="number"
                    id="low_stock_threshold"
                    name="low_stock_threshold"
                    min="0"
                    step="1"
                    value="<?= e($form["low_stock_threshold"]) ?>"
                    required
                >

                <p class="help-text">
                    <?= e(languageText(
                        "A low-stock warning appears when the available quantity reaches this threshold or below.",
                        "পণ্যের পরিমাণ এই সীমায় বা এর নিচে নেমে গেলে কম স্টকের সতর্কতা দেখানো হবে।"
                    )) ?>
                </p>

            </div>

            <label for="description">
                <?= e(languageText("Description", "বিবরণ")) ?>
            </label>

            <textarea
                id="description"
                name="description"
                rows="4"
                maxlength="10000"
            ><?= e($form["description"]) ?></textarea>

            <label for="status">
                <?= e(languageText("Product Status", "পণ্যের অবস্থা")) ?>
            </label>

            <select
                id="status"
                name="status"
                required
            >

                <option
                    value="active"
                    <?= $form["status"] === "active" ? "selected" : "" ?>
                >
                    <?= e(languageText("Active", "সক্রিয়")) ?>
                </option>

                <option
                    value="inactive"
                    <?= $form["status"] === "inactive" ? "selected" : "" ?>
                >
                    <?= e(languageText("Inactive", "নিষ্ক্রিয়")) ?>
                </option>

            </select>

            <label>
                <?= e(languageText(
                    "Current Product Image",
                    "বর্তমান পণ্যের ছবি"
                )) ?>
            </label>

            <div class="current-image">

                <?php if ($currentImageUrl !== ""): ?>

                    <img
                        src="<?= e($currentImageUrl) ?>"
                        alt="<?= e(languageText(
                            "Current Product Image",
                            "বর্তমান পণ্যের ছবি"
                        )) ?>"
                        onerror="this.style.display='none'; this.nextElementSibling.style.display='block';"
                    >

                    <p
                        class="help-text"
                        style="display:none;"
                    >
                        <?= e(languageText(
                            "Current image is unavailable.",
                            "বর্তমান ছবিটি পাওয়া যাচ্ছে না।"
                        )) ?>
                    </p>

                <?php else: ?>

                    <p class="help-text">
                        <?= e(languageText(
                            "No valid image available.",
                            "কোনো সঠিক ছবি পাওয়া যায়নি।"
                        )) ?>
                    </p>

                <?php endif; ?>

            </div>

            <label for="imageInput">
                <?= e(languageText(
                    "Upload New Product Image",
                    "নতুন পণ্যের ছবি আপলোড করুন"
                )) ?>
            </label>

            <input
                type="file"
                id="imageInput"
                name="image"
                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
            >

            <p class="help-text">
                <?= e(languageText(
                    "JPG, PNG or WEBP. Maximum file size: 5 MB. Leave empty to keep the current image.",
                    "JPG, PNG অথবা WEBP। সর্বোচ্চ ফাইলের আকার: ৫ MB। বর্তমান ছবি রাখতে চাইলে খালি রাখুন।"
                )) ?>
            </p>

            <div
                class="new-image-preview"
                id="newImageContainer"
            >

                <p>
                    <?= e(languageText(
                        "New Image Preview:",
                        "নতুন ছবির প্রিভিউ:"
                    )) ?>
                </p>

                <img
                    id="newImagePreview"
                    src=""
                    alt="<?= e(languageText(
                        "New Product Image Preview",
                        "নতুন পণ্যের ছবির প্রিভিউ"
                    )) ?>"
                >

            </div>

            <button
                type="submit"
                class="update-btn"
            >
                <?= e(languageText("Update Product", "পণ্য আপডেট করুন")) ?>
            </button>

        </form>

    </div>

    <a class="back" href="<?= e($manageProductsUrl) ?>">
        &larr;
        <?= e(languageText(
            "Back to Product Inventory",
            "পণ্যের তালিকায় ফিরে যান"
        )) ?>
    </a>

</div>

<script>
const imageInput = document.getElementById("imageInput");
const preview = document.getElementById("newImagePreview");
const previewContainer = document.getElementById("newImageContainer");

const imageSizeError = <?= json_encode(
    $confirmImageSize,
    JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP
) ?>;

const imageTypeError = <?= json_encode(
    $confirmImageType,
    JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP
) ?>;

let previewUrl = null;

imageInput.addEventListener("change", function () {

    const file = this.files[0];

    if (previewUrl !== null) {
        URL.revokeObjectURL(previewUrl);
        previewUrl = null;
    }

    previewContainer.style.display = "none";

    if (!file) {
        preview.src = "";
        return;
    }

    if (file.size > 5 * 1024 * 1024) {
        alert(imageSizeError);
        this.value = "";
        return;
    }

    const allowedTypes = [
        "image/jpeg",
        "image/png",
        "image/webp"
    ];

    if (!allowedTypes.includes(file.type)) {
        alert(imageTypeError);
        this.value = "";
        return;
    }

    previewUrl = URL.createObjectURL(file);
    preview.src = previewUrl;
    previewContainer.style.display = "block";
});

window.addEventListener("beforeunload", function () {

    if (previewUrl !== null) {
        URL.revokeObjectURL(previewUrl);
    }

});
</script>

</body>
</html>