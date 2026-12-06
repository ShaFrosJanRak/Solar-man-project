<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Language helper
// ---------------------------------------------------------

function manageProductsText(string $english, string $bangla): string
{
    if (function_exists("languageText")) {
        return languageText($english, $bangla);
    }

    global $languageMode, $lang;

    return ($languageMode ?? $lang ?? "en") === "bn"
        ? $bangla
        : $english;
}

// ---------------------------------------------------------
// General helpers
// ---------------------------------------------------------

if (!function_exists("e")) {
    function e(mixed $value): string
    {
        return htmlspecialchars(
            (string)$value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            "UTF-8"
        );
    }
}

function manageProductsPostString(string $key): string
{
    $value = $_POST[$key] ?? "";

    return is_string($value) ? trim($value) : "";
}

function manageProductsStockStatus(int $stock, int $threshold): array
{
    if ($stock <= 0) {
        return [
            "label" => manageProductsText("Out of Stock", "স্টক শেষ"),
            "class" => "out"
        ];
    }

    if ($stock <= $threshold) {
        return [
            "label" => manageProductsText("Low Stock", "কম স্টক"),
            "class" => "low"
        ];
    }

    return [
        "label" => manageProductsText("In Stock", "স্টক আছে"),
        "class" => "in"
    ];
}

function manageProductsImageUrl(?string $image): string
{
    $image = trim((string)$image);

    if ($image === "") {
        return "";
    }

    if (
        preg_match('/^https?:\/\//i', $image) ||
        str_starts_with($image, "/")
    ) {
        return $image;
    }

    return "/SolarMan/" . ltrim($image, "/");
}

// ---------------------------------------------------------
// Safe local image deletion
// ---------------------------------------------------------

function manageProductsDeleteLocalImage(?string $image): void
{
    $image = trim((string)$image);

    if ($image === "") {
        return;
    }

    // Only delete simple files stored directly inside uploads/.
    if (!preg_match('/^uploads\/[A-Za-z0-9._-]+$/', $image)) {
        return;
    }

    $uploadDirectory = realpath(__DIR__ . "/../uploads");

    if ($uploadDirectory === false) {
        return;
    }

    $filePath = realpath(__DIR__ . "/../" . $image);

    if ($filePath === false || !is_file($filePath)) {
        return;
    }

    $uploadDirectory = rtrim(
        $uploadDirectory,
        DIRECTORY_SEPARATOR
    ) . DIRECTORY_SEPARATOR;

    if (!str_starts_with($filePath, $uploadDirectory)) {
        return;
    }

    @unlink($filePath);
}

// ---------------------------------------------------------
// Check whether a database table has a column
// ---------------------------------------------------------

function manageProductsTableHasColumn(
    PDO $pdo,
    string $table,
    string $column
): bool {
    $allowedTables = [
        "orders",
        "order_items",
        "product_reviews",
        "cart_items"
    ];

    if (!in_array($table, $allowedTables, true)) {
        return false;
    }

    if ($column !== "product_id") {
        return false;
    }

    $statement = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :table_name
          AND COLUMN_NAME = :column_name
    ");

    $statement->execute([
        ":table_name" => $table,
        ":column_name" => $column
    ]);

    return (int)$statement->fetchColumn() > 0;
}

// ---------------------------------------------------------
// Manual product image upload
// ---------------------------------------------------------

function manageProductsUploadImage(): ?string
{
    if (
        !isset($_FILES["product_image"]) ||
        !is_array($_FILES["product_image"])
    ) {
        return null;
    }

    $file = $_FILES["product_image"];

    if (($file["error"] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if (($file["error"] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException(
            "The image could not be uploaded. Please try again."
        );
    }

    if (
        !isset($file["tmp_name"], $file["size"]) ||
        !is_uploaded_file($file["tmp_name"])
    ) {
        throw new RuntimeException("Invalid image upload.");
    }

    if ((int)$file["size"] > 5 * 1024 * 1024) {
        throw new RuntimeException("Image size must not exceed 5 MB.");
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file["tmp_name"]);

    $allowedTypes = [
        "image/jpeg" => "jpg",
        "image/png" => "png",
        "image/webp" => "webp"
    ];

    if (!isset($allowedTypes[$mime])) {
        throw new RuntimeException(
            "Only JPG, PNG and WEBP images are allowed."
        );
    }

    if (@getimagesize($file["tmp_name"]) === false) {
        throw new RuntimeException("The uploaded file is not a valid image.");
    }

    $uploadDirectory = __DIR__ . "/../uploads/";

    if (
        !is_dir($uploadDirectory) &&
        !mkdir($uploadDirectory, 0755, true) &&
        !is_dir($uploadDirectory)
    ) {
        throw new RuntimeException("Could not create the uploads directory.");
    }

    if (!is_writable($uploadDirectory)) {
        throw new RuntimeException("The uploads directory is not writable.");
    }

    $filename = bin2hex(random_bytes(16))
        . "."
        . $allowedTypes[$mime];

    $destination = $uploadDirectory . $filename;

    if (!move_uploaded_file($file["tmp_name"], $destination)) {
        throw new RuntimeException("Could not save the uploaded image.");
    }

    return "uploads/" . $filename;
}

// ---------------------------------------------------------
// Language and navigation
// ---------------------------------------------------------

$currentLanguage = $_SESSION["lang"] ?? ($lang ?? "en");

if (!in_array($currentLanguage, ["en", "bn"], true)) {
    $currentLanguage = "en";
}

$homeUrl = "/SolarMan/index.php?lang=" . urlencode($currentLanguage);
$dashboardUrl = "/SolarMan/admin/admin.php?lang=" . urlencode($currentLanguage);
$profileUrl = "/SolarMan/admin/admin_profile.php?lang=" . urlencode($currentLanguage);
$logoutUrl = "/SolarMan/logout.php?lang=" . urlencode($currentLanguage);

// ---------------------------------------------------------
// CSRF token
// ---------------------------------------------------------

if (
    empty($_SESSION["product_csrf"]) ||
    !is_string($_SESSION["product_csrf"])
) {
    $_SESSION["product_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["product_csrf"];

// ---------------------------------------------------------
// Form defaults
// ---------------------------------------------------------

$addForm = [
    "name" => "",
    "category" => "Solar Panel",
    "capacity_watt" => "",
    "price" => "",
    "stock_quantity" => "10",
    "low_stock_threshold" => "5",
    "description" => "",
    "status" => "active"
];

$addError = "";
$actionError = "";
$successMessage = "";

// ---------------------------------------------------------
// POST handling
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postedToken = manageProductsPostString("csrf_token");
    $action = manageProductsPostString("action");

    if (
        $postedToken === "" ||
        !hash_equals($csrfToken, $postedToken)
    ) {
        $actionError = manageProductsText(
            "Your session expired. Please refresh the page and try again.",
            "আপনার সেশন শেষ হয়েছে। পৃষ্ঠাটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

    } elseif ($action === "add_product") {

        foreach ($addForm as $key => $value) {
            $addForm[$key] = manageProductsPostString($key);
        }

        $uploadedImage = null;

        try {
            if ($addForm["name"] === "") {
                throw new RuntimeException("Product name is required.");
            }

            if (mb_strlen($addForm["name"]) > 255) {
                throw new RuntimeException(
                    "Product name cannot exceed 255 characters."
                );
            }

            $allowedCategories = [
                "Solar Panel",
                "Battery",
                "Inverter",
                "Other"
            ];

            if (!in_array($addForm["category"], $allowedCategories, true)) {
                throw new RuntimeException("Please select a valid category.");
            }

            $capacity = null;

            if ($addForm["capacity_watt"] !== "") {
                if (!ctype_digit($addForm["capacity_watt"])) {
                    throw new RuntimeException(
                        "Capacity must be a valid non-negative number."
                    );
                }

                $capacity = (int)$addForm["capacity_watt"];
            }

            if (
                $addForm["price"] === "" ||
                !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $addForm["price"]) ||
                (float)$addForm["price"] <= 0
            ) {
                throw new RuntimeException(
                    "Enter a valid product price greater than zero."
                );
            }

            if (!ctype_digit($addForm["stock_quantity"])) {
                throw new RuntimeException(
                    "Stock quantity must be zero or greater."
                );
            }

            if (!ctype_digit($addForm["low_stock_threshold"])) {
                throw new RuntimeException(
                    "Low-stock threshold must be zero or greater."
                );
            }

            if (mb_strlen($addForm["description"]) > 10000) {
                throw new RuntimeException(
                    "Description cannot exceed 10000 characters."
                );
            }

            if (!in_array($addForm["status"], ["active", "inactive"], true)) {
                throw new RuntimeException("Invalid product status.");
            }

            $uploadedImage = manageProductsUploadImage();

            $insert = $pdo->prepare("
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
                ) VALUES (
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

            $insert->execute([
                ":name" => $addForm["name"],
                ":category" => $addForm["category"],
                ":capacity_watt" => $capacity,
                ":price" => $addForm["price"],
                ":description" => $addForm["description"],
                ":image" => $uploadedImage,
                ":status" => $addForm["status"],
                ":stock_quantity" => (int)$addForm["stock_quantity"],
                ":low_stock_threshold" => (int)$addForm["low_stock_threshold"]
            ]);

            $_SESSION["product_csrf"] = bin2hex(random_bytes(32));

            header(
                "Location: /SolarMan/admin/manage_products.php?lang="
                . urlencode($currentLanguage)
                . "&added=1"
            );
            exit;

        } catch (RuntimeException $exception) {
            $addError = $exception->getMessage();

            if ($uploadedImage !== null) {
                manageProductsDeleteLocalImage($uploadedImage);
            }

        } catch (PDOException $exception) {
            error_log(
                "SolarMan product insert error: " . $exception->getMessage()
            );

            if ($uploadedImage !== null) {
                manageProductsDeleteLocalImage($uploadedImage);
            }

            $addError = manageProductsText(
                "Database error. The product could not be added.",
                "ডেটাবেজ সমস্যা হয়েছে। পণ্যটি যোগ করা যায়নি।"
            );

        } catch (Throwable $exception) {
            error_log(
                "SolarMan product add error: " . $exception->getMessage()
            );

            if ($uploadedImage !== null) {
                manageProductsDeleteLocalImage($uploadedImage);
            }

            $addError = manageProductsText(
                "Something went wrong while adding the product.",
                "পণ্য যোগ করার সময় সমস্যা হয়েছে।"
            );
        }

    } elseif ($action === "delete_product") {

        $productId = filter_var(
            $_POST["product_id"] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$productId || $productId < 1) {
            $actionError = manageProductsText(
                "Invalid product selected.",
                "নির্বাচিত পণ্যটি সঠিক নয়।"
            );

        } else {
            $imageToDelete = null;

            try {
                $pdo->beginTransaction();

                $select = $pdo->prepare("
                    SELECT id, name, image
                    FROM products
                    WHERE id = :id
                    FOR UPDATE
                ");

                $select->execute([":id" => $productId]);

                $product = $select->fetch(PDO::FETCH_ASSOC);

                if (!$product) {
                    throw new RuntimeException("Product not found.");
                }

                // Protect order, review and cart history.
                $referenceTables = [
                    "order_items",
                    "orders",
                    "product_reviews",
                    "cart_items"
                ];

                foreach ($referenceTables as $table) {
                    if (!manageProductsTableHasColumn(
                        $pdo,
                        $table,
                        "product_id"
                    )) {
                        continue;
                    }

                    $referenceCheck = $pdo->prepare(
                        "SELECT COUNT(*) FROM `"
                        . $table
                        . "` WHERE product_id = :product_id"
                    );

                    $referenceCheck->execute([
                        ":product_id" => $productId
                    ]);

                    if ((int)$referenceCheck->fetchColumn() > 0) {
                        throw new RuntimeException(
                            "This product is linked to order, review or cart records and cannot be deleted. Deactivate it instead."
                        );
                    }
                }

                $imageToDelete = $product["image"] ?? null;

                $delete = $pdo->prepare("
                    DELETE FROM products
                    WHERE id = :id
                ");

                $delete->execute([":id" => $productId]);

                if ($delete->rowCount() !== 1) {
                    throw new RuntimeException(
                        "The product could not be deleted."
                    );
                }

                $pdo->commit();

                // Delete the local image only after the database deletion.
                manageProductsDeleteLocalImage($imageToDelete);

                $_SESSION["product_csrf"] = bin2hex(random_bytes(32));

                header(
                    "Location: /SolarMan/admin/manage_products.php?lang="
                    . urlencode($currentLanguage)
                    . "&deleted=1"
                );
                exit;

            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "SolarMan product deletion error: "
                    . $exception->getMessage()
                );

                if ($exception instanceof RuntimeException) {
                    $actionError = $exception->getMessage();
                } else {
                    $actionError = manageProductsText(
                        "This product could not be deleted. It may be connected to other records. Deactivate it instead.",
                        "পণ্যটি মুছে ফেলা যায়নি। এটি অন্য রেকর্ডের সাথে যুক্ত থাকতে পারে। পরিবর্তে নিষ্ক্রিয় করুন।"
                    );
                }
            }
        }

    } elseif (in_array($action, ["activate", "deactivate"], true)) {

        $productId = filter_var(
            $_POST["product_id"] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$productId || $productId < 1) {
            $actionError = manageProductsText(
                "Invalid product selected.",
                "নির্বাচিত পণ্যটি সঠিক নয়।"
            );

        } else {
            try {
                $pdo->beginTransaction();

                $select = $pdo->prepare("
                    SELECT id, status
                    FROM products
                    WHERE id = :id
                    FOR UPDATE
                ");

                $select->execute([":id" => $productId]);
                $product = $select->fetch(PDO::FETCH_ASSOC);

                if (!$product) {
                    throw new RuntimeException("Product not found.");
                }

                $newStatus = $action === "activate"
                    ? "active"
                    : "inactive";

                $update = $pdo->prepare("
                    UPDATE products
                    SET status = :status
                    WHERE id = :id
                ");

                $update->execute([
                    ":status" => $newStatus,
                    ":id" => $productId
                ]);

                $pdo->commit();

                $_SESSION["product_csrf"] = bin2hex(random_bytes(32));

                $queryParameters = $_GET;
                $queryParameters["lang"] = $currentLanguage;
                $queryParameters["updated"] = 1;

                header(
                    "Location: /SolarMan/admin/manage_products.php?"
                    . http_build_query($queryParameters)
                );
                exit;

            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    "SolarMan product status error: " . $exception->getMessage()
                );

                $actionError = $exception instanceof RuntimeException
                    ? $exception->getMessage()
                    : manageProductsText(
                        "Could not update product status.",
                        "পণ্যের অবস্থা পরিবর্তন করা যায়নি।"
                    );
            }
        }

    } else {
        $actionError = manageProductsText(
            "Invalid request.",
            "অনুরোধটি সঠিক নয়।"
        );
    }

    $csrfToken = $_SESSION["product_csrf"];
}

// ---------------------------------------------------------
// Success messages
// ---------------------------------------------------------

if (isset($_GET["added"])) {
    $successMessage = manageProductsText(
        "Product added successfully.",
        "পণ্য সফলভাবে যোগ করা হয়েছে।"
    );

} elseif (isset($_GET["updated"])) {
    $successMessage = manageProductsText(
        "Product status updated successfully.",
        "পণ্যের অবস্থা সফলভাবে পরিবর্তন করা হয়েছে।"
    );

} elseif (isset($_GET["deleted"])) {
    $successMessage = manageProductsText(
        "Product deleted successfully.",
        "পণ্য সফলভাবে মুছে ফেলা হয়েছে।"
    );
}

// ---------------------------------------------------------
// Filters
// ---------------------------------------------------------

$searchValue = $_GET["search"] ?? "";
$categoryValue = $_GET["category"] ?? "";
$stockValue = $_GET["stock"] ?? "";
$statusValue = $_GET["status"] ?? "";

$search = is_string($searchValue) ? trim($searchValue) : "";
$categoryFilter = is_string($categoryValue) ? trim($categoryValue) : "";
$stockFilter = is_string($stockValue) ? trim($stockValue) : "";
$statusFilter = is_string($statusValue) ? trim($statusValue) : "";

$allowedStockFilters = [
    "",
    "in_stock",
    "low_stock",
    "out_of_stock"
];

$allowedStatusFilters = [
    "",
    "active",
    "inactive"
];

if (!in_array($stockFilter, $allowedStockFilters, true)) {
    $stockFilter = "";
}

if (!in_array($statusFilter, $allowedStatusFilters, true)) {
    $statusFilter = "";
}

// ---------------------------------------------------------
// Category list
// ---------------------------------------------------------

$categoryQuery = $pdo->query("
    SELECT DISTINCT category
    FROM products
    WHERE category IS NOT NULL
      AND category <> ''
    ORDER BY category ASC
");

$categories = $categoryQuery->fetchAll(PDO::FETCH_COLUMN);

// ---------------------------------------------------------
// Summary statistics
// ---------------------------------------------------------

$summaryQuery = $pdo->query("
    SELECT
        COUNT(*) AS total_products,
        COALESCE(SUM(stock_quantity), 0) AS total_stock,
        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_products,
        SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive_products,
        SUM(
            CASE
                WHEN status = 'active'
                 AND stock_quantity > 0
                 AND stock_quantity <= low_stock_threshold
                THEN 1 ELSE 0
            END
        ) AS low_stock_products,
        SUM(
            CASE
                WHEN status = 'active'
                 AND stock_quantity <= 0
                THEN 1 ELSE 0
            END
        ) AS out_of_stock_products
    FROM products
");

$summary = $summaryQuery->fetch(PDO::FETCH_ASSOC) ?: [];

// ---------------------------------------------------------
// Product query
// ---------------------------------------------------------

$where = [];
$params = [];

if ($search !== "") {
    $where[] = "(name LIKE :search OR description LIKE :search)";
    $params[":search"] = "%" . $search . "%";
}

if ($categoryFilter !== "") {
    $where[] = "category = :category";
    $params[":category"] = $categoryFilter;
}

if ($statusFilter !== "") {
    $where[] = "status = :status";
    $params[":status"] = $statusFilter;
}

if ($stockFilter === "in_stock") {
    $where[] = "stock_quantity > low_stock_threshold";
} elseif ($stockFilter === "low_stock") {
    $where[] = "stock_quantity > 0 AND stock_quantity <= low_stock_threshold";
} elseif ($stockFilter === "out_of_stock") {
    $where[] = "stock_quantity <= 0";
}

$sql = "
    SELECT
        id,
        name,
        category,
        capacity_watt,
        price,
        description,
        image,
        status,
        stock_quantity,
        low_stock_threshold
    FROM products
";

if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}

$sql .= " ORDER BY id DESC";

$productStatement = $pdo->prepare($sql);
$productStatement->execute($params);

$products = $productStatement->fetchAll(PDO::FETCH_ASSOC);

// ---------------------------------------------------------
// Filter URL
// ---------------------------------------------------------

$filterParameters = [
    "lang" => $currentLanguage
];

if ($search !== "") {
    $filterParameters["search"] = $search;
}

if ($categoryFilter !== "") {
    $filterParameters["category"] = $categoryFilter;
}

if ($stockFilter !== "") {
    $filterParameters["stock"] = $stockFilter;
}

if ($statusFilter !== "") {
    $filterParameters["status"] = $statusFilter;
}

$filterAction = "/SolarMan/admin/manage_products.php?"
    . http_build_query($filterParameters);

$clearFiltersUrl = "/SolarMan/admin/manage_products.php?lang="
    . urlencode($currentLanguage);

?>
<!DOCTYPE html>
<html lang="<?= e($currentLanguage) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(manageProductsText("Manage Products", "পণ্য পরিচালনা")) ?>
        | SolarMan
    </title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f3f6f4;
            color: #26352c;
        }

        a {
            text-decoration: none;
        }

        .header {
            background: #fff;
            border-bottom: 1px solid #dce6df;
            padding: 12px 4%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            flex-wrap: wrap;
        }

        .logo img {
            width: 210px;
            max-width: 100%;
            height: auto;
            object-fit: contain;
        }

        .navigation {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 18px;
        }

        .navigation a {
            color: #176b43;
            font-weight: 600;
            font-size: 14px;
        }

        .navigation a:hover {
            color: #267447;
        }

        .container {
            width: 94%;
            max-width: 1450px;
            margin: 28px auto;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }

        h1 {
            margin: 0;
            color: #176b43;
            font-size: 27px;
        }

        h2 {
            color: #176b43;
            font-size: 20px;
            margin: 0 0 18px;
        }

        .subheading {
            color: #718078;
            margin-top: 7px;
            font-size: 14px;
        }

        .button {
            display: inline-block;
            border: 0;
            border-radius: 7px;
            padding: 11px 17px;
            background: #176b43;
            color: #fff;
            font-weight: 600;
            cursor: pointer;
            font-size: 14px;
        }

        .button:hover {
            background: #267447;
        }

        .button.secondary {
            background: #e8efea;
            color: #176b43;
        }

        .button.secondary:hover {
            background: #dce8df;
        }

        .cards {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 22px;
        }

        .summary-card {
            background: #fff;
            border: 1px solid #e0e9e3;
            border-radius: 10px;
            padding: 19px;
            box-shadow: 0 2px 8px rgba(20, 50, 30, .04);
        }

        .summary-card .label {
            color: #748078;
            font-size: 13px;
            margin-bottom: 9px;
        }

        .summary-card .number {
            font-size: 27px;
            color: #176b43;
            font-weight: 700;
        }

        .panel {
            background: #fff;
            border: 1px solid #e0e9e3;
            border-radius: 10px;
            padding: 22px;
            margin-bottom: 22px;
            box-shadow: 0 2px 8px rgba(20, 50, 30, .04);
        }

        .message {
            padding: 13px 16px;
            border-radius: 7px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        .message.success {
            background: #e6f5eb;
            color: #176b43;
            border: 1px solid #b9dfc5;
        }

        .message.error {
            background: #fff0f0;
            color: #a52b2b;
            border: 1px solid #efc4c4;
        }

        .add-form {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            font-size: 14px;
            font-weight: 600;
            color: #35483b;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #ccd9d0;
            border-radius: 7px;
            background: #fff;
            font-family: inherit;
            font-size: 14px;
            color: #26352c;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: none;
            border-color: #176b43;
            box-shadow: 0 0 0 2px rgba(23, 107, 67, .1);
        }

        textarea {
            min-height: 100px;
            resize: vertical;
        }

        .help {
            color: #7a867e;
            font-size: 12px;
            line-height: 1.6;
        }

        .image-preview {
            display: none;
            width: 130px;
            height: 110px;
            object-fit: contain;
            border: 1px solid #dce6df;
            border-radius: 7px;
            padding: 5px;
            margin-top: 8px;
        }

        .form-actions {
            grid-column: 1 / -1;
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 5px;
        }

        .filters {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr 1fr auto auto;
            gap: 10px;
            align-items: end;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 1100px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 13px 11px;
            text-align: left;
            border-bottom: 1px solid #e8eee9;
            vertical-align: middle;
            font-size: 13px;
        }

        th {
            background: #f1f6f2;
            color: #405348;
            font-weight: 700;
            white-space: nowrap;
        }

        tbody tr:hover {
            background: #fafcfb;
        }

        .product-image {
            width: 58px;
            height: 58px;
            object-fit: contain;
            border: 1px solid #e1e8e3;
            border-radius: 6px;
            background: #fff;
            padding: 3px;
        }

        .no-image {
            width: 58px;
            height: 58px;
            border-radius: 6px;
            background: #edf2ee;
            color: #839087;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 10px;
            text-align: center;
        }

        .badge {
            display: inline-block;
            border-radius: 20px;
            padding: 5px 9px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .badge.in {
            background: #e3f4e8;
            color: #176b43;
        }

        .badge.low {
            background: #fff3d9;
            color: #986400;
        }

        .badge.out {
            background: #fde8e8;
            color: #ae3030;
        }

        .badge.active {
            background: #e3f4e8;
            color: #176b43;
        }

        .badge.inactive {
            background: #edf0ee;
            color: #69766d;
        }

        .action-form {
            display: inline-block;
            margin: 2px;
        }

        .small-button {
            border: 0;
            border-radius: 5px;
            padding: 7px 10px;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            background: #176b43;
            color: #fff;
        }

        .small-button.deactivate {
            background: #b83232;
        }

        .small-button.delete {
            background: #8f2020;
        }

        .small-button:hover {
            opacity: .88;
        }

        .edit-link {
            color: #176b43;
            font-weight: 700;
        }

        .edit-link:hover {
            text-decoration: underline;
        }

        .empty-state {
            padding: 35px 15px;
            text-align: center;
            color: #7a867e;
        }

        .overview {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
        }

        .overview-item {
            background: #f5f8f5;
            border-radius: 7px;
            padding: 14px;
        }

        .overview-item span {
            display: block;
            color: #718078;
            font-size: 12px;
            margin-bottom: 6px;
        }

        .overview-item strong {
            color: #176b43;
            font-size: 20px;
        }

        footer {
            text-align: center;
            padding: 25px 12px;
            color: #849087;
            font-size: 12px;
        }

        @media (max-width: 950px) {
            .cards,
            .overview {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .filters {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .header {
                justify-content: center;
            }

            .navigation {
                justify-content: center;
                gap: 12px;
            }

            .container {
                width: 95%;
                margin-top: 20px;
            }

            h1 {
                font-size: 22px;
            }

            .cards,
            .overview,
            .add-form,
            .filters {
                grid-template-columns: 1fr;
            }

            .form-group.full,
            .form-actions {
                grid-column: auto;
            }

            .panel {
                padding: 15px;
            }
        }
    </style>

</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>


<main class="container">


    <?php if ($successMessage !== ""): ?>
        <div class="message success">
            <?= e($successMessage) ?>
        </div>
    <?php endif; ?>

    <?php if ($actionError !== ""): ?>
        <div class="message error">
            <?= e($actionError) ?>
        </div>
    <?php endif; ?>

    <!-- Inventory overview -->

    <section class="panel">

        <h2>
            <?= e(manageProductsText("Inventory Overview", "ইনভেন্টরি সারসংক্ষেপ")) ?>
        </h2>

        <div class="overview">

            <div class="overview-item">
                <span><?= e(manageProductsText("Total Products", "মোট পণ্য")) ?></span>
                <strong><?= number_format((int)($summary["total_products"] ?? 0)) ?></strong>
            </div>

            <div class="overview-item">
                <span><?= e(manageProductsText("Active Products", "সক্রিয় পণ্য")) ?></span>
                <strong><?= number_format((int)($summary["active_products"] ?? 0)) ?></strong>
            </div>

            <div class="overview-item">
                <span><?= e(manageProductsText("Inactive Products", "নিষ্ক্রিয় পণ্য")) ?></span>
                <strong><?= number_format((int)($summary["inactive_products"] ?? 0)) ?></strong>
            </div>

            <div class="overview-item">
                <span><?= e(manageProductsText("Total Stock Units", "মোট স্টক ইউনিট")) ?></span>
                <strong><?= number_format((int)($summary["total_stock"] ?? 0)) ?></strong>
            </div>

        </div>
    </section>

    <!-- Product filters -->

    <section class="panel">

        <h2>
            <?= e(manageProductsText(
                "Search and Filter Products",
                "পণ্য খুঁজুন ও ফিল্টার করুন"
            )) ?>
        </h2>

        <form method="GET" action="/SolarMan/admin/manage_products.php">
            <input type="hidden" name="lang" value="<?= e($currentLanguage) ?>">

            <div class="filters">

                <div class="form-group">
                    <label for="search">
                        <?= e(manageProductsText("Search", "অনুসন্ধান")) ?>
                    </label>

                    <input
                        type="search"
                        id="search"
                        name="search"
                        value="<?= e($search) ?>"
                        placeholder="<?= e(manageProductsText(
                            "Search product name...",
                            "পণ্যের নাম লিখুন..."
                        )) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="filter_category">
                        <?= e(manageProductsText("Category", "ক্যাটাগরি")) ?>
                    </label>

                    <select id="filter_category" name="category">
                        <option value="">
                            <?= e(manageProductsText("All Categories", "সব ক্যাটাগরি")) ?>
                        </option>

                        <?php foreach ($categories as $category): ?>
                            <option
                                value="<?= e($category) ?>"
                                <?= $categoryFilter === $category ? "selected" : "" ?>
                            >
                                <?= e($category) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="stock">
                        <?= e(manageProductsText("Stock Status", "স্টকের অবস্থা")) ?>
                    </label>

                    <select id="stock" name="stock">
                        <option value="">
                            <?= e(manageProductsText("All Stock", "সব স্টক")) ?>
                        </option>

                        <option value="in_stock" <?= $stockFilter === "in_stock" ? "selected" : "" ?>>
                            <?= e(manageProductsText("In Stock", "স্টক আছে")) ?>
                        </option>

                        <option value="low_stock" <?= $stockFilter === "low_stock" ? "selected" : "" ?>>
                            <?= e(manageProductsText("Low Stock", "কম স্টক")) ?>
                        </option>

                        <option value="out_of_stock" <?= $stockFilter === "out_of_stock" ? "selected" : "" ?>>
                            <?= e(manageProductsText("Out of Stock", "স্টক শেষ")) ?>
                        </option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="status_filter">
                        <?= e(manageProductsText("Product Status", "পণ্যের অবস্থা")) ?>
                    </label>

                    <select id="status_filter" name="status">
                        <option value="">
                            <?= e(manageProductsText("All Status", "সব অবস্থা")) ?>
                        </option>

                        <option value="active" <?= $statusFilter === "active" ? "selected" : "" ?>>
                            <?= e(manageProductsText("Active", "সক্রিয়")) ?>
                        </option>

                        <option value="inactive" <?= $statusFilter === "inactive" ? "selected" : "" ?>>
                            <?= e(manageProductsText("Inactive", "নিষ্ক্রিয়")) ?>
                        </option>
                    </select>
                </div>

                <button type="submit" class="button">
                    <?= e(manageProductsText("Apply Filters", "ফিল্টার করুন")) ?>
                </button>

                <a href="<?= e($clearFiltersUrl) ?>" class="button secondary">
                    <?= e(manageProductsText("Clear", "মুছুন")) ?>
                </a>

            </div>
        </form>
    </section>

    <!-- Product table -->

    <section class="panel">

        <h2>
            <?= e(manageProductsText("All Products", "সকল পণ্য")) ?>
            (<?= number_format(count($products)) ?>)
        </h2>

        <div class="table-wrapper">

            <?php if (!$products): ?>

                <div class="empty-state">
                    <?= e(manageProductsText(
                        "No products found. Add a product using the form above.",
                        "কোনো পণ্য পাওয়া যায়নি। উপরের ফর্ম ব্যবহার করে পণ্য যোগ করুন।"
                    )) ?>
                </div>

            <?php else: ?>

                <table>
                    <thead>
                        <tr>
                            <th><?= e(manageProductsText("Image", "ছবি")) ?></th>
                            <th><?= e(manageProductsText("Product", "পণ্য")) ?></th>
                            <th><?= e(manageProductsText("Category", "ক্যাটাগরি")) ?></th>
                            <th><?= e(manageProductsText("Capacity", "ক্ষমতা")) ?></th>
                            <th><?= e(manageProductsText("Price", "মূল্য")) ?></th>
                            <th><?= e(manageProductsText("Stock", "স্টক")) ?></th>
                            <th><?= e(manageProductsText("Stock Status", "স্টকের অবস্থা")) ?></th>
                            <th><?= e(manageProductsText("Status", "অবস্থা")) ?></th>
                            <th><?= e(manageProductsText("Actions", "কার্যক্রম")) ?></th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($products as $product): ?>

                            <?php
                            $stockStatus = manageProductsStockStatus(
                                (int)$product["stock_quantity"],
                                (int)$product["low_stock_threshold"]
                            );

                            $imageUrl = manageProductsImageUrl(
                                $product["image"] ?? ""
                            );

                            $isActive = $product["status"] === "active";

                            $confirmationMessage = $isActive
                                ? manageProductsText(
                                    "Are you sure you want to deactivate this product?",
                                    "আপনি কি এই পণ্যটি নিষ্ক্রিয় করতে চান?"
                                )
                                : manageProductsText(
                                    "Are you sure you want to activate this product?",
                                    "আপনি কি এই পণ্যটি সক্রিয় করতে চান?"
                                );

                            $deleteConfirmation = manageProductsText(
                                "Are you sure you want to permanently delete this product? This action cannot be undone. Products linked to orders or reviews cannot be deleted.",
                                "আপনি কি এই পণ্যটি স্থায়ীভাবে মুছে ফেলতে চান? এই কাজটি ফিরিয়ে আনা যাবে না। অর্ডার বা রিভিউর সাথে যুক্ত পণ্য মুছে ফেলা যাবে না।"
                            );
                            ?>

                            <tr>

                                <td>
                                    <?php if ($imageUrl !== ""): ?>
                                        <img
                                            class="product-image"
                                            src="<?= e($imageUrl) ?>"
                                            alt="<?= e($product["name"]) ?>"
                                            loading="lazy"
                                        >
                                    <?php else: ?>
                                        <div class="no-image">
                                            <?= e(manageProductsText("No Image", "ছবি নেই")) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <strong><?= e($product["name"]) ?></strong>
                                    <div class="help">
                                        ID: <?= (int)$product["id"] ?>
                                    </div>
                                </td>

                                <td><?= e($product["category"]) ?></td>

                                <td>
                                    <?= $product["capacity_watt"] !== null
                                        ? number_format((int)$product["capacity_watt"]) . " W"
                                        : "—" ?>
                                </td>

                                <td>
                                    ৳<?= number_format((float)$product["price"], 2) ?>
                                </td>

                                <td>
                                    <?= number_format((int)$product["stock_quantity"]) ?>
                                </td>

                                <td>
                                    <span class="badge <?= e($stockStatus["class"]) ?>">
                                        <?= e($stockStatus["label"]) ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="badge <?= $isActive ? "active" : "inactive" ?>">
                                        <?= e(
                                            $isActive
                                                ? manageProductsText("Active", "সক্রিয়")
                                                : manageProductsText("Inactive", "নিষ্ক্রিয়")
                                        ) ?>
                                    </span>
                                </td>

                                <td>
                                    <a
                                        class="edit-link"
                                        href="/SolarMan/admin/edit_product.php?id=<?= (int)$product["id"] ?>&amp;lang=<?= e($currentLanguage) ?>"
                                    >
                                        <?= e(manageProductsText("Edit", "সম্পাদনা")) ?>
                                    </a>

                                    <form
                                        class="action-form"
                                        method="POST"
                                        action="<?= e($filterAction) ?>"
                                        onsubmit="return confirm(<?= e(json_encode(
                                            $confirmationMessage,
                                            JSON_HEX_TAG |
                                            JSON_HEX_APOS |
                                            JSON_HEX_QUOT |
                                            JSON_HEX_AMP
                                        )) ?>);"
                                    >
                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($csrfToken) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="product_id"
                                            value="<?= (int)$product["id"] ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="<?= $isActive ? "deactivate" : "activate" ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="small-button <?= $isActive ? "deactivate" : "" ?>"
                                        >
                                            <?= e(
                                                $isActive
                                                    ? manageProductsText("Deactivate", "নিষ্ক্রিয়")
                                                    : manageProductsText("Activate", "সক্রিয়")
                                            ) ?>
                                        </button>
                                    </form>

                                    <form
                                        class="action-form"
                                        method="POST"
                                        action="<?= e($filterAction) ?>"
                                        onsubmit="return confirm(<?= e(json_encode(
                                            $deleteConfirmation,
                                            JSON_HEX_TAG |
                                            JSON_HEX_APOS |
                                            JSON_HEX_QUOT |
                                            JSON_HEX_AMP
                                        )) ?>);"
                                    >
                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($csrfToken) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="product_id"
                                            value="<?= (int)$product["id"] ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="delete_product"
                                        >

                                        <button
                                            type="submit"
                                            class="small-button delete"
                                        >
                                            <?= e(manageProductsText("Delete", "মুছে ফেলুন")) ?>
                                        </button>
                                    </form>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>
                </table>

            <?php endif; ?>

        </div>
    </section>

</main>

<footer>
    &copy; <?= date("Y") ?> SolarMan.
    <?= e(manageProductsText("All rights reserved.", "সর্বস্বত্ব সংরক্ষিত।")) ?>
</footer>

<script>
document.addEventListener("DOMContentLoaded", function () {
    const imageInput = document.getElementById("product_image");
    const preview = document.getElementById("imagePreview");

    if (imageInput && preview) {
        imageInput.addEventListener("change", function () {
            const file = this.files && this.files[0];

            if (!file) {
                preview.src = "";
                preview.style.display = "none";
                return;
            }

            const allowedTypes = [
                "image/jpeg",
                "image/png",
                "image/webp"
            ];

            if (!allowedTypes.includes(file.type)) {
                alert("Please select a JPG, PNG or WEBP image.");
                this.value = "";
                preview.src = "";
                preview.style.display = "none";
                return;
            }

            if (file.size > 5 * 1024 * 1024) {
                alert("Image size must not exceed 5 MB.");
                this.value = "";
                preview.src = "";
                preview.style.display = "none";
                return;
            }

            const reader = new FileReader();

            reader.onload = function (event) {
                preview.src = event.target.result;
                preview.style.display = "block";
            };

            reader.readAsDataURL(file);
        });
    }
});
</script>

</body>
</html>
