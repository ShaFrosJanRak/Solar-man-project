<?php
declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

if (function_exists("requireActiveAccount")) {
    requireActiveAccount();
}

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// LANGUAGE HELPERS
// ---------------------------------------------------------

if (!function_exists("adminProfileText")) {
    function adminProfileText(string $english, string $bangla): string
    {
        return languageText($english, $bangla);
    }
}

if (!function_exists("adminProfileLength")) {
    function adminProfileLength(string $value): int
    {
        if (function_exists("mb_strlen")) {
            return mb_strlen($value, "UTF-8");
        }

        $length = preg_match_all('/./us', $value);

        return $length === false ? strlen($value) : $length;
    }
}

if (!function_exists("e")) {
    function e($value): string
    {
        return htmlspecialchars(
            (string)($value === null ? "" : $value),
            ENT_QUOTES | ENT_SUBSTITUTE,
            "UTF-8"
        );
    }
}

// ---------------------------------------------------------
// URLS AND UPLOAD PATHS
// ---------------------------------------------------------

$profileUrl = "/SolarMan/admin/admin_profile.php?lang=" . rawurlencode($lang);
$adminDashboard = "/SolarMan/admin/admin.php?lang=" . rawurlencode($lang);

$uploadDirectory = dirname(__DIR__) . "/uploads/profile_pictures/";
$uploadRelativeDirectory = "uploads/profile_pictures/";

// ---------------------------------------------------------
// CURRENT ADMIN
// ---------------------------------------------------------

$adminId = filter_var(
    isset($_SESSION["user_id"]) ? $_SESSION["user_id"] : null,
    FILTER_VALIDATE_INT,
    array("options" => array("min_range" => 1))
);

if ($adminId === false || $adminId === null) {
    http_response_code(401);
    exit(e(adminProfileText(
        "Invalid administrator session.",
        "অ্যাডমিন সেশন সঠিক নয়।"
    )));
}

$adminId = (int)$adminId;

// ---------------------------------------------------------
// CSRF TOKEN
// ---------------------------------------------------------

if (
    !isset($_SESSION["admin_profile_csrf"]) ||
    !is_string($_SESSION["admin_profile_csrf"]) ||
    strlen($_SESSION["admin_profile_csrf"]) !== 64
) {
    $_SESSION["admin_profile_csrf"] = bin2hex(random_bytes(32));
}

// ---------------------------------------------------------
// FLASH MESSAGES
// ---------------------------------------------------------

$message = "";
$error = "";

if (
    isset($_SESSION["admin_profile_flash"]) &&
    is_array($_SESSION["admin_profile_flash"])
) {
    $flash = $_SESSION["admin_profile_flash"];

    $message = isset($flash["message"]) && is_string($flash["message"])
        ? $flash["message"]
        : "";

    $error = isset($flash["error"]) && is_string($flash["error"])
        ? $flash["error"]
        : "";

    unset($_SESSION["admin_profile_flash"]);
}

// ---------------------------------------------------------
// FETCH ADMIN PROFILE
// ---------------------------------------------------------

try {
    $stmt = $pdo->prepare("
        SELECT
            id,
            full_name,
            email,
            role,
            status,
            created_at,
            phone,
            address,
            bio,
            profile_picture
        FROM users
        WHERE id = ?
          AND role = 'admin'
        LIMIT 1
    ");

    $stmt->execute(array($adminId));

    $adminData = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$adminData) {
        http_response_code(404);
        exit(e(adminProfileText(
            "Admin account not found.",
            "অ্যাডমিন অ্যাকাউন্ট খুঁজে পাওয়া যায়নি।"
        )));
    }

    $admin = array(
        "id" => (int)$adminData["id"],
        "full_name" => (string)$adminData["full_name"],
        "email" => (string)$adminData["email"],
        "role" => (string)$adminData["role"],
        "status" => (string)$adminData["status"],
        "created_at" => $adminData["created_at"],
        "phone" => (string)($adminData["phone"] ?? ""),
        "address" => (string)($adminData["address"] ?? ""),
        "bio" => (string)($adminData["bio"] ?? ""),
        "profile_picture" => (string)($adminData["profile_picture"] ?? "")
    );

} catch (Throwable $exception) {
    error_log("[SolarMan Admin Profile Fetch] " . $exception->getMessage());

    http_response_code(500);
    exit(e(adminProfileText(
        "Unable to load your profile. Please try again later.",
        "আপনার প্রোফাইল লোড করা সম্ভব হয়নি। পরে আবার চেষ্টা করুন।"
    )));
}

// ---------------------------------------------------------
// SAFE PROFILE IMAGE URL
// ---------------------------------------------------------

function adminProfilePictureUrl(string $picture): string
{
    if (
        preg_match(
            '/^uploads\/profile_pictures\/[a-f0-9]{32}\.(jpg|png|webp)$/',
            $picture
        )
    ) {
        return "/SolarMan/" . $picture;
    }

    return "";
}

// ---------------------------------------------------------
// SAFE PROFILE IMAGE DELETION
// ---------------------------------------------------------

function adminDeleteProfilePicture(string $relativePath): void
{
    if (
        !preg_match(
            '/^uploads\/profile_pictures\/[a-f0-9]{32}\.(jpg|png|webp)$/',
            $relativePath
        )
    ) {
        return;
    }

    $baseDirectory = realpath(dirname(__DIR__) . "/uploads/profile_pictures");

    if ($baseDirectory === false) {
        return;
    }

    $filePath = realpath(dirname(__DIR__) . "/" . $relativePath);

    if (
        $filePath !== false &&
        strpos($filePath, $baseDirectory . DIRECTORY_SEPARATOR) === 0 &&
        is_file($filePath)
    ) {
        @unlink($filePath);
    }
}

// ---------------------------------------------------------
// HANDLE FORM SUBMISSIONS
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = isset($_POST["admin_profile_csrf"])
        ? $_POST["admin_profile_csrf"]
        : null;

    $formAction = isset($_POST["form_action"])
        ? $_POST["form_action"]
        : null;

    if (!is_string($token) || !is_string($formAction)) {

        $error = adminProfileText(
            "Invalid form information.",
            "ফর্মের তথ্য সঠিক নয়।"
        );

    } elseif (!hash_equals($_SESSION["admin_profile_csrf"], $token)) {

        $error = adminProfileText(
            "Invalid request. Please refresh the page and try again.",
            "অনুরোধটি সঠিক নয়। পৃষ্ঠাটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

    } elseif (!in_array($formAction, array("profile", "password"), true)) {

        $error = adminProfileText(
            "Invalid form submission.",
            "ফর্ম জমা দেওয়ার অনুরোধটি সঠিক নয়।"
        );

    } elseif ($formAction === "profile") {

        $fullName = isset($_POST["full_name"]) && is_string($_POST["full_name"])
            ? trim($_POST["full_name"])
            : null;

        $email = isset($_POST["email"]) && is_string($_POST["email"])
            ? trim($_POST["email"])
            : null;

        $phone = isset($_POST["phone"]) && is_string($_POST["phone"])
            ? trim($_POST["phone"])
            : "";

        $address = isset($_POST["address"]) && is_string($_POST["address"])
            ? trim($_POST["address"])
            : "";

        $bio = isset($_POST["bio"]) && is_string($_POST["bio"])
            ? trim($_POST["bio"])
            : "";

        $newPicturePath = "";
        $oldPicturePath = $admin["profile_picture"];

        if ($fullName === null || $email === null) {

            $error = adminProfileText(
                "Invalid profile information.",
                "প্রোফাইলের তথ্য সঠিক নয়।"
            );

        } elseif (
            array_key_exists("current_password", $_POST) ||
            array_key_exists("new_password", $_POST) ||
            array_key_exists("confirm_password", $_POST)
        ) {

            $error = adminProfileText(
                "Invalid profile form submission.",
                "প্রোফাইল ফর্ম জমা দেওয়ার অনুরোধটি সঠিক নয়।"
            );

        } elseif (
            $fullName === "" ||
            adminProfileLength($fullName) < 2 ||
            adminProfileLength($fullName) > 150
        ) {

            $error = adminProfileText(
                "Full name must contain between 2 and 150 characters.",
                "পূর্ণ নাম ২ থেকে ১৫০ অক্ষরের মধ্যে হতে হবে।"
            );

        } elseif (
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            strlen($email) > 255
        ) {

            $error = adminProfileText(
                "Please enter a valid email address.",
                "অনুগ্রহ করে সঠিক ইমেইল ঠিকানা লিখুন।"
            );

        } elseif (strlen($phone) > 30) {

            $error = adminProfileText(
                "Phone number cannot exceed 30 characters.",
                "ফোন নম্বর ৩০ অক্ষরের বেশি হতে পারবে না।"
            );

        } elseif (
            adminProfileLength($address) > 2000 ||
            adminProfileLength($bio) > 1000
        ) {

            $error = adminProfileText(
                "Address or bio is too long.",
                "ঠিকানা অথবা পরিচিতির লেখা অনেক বড়।"
            );

        } else {

            // -------------------------------------------------
            // PROFILE PICTURE UPLOAD
            // -------------------------------------------------

            $uploadIsValid = true;

            if (isset($_FILES["profile_picture"])) {

                $file = $_FILES["profile_picture"];

                if (
                    !is_array($file) ||
                    !isset($file["error"]) ||
                    !isset($file["tmp_name"]) ||
                    !isset($file["size"])
                ) {
                    $error = adminProfileText(
                        "Invalid image upload.",
                        "ছবি আপলোডের তথ্য সঠিক নয়।"
                    );

                    $uploadIsValid = false;

                } elseif ((int)$file["error"] !== UPLOAD_ERR_NO_FILE) {

                    if ((int)$file["error"] !== UPLOAD_ERR_OK) {

                        $error = adminProfileText(
                            "The image could not be uploaded. Please try again.",
                            "ছবি আপলোড করা যায়নি। আবার চেষ্টা করুন।"
                        );

                        $uploadIsValid = false;

                    } elseif ((int)$file["size"] > 5 * 1024 * 1024) {

                        $error = adminProfileText(
                            "Profile picture must not exceed 5 MB.",
                            "প্রোফাইল ছবি ৫ এমবির বেশি হতে পারবে না।"
                        );

                        $uploadIsValid = false;

                    } elseif (!is_uploaded_file($file["tmp_name"])) {

                        $error = adminProfileText(
                            "Invalid uploaded image.",
                            "আপলোড করা ছবিটি সঠিক নয়।"
                        );

                        $uploadIsValid = false;

                    } else {

                        $imageInfo = @getimagesize($file["tmp_name"]);
                        $mimeType = "";

                        if (function_exists("finfo_open")) {
                            $fileInfo = finfo_open(FILEINFO_MIME_TYPE);

                            if ($fileInfo) {
                                $mimeType = (string)finfo_file(
                                    $fileInfo,
                                    $file["tmp_name"]
                                );

                                finfo_close($fileInfo);
                            }
                        }

                        $allowedImages = array(
                            "image/jpeg" => array("jpg", IMAGETYPE_JPEG),
                            "image/png" => array("png", IMAGETYPE_PNG),
                            "image/webp" => array("webp", IMAGETYPE_WEBP)
                        );

                        if (
                            !$imageInfo ||
                            !isset($imageInfo[2]) ||
                            !isset($allowedImages[$mimeType]) ||
                            $imageInfo[2] !== $allowedImages[$mimeType][1]
                        ) {

                            $error = adminProfileText(
                                "Only valid JPG, PNG and WEBP images are allowed.",
                                "শুধুমাত্র সঠিক JPG, PNG এবং WEBP ছবি ব্যবহার করুন।"
                            );

                            $uploadIsValid = false;

                        } else {

                            if (
                                !is_dir($uploadDirectory) &&
                                !@mkdir($uploadDirectory, 0755, true)
                            ) {
                                $error = adminProfileText(
                                    "Unable to create the profile-picture upload folder.",
                                    "প্রোফাইল ছবি আপলোডের ফোল্ডার তৈরি করা যায়নি।"
                                );

                                $uploadIsValid = false;
                            }

                            if (
                                $uploadIsValid &&
                                !is_writable($uploadDirectory)
                            ) {
                                $error = adminProfileText(
                                    "The profile-picture folder is not writable.",
                                    "প্রোফাইল ছবির ফোল্ডারে ফাইল সংরক্ষণ করা যাচ্ছে না।"
                                );

                                $uploadIsValid = false;
                            }

                            if ($uploadIsValid) {

                                $extension = $allowedImages[$mimeType][0];

                                $randomFileName = bin2hex(random_bytes(16))
                                    . "." . $extension;

                                $destination = $uploadDirectory . $randomFileName;

                                if (move_uploaded_file($file["tmp_name"], $destination)) {
                                    $newPicturePath = $uploadRelativeDirectory . $randomFileName;
                                } else {
                                    $error = adminProfileText(
                                        "Unable to save your profile picture.",
                                        "আপনার প্রোফাইল ছবি সংরক্ষণ করা যায়নি।"
                                    );

                                    $uploadIsValid = false;
                                }
                            }
                        }
                    }
                }
            }

            // -------------------------------------------------
            // SAVE PROFILE
            // -------------------------------------------------

            if ($uploadIsValid && $error === "") {

                $pictureToSave = $newPicturePath !== ""
                    ? $newPicturePath
                    : $oldPicturePath;

                try {

                    $pdo->beginTransaction();

                    $lock = $pdo->prepare("
                        SELECT id
                        FROM users
                        WHERE id = ?
                          AND role = 'admin'
                        LIMIT 1
                        FOR UPDATE
                    ");

                    $lock->execute(array($adminId));

                    if (!$lock->fetch(PDO::FETCH_ASSOC)) {
                        throw new RuntimeException("ADMIN_NOT_FOUND");
                    }

                    $emailCheck = $pdo->prepare("
                        SELECT id
                        FROM users
                        WHERE email = ?
                          AND id != ?
                        LIMIT 1
                    ");

                    $emailCheck->execute(array($email, $adminId));

                    if ($emailCheck->fetch(PDO::FETCH_ASSOC)) {
                        throw new RuntimeException("EMAIL_EXISTS");
                    }

                    $update = $pdo->prepare("
                        UPDATE users
                        SET
                            full_name = ?,
                            email = ?,
                            phone = ?,
                            address = ?,
                            bio = ?,
                            profile_picture = ?
                        WHERE id = ?
                          AND role = 'admin'
                    ");

                    $update->execute(array(
                        $fullName,
                        $email,
                        $phone !== "" ? $phone : null,
                        $address !== "" ? $address : null,
                        $bio !== "" ? $bio : null,
                        $pictureToSave !== "" ? $pictureToSave : null,
                        $adminId
                    ));

                    $pdo->commit();

                    $_SESSION["full_name"] = $fullName;
                    $_SESSION["email"] = $email;
                    $_SESSION["profile_picture"] = $pictureToSave;

                    if (
                        $newPicturePath !== "" &&
                        $oldPicturePath !== "" &&
                        $oldPicturePath !== $newPicturePath
                    ) {
                        adminDeleteProfilePicture($oldPicturePath);
                    }

                    $_SESSION["admin_profile_csrf"] = bin2hex(random_bytes(32));

                    $_SESSION["admin_profile_flash"] = array(
                        "message" => adminProfileText(
                            "Your profile has been updated successfully.",
                            "আপনার প্রোফাইল সফলভাবে আপডেট করা হয়েছে।"
                        )
                    );

                    header("Location: " . $profileUrl, true, 303);
                    exit;

                } catch (PDOException $exception) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    if ($newPicturePath !== "") {
                        adminDeleteProfilePicture($newPicturePath);
                    }

                    error_log("[SolarMan Admin Profile Update] " . $exception->getMessage());

                    $error = $exception->getCode() === "23000"
                        ? adminProfileText(
                            "This email address is already registered.",
                            "এই ইমেইল ঠিকানাটি ইতোমধ্যে নিবন্ধিত।"
                        )
                        : adminProfileText(
                            "Unable to update your profile. Please try again.",
                            "প্রোফাইল আপডেট করা যায়নি। আবার চেষ্টা করুন।"
                        );

                } catch (RuntimeException $exception) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    if ($newPicturePath !== "") {
                        adminDeleteProfilePicture($newPicturePath);
                    }

                    if ($exception->getMessage() === "EMAIL_EXISTS") {
                        $error = adminProfileText(
                            "This email address is already registered.",
                            "এই ইমেইল ঠিকানাটি ইতোমধ্যে নিবন্ধিত।"
                        );
                    } else {
                        $error = adminProfileText(
                            "Admin account not found.",
                            "অ্যাডমিন অ্যাকাউন্ট খুঁজে পাওয়া যায়নি।"
                        );
                    }

                } catch (Throwable $exception) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    if ($newPicturePath !== "") {
                        adminDeleteProfilePicture($newPicturePath);
                    }

                    error_log("[SolarMan Admin Profile Unexpected] " . $exception->getMessage());

                    $error = adminProfileText(
                        "Something went wrong. Please try again.",
                        "কোনো সমস্যা হয়েছে। আবার চেষ্টা করুন।"
                    );
                }
            }

            if ($error !== "") {
                $admin["full_name"] = $fullName;
                $admin["email"] = $email;
                $admin["phone"] = $phone;
                $admin["address"] = $address;
                $admin["bio"] = $bio;
            }
        }

    } elseif ($formAction === "password") {

        // -------------------------------------------------
        // PASSWORD UPDATE
        // -------------------------------------------------

        $currentPassword = isset($_POST["current_password"]) && is_string($_POST["current_password"])
            ? $_POST["current_password"]
            : null;

        $newPassword = isset($_POST["new_password"]) && is_string($_POST["new_password"])
            ? $_POST["new_password"]
            : null;

        $confirmPassword = isset($_POST["confirm_password"]) && is_string($_POST["confirm_password"])
            ? $_POST["confirm_password"]
            : null;

        if (
            $currentPassword === null ||
            $newPassword === null ||
            $confirmPassword === null
        ) {
            $error = adminProfileText(
                "Invalid password information.",
                "পাসওয়ার্ডের তথ্য সঠিক নয়।"
            );

        } elseif (
            array_key_exists("full_name", $_POST) ||
            array_key_exists("email", $_POST) ||
            array_key_exists("phone", $_POST) ||
            array_key_exists("address", $_POST) ||
            array_key_exists("bio", $_POST)
        ) {
            $error = adminProfileText(
                "Invalid password form submission.",
                "পাসওয়ার্ড ফর্ম জমা দেওয়ার অনুরোধটি সঠিক নয়।"
            );

        } elseif (
            $currentPassword === "" ||
            $newPassword === "" ||
            $confirmPassword === ""
        ) {
            $error = adminProfileText(
                "Complete all password fields.",
                "পাসওয়ার্ডের সবগুলো ঘর পূরণ করুন।"
            );

        } elseif (
            strlen($currentPassword) > 4096 ||
            strlen($newPassword) > 72 ||
            strlen($confirmPassword) > 72
        ) {
            $error = adminProfileText(
                "Password is too long.",
                "পাসওয়ার্ডটি অনেক বড়।"
            );

        } elseif (strlen($newPassword) < 8) {
            $error = adminProfileText(
                "New password must contain at least 8 characters.",
                "নতুন পাসওয়ার্ডে কমপক্ষে ৮টি অক্ষর থাকতে হবে।"
            );

        } elseif ($newPassword !== $confirmPassword) {
            $error = adminProfileText(
                "New password and confirmation do not match.",
                "নতুন পাসওয়ার্ড এবং নিশ্চিতকরণ পাসওয়ার্ড মিলছে না।"
            );

        } else {

            try {

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    SELECT id, password
                    FROM users
                    WHERE id = ?
                      AND role = 'admin'
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute(array($adminId));

                $currentAdmin = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$currentAdmin) {
                    throw new RuntimeException("ADMIN_NOT_FOUND");
                }

                if (!password_verify($currentPassword, $currentAdmin["password"])) {
                    throw new RuntimeException("CURRENT_PASSWORD_INCORRECT");
                }

                if (password_verify($newPassword, $currentAdmin["password"])) {
                    throw new RuntimeException("PASSWORD_UNCHANGED");
                }

                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

                if ($hashedPassword === false) {
                    throw new RuntimeException("PASSWORD_HASH_FAILED");
                }

                $update = $pdo->prepare("
                    UPDATE users
                    SET password = ?
                    WHERE id = ?
                      AND role = 'admin'
                ");

                $update->execute(array($hashedPassword, $adminId));

                $deleteTokens = $pdo->prepare("
                    DELETE FROM user_remember_tokens
                    WHERE user_id = ?
                ");

                $deleteTokens->execute(array($adminId));

                $pdo->commit();

                $_SESSION["admin_profile_csrf"] = bin2hex(random_bytes(32));

                if (!session_regenerate_id(true)) {
                    error_log("[SolarMan] Admin session regeneration failed.");
                }

                $secureCookie = (
                    !empty($_SERVER["HTTPS"]) &&
                    $_SERVER["HTTPS"] !== "off"
                );

                setcookie(
                    "solarman_remember",
                    "",
                    time() - 3600,
                    "/SolarMan/",
                    "",
                    $secureCookie,
                    true
                );

                unset($_COOKIE["solarman_remember"]);

                $_SESSION["admin_profile_flash"] = array(
                    "message" => adminProfileText(
                        "Password updated successfully.",
                        "পাসওয়ার্ড সফলভাবে আপডেট করা হয়েছে।"
                    )
                );

                header("Location: " . $profileUrl, true, 303);
                exit;

            } catch (PDOException $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log("[SolarMan Admin Password Database] " . $exception->getMessage());

                $error = adminProfileText(
                    "Unable to update your password. Please try again.",
                    "পাসওয়ার্ড আপডেট করা যায়নি। আবার চেষ্টা করুন।"
                );

            } catch (RuntimeException $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $passwordErrors = array(
                    "ADMIN_NOT_FOUND" => array(
                        "Admin account not found.",
                        "অ্যাডমিন অ্যাকাউন্ট খুঁজে পাওয়া যায়নি।"
                    ),
                    "CURRENT_PASSWORD_INCORRECT" => array(
                        "Your current password is incorrect.",
                        "আপনার বর্তমান পাসওয়ার্ড সঠিক নয়।"
                    ),
                    "PASSWORD_UNCHANGED" => array(
                        "Your new password must be different from your current password.",
                        "নতুন পাসওয়ার্ডটি বর্তমান পাসওয়ার্ড থেকে আলাদা হতে হবে।"
                    ),
                    "PASSWORD_HASH_FAILED" => array(
                        "Unable to secure the new password.",
                        "নতুন পাসওয়ার্ড নিরাপদ করা যায়নি।"
                    )
                );

                $key = $exception->getMessage();

                if (isset($passwordErrors[$key])) {
                    $error = adminProfileText(
                        $passwordErrors[$key][0],
                        $passwordErrors[$key][1]
                    );
                } else {
                    $error = adminProfileText(
                        "Unable to update your password.",
                        "পাসওয়ার্ড আপডেট করা যায়নি।"
                    );
                }

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log("[SolarMan Admin Password Unexpected] " . $exception->getMessage());

                $error = adminProfileText(
                    "Something went wrong. Please try again.",
                    "কোনো সমস্যা হয়েছে। আবার চেষ্টা করুন।"
                );
            }
        }
    }
}

// ---------------------------------------------------------
// ACCOUNT DISPLAY DATA
// ---------------------------------------------------------

$accountStatus = strtolower(trim($admin["status"]));

$isActive = in_array(
    $accountStatus,
    array("active", "1", "enabled"),
    true
);

$statusLabel = $isActive
    ? adminProfileText("Active", "সক্রিয়")
    : adminProfileText("Inactive", "নিষ্ক্রিয়");

$joinedDate = adminProfileText("Not available", "তথ্য পাওয়া যায়নি");

if (
    !empty($admin["created_at"]) &&
    strtotime((string)$admin["created_at"]) !== false
) {
    $joinedDate = date("d M Y, h:i A", strtotime((string)$admin["created_at"]));
}

$pictureUrl = adminProfilePictureUrl($admin["profile_picture"]);

$initial = function_exists("mb_substr")
    ? mb_substr($admin["full_name"], 0, 1, "UTF-8")
    : substr($admin["full_name"], 0, 1);

$language = $lang === "en" ? "en" : "bn";

?>

<!DOCTYPE html>
<html lang="<?= e($language) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e(adminProfileText("My Profile | SolarMan", "আমার প্রোফাইল | SolarMan")) ?></title>

    <link rel="icon" href="/SolarMan/assets/images/solarman-logo.png">

    <style>
        .sm-ap-page,
        .sm-ap-page * {
            box-sizing: border-box;
        }

        .sm-ap-page {
            width: 100%;
            max-width: 1440px;
            margin: 0 auto;
            padding: 30px 34px 55px;
            color: #20352a;
            font-family: inherit;
        }

        .sm-ap-hero {
            position: relative;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 24px;
            overflow: hidden;
            margin: 12px 0 25px;
            padding: 30px 34px;
            border: 1px solid #e0ebe3;
            border-radius: 18px;
            background: linear-gradient(115deg, #ffffff 0%, #f3faf5 100%);
            box-shadow: 0 8px 28px rgba(25, 67, 43, .045);
        }

        .sm-ap-hero:after {
            position: absolute;
            top: -90px;
            right: -45px;
            width: 260px;
            height: 260px;
            border: 35px solid rgba(23, 107, 67, .045);
            border-radius: 50%;
            content: "";
            pointer-events: none;
        }

        .sm-ap-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 12px;
            color: #278052;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .sm-ap-eyebrow:before {
            width: 22px;
            height: 2px;
            background: #278052;
            content: "";
        }

        .sm-ap-title {
            margin: 0 0 9px;
            color: #173e2a;
            font-size: clamp(25px, 3vw, 34px);
            font-weight: 800;
            letter-spacing: -.8px;
            line-height: 1.2;
        }

        .sm-ap-subtitle {
            max-width: 650px;
            margin: 0;
            color: #708078;
            font-size: 14px;
            line-height: 1.8;
        }

        .sm-ap-hero-tag {
            position: relative;
            z-index: 1;
            display: inline-flex;
            align-items: center;
            gap: 9px;
            flex-shrink: 0;
            padding: 12px 16px;
            border: 1px solid #d9eadf;
            border-radius: 30px;
            background: rgba(255,255,255,.8);
            color: #236b43;
            font-size: 12px;
            font-weight: 800;
        }

        .sm-ap-hero-tag span {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #27a365;
            box-shadow: 0 0 0 4px #e0f4e8;
        }

        .sm-ap-alert {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin-bottom: 20px;
            padding: 15px 18px;
            border: 1px solid;
            border-radius: 12px;
            font-size: 13px;
            line-height: 1.7;
        }

        .sm-ap-alert-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 25px;
            height: 25px;
            flex-shrink: 0;
            border-radius: 50%;
            font-weight: 900;
        }

        .sm-ap-success {
            border-color: #c6e8d1;
            background: #f0faf3;
            color: #176b43;
        }

        .sm-ap-success .sm-ap-alert-icon {
            background: #d9f2e1;
        }

        .sm-ap-error {
            border-color: #f0d0ce;
            background: #fff5f4;
            color: #a33a35;
        }

        .sm-ap-error .sm-ap-alert-icon {
            background: #ffe4e1;
        }

        .sm-ap-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.15fr) minmax(320px, .85fr);
            gap: 22px;
            align-items: start;
        }

        .sm-ap-card {
            min-width: 0;
            overflow: hidden;
            border: 1px solid #e4ebe6;
            border-radius: 16px;
            background: #ffffff;
            box-shadow: 0 7px 25px rgba(29, 61, 41, .045);
        }

        .sm-ap-card-header {
            padding: 23px 25px 18px;
            border-bottom: 1px solid #edf1ee;
        }

        .sm-ap-card-heading {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 0;
            color: #214b32;
            font-size: 17px;
            font-weight: 800;
        }

        .sm-ap-card-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 38px;
            height: 38px;
            flex-shrink: 0;
            border-radius: 11px;
            background: #eaf5ed;
            color: #176b43;
        }

        .sm-ap-card-description {
            margin: 8px 0 0 50px;
            color: #87938b;
            font-size: 12px;
            line-height: 1.6;
        }

        .sm-ap-card-body {
            padding: 24px 25px 26px;
        }

        .sm-ap-profile-banner {
            display: flex;
            align-items: center;
            gap: 18px;
            margin-bottom: 24px;
            padding: 19px;
            border: 1px solid #e5eee7;
            border-radius: 13px;
            background: linear-gradient(110deg, #f8fbf8, #f2f8f3);
        }

        .sm-ap-avatar-wrap {
            position: relative;
            flex-shrink: 0;
        }

        .sm-ap-avatar,
        .sm-ap-avatar-initial {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 82px;
            height: 82px;
            overflow: hidden;
            border: 3px solid #ffffff;
            border-radius: 50%;
            background: #e1f0e5;
            box-shadow: 0 0 0 1px #d7e8dc, 0 4px 12px rgba(23,107,67,.10);
            color: #176b43;
            font-size: 30px;
            font-weight: 800;
            object-fit: cover;
            text-transform: uppercase;
        }

        .sm-ap-avatar-caption {
            min-width: 0;
        }

        .sm-ap-avatar-name {
            display: block;
            overflow-wrap: anywhere;
            margin-bottom: 6px;
            color: #244b32;
            font-size: 16px;
            font-weight: 800;
        }

        .sm-ap-avatar-role {
            display: block;
            color: #7d8b81;
            font-size: 12px;
        }

        .sm-ap-account-box {
            margin-bottom: 25px;
            padding: 17px 19px;
            border: 1px solid #e8eee9;
            border-radius: 12px;
            background: #fbfcfb;
        }

        .sm-ap-account-title {
            margin: 0 0 10px;
            color: #31523c;
            font-size: 12px;
            font-weight: 800;
            letter-spacing: .5px;
            text-transform: uppercase;
        }

        .sm-ap-info-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            padding: 11px 0;
            border-bottom: 1px solid #edf1ee;
            font-size: 12px;
        }

        .sm-ap-info-row:last-child {
            padding-bottom: 0;
            border-bottom: 0;
        }

        .sm-ap-info-label {
            color: #7b8980;
            font-weight: 600;
        }

        .sm-ap-info-value {
            color: #304638;
            font-weight: 800;
            text-align: right;
            overflow-wrap: anywhere;
        }

        .sm-ap-role-badge,
        .sm-ap-status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 11px;
            border-radius: 30px;
            font-size: 10px;
            font-weight: 800;
        }

        .sm-ap-role-badge {
            background: #e8f3eb;
            color: #236b43;
        }

        .sm-ap-status-active {
            background: #e4f6ea;
            color: #197344;
        }

        .sm-ap-status-inactive {
            background: #fff0ef;
            color: #a33a35;
        }

        .sm-ap-form-section-title {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 0 0 19px;
            color: #294b35;
            font-size: 14px;
            font-weight: 800;
        }

        .sm-ap-form-section-title:before {
            width: 4px;
            height: 18px;
            border-radius: 5px;
            background: #2b8954;
            content: "";
        }

        .sm-ap-form-group {
            margin-bottom: 17px;
        }

        .sm-ap-form-group label {
            display: block;
            margin-bottom: 8px;
            color: #45594b;
            font-size: 12px;
            font-weight: 800;
        }

        .sm-ap-required {
            color: #c34b43;
        }

        .sm-ap-input,
        .sm-ap-textarea {
            display: block;
            width: 100%;
            min-width: 0;
            padding: 12px 14px;
            border: 1px solid #dce5de;
            border-radius: 9px;
            outline: none;
            background: #ffffff;
            color: #253b2d;
            font-family: inherit;
            font-size: 13px;
            line-height: 1.5;
            transition: border-color .2s, box-shadow .2s, background .2s;
        }

        .sm-ap-input {
            min-height: 45px;
        }

        .sm-ap-textarea {
            min-height: 100px;
            resize: vertical;
        }

        .sm-ap-input:focus,
        .sm-ap-textarea:focus {
            border-color: #34865a;
            background: #ffffff;
            box-shadow: 0 0 0 3px rgba(38, 127, 77, .09);
        }

        .sm-ap-file-input {
            padding: 9px;
            background: #f9fbf9;
            font-size: 12px;
        }

        .sm-ap-file-input::file-selector-button {
            margin-right: 12px;
            padding: 8px 12px;
            border: 0;
            border-radius: 6px;
            background: #e5f2e9;
            color: #216b42;
            font-size: 11px;
            font-weight: 800;
            cursor: pointer;
        }

        .sm-ap-field-note {
            display: block;
            margin-top: 7px;
            color: #8b9890;
            font-size: 11px;
            line-height: 1.6;
        }

        .sm-ap-image-preview {
            display: none;
            align-items: center;
            gap: 12px;
            margin-top: 12px;
            padding: 10px;
            border: 1px solid #e4ece6;
            border-radius: 10px;
            background: #f9fcfa;
        }

        .sm-ap-image-preview img {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            object-fit: cover;
        }

        .sm-ap-image-preview span {
            color: #4f6857;
            font-size: 11px;
            font-weight: 700;
        }

        .sm-ap-button {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 9px;
            width: 100%;
            min-height: 47px;
            padding: 12px 18px;
            border: 1px solid #176b43;
            border-radius: 9px;
            background: #176b43;
            color: #ffffff;
            font-family: inherit;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            transition: background .2s, transform .2s, box-shadow .2s;
        }

        .sm-ap-button:hover {
            transform: translateY(-1px);
            background: #267447;
            box-shadow: 0 5px 14px rgba(23,107,67,.15);
        }

        .sm-ap-password-intro {
            margin: 0 0 22px;
            padding: 14px 15px;
            border: 1px solid #e1ece4;
            border-radius: 10px;
            background: #f6faf7;
            color: #718078;
            font-size: 12px;
            line-height: 1.8;
        }

        .sm-ap-password-wrapper {
            position: relative;
        }

        .sm-ap-password-wrapper .sm-ap-input {
            padding-right: 48px;
        }

        .sm-ap-toggle-password {
            position: absolute;
            top: 50%;
            right: 9px;
            display: flex;
            align-items: center;
            justify-content: center;
            width: 34px;
            height: 34px;
            transform: translateY(-50%);
            border: 0;
            border-radius: 7px;
            background: transparent;
            color: #548066;
            cursor: pointer;
            font-size: 17px;
        }

        .sm-ap-toggle-password:hover {
            background: #edf5ef;
        }

        .sm-ap-security-note {
            display: flex;
            gap: 11px;
            margin-top: 22px;
            padding: 14px;
            border: 1px solid #e5ece7;
            border-radius: 10px;
            color: #7b8980;
            font-size: 11px;
            line-height: 1.7;
        }

        .sm-ap-security-note strong {
            color: #3d6048;
        }

        .sm-ap-back-row {
            display: flex;
            justify-content: flex-start;
            margin-top: 24px;
        }

        .sm-ap-back-link {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            padding: 11px 15px;
            border: 1px solid #dce8df;
            border-radius: 9px;
            background: #ffffff;
            color: #286b43;
            font-size: 12px;
            font-weight: 800;
            text-decoration: none;
            transition: background .2s, border-color .2s;
        }

        .sm-ap-back-link:hover {
            border-color: #b8d6c1;
            background: #f4faf5;
        }

        @media (max-width: 950px) {
            .sm-ap-grid {
                grid-template-columns: minmax(0, 1fr);
            }

            .sm-ap-page {
                padding-right: 22px;
                padding-left: 22px;
            }
        }

        @media (max-width: 600px) {
            .sm-ap-page {
                padding: 18px 13px 35px;
            }

            .sm-ap-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 23px 20px;
            }

            .sm-ap-hero-tag {
                font-size: 11px;
            }

            .sm-ap-card-header {
                padding: 19px 18px 15px;
            }

            .sm-ap-card-body {
                padding: 19px 17px 21px;
            }

            .sm-ap-card-description {
                margin-left: 0;
            }

            .sm-ap-profile-banner {
                align-items: flex-start;
                padding: 15px;
            }

            .sm-ap-avatar,
            .sm-ap-avatar-initial {
                width: 68px;
                height: 68px;
                font-size: 25px;
            }

            .sm-ap-info-row {
                align-items: flex-start;
                flex-direction: column;
                gap: 6px;
            }

            .sm-ap-info-value {
                text-align: left;
            }
        }
    </style>
</head>

<body>



<?php require_once __DIR__ . "/../includes/navigation.php"; ?>

<main class="sm-ap-page">



    <?php if ($message !== ""): ?>
        <div class="sm-ap-alert sm-ap-success" role="status">
            <span class="sm-ap-alert-icon">✓</span>
            <span><?= e($message) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="sm-ap-alert sm-ap-error" role="alert">
            <span class="sm-ap-alert-icon">!</span>
            <span><?= e($error) ?></span>
        </div>
    <?php endif; ?>

    <div class="sm-ap-grid">

        <!-- PERSONAL PROFILE -->

        <section class="sm-ap-card">

            <div class="sm-ap-card-header">
                <h2 class="sm-ap-card-heading">
                    <span class="sm-ap-card-icon" aria-hidden="true">◎</span>
                    <?= e(adminProfileText("Personal profile", "ব্যক্তিগত প্রোফাইল")) ?>
                </h2>

                <p class="sm-ap-card-description">
                    <?= e(adminProfileText(
                        "Your administrator details and public profile information.",
                        "আপনার অ্যাডমিনের তথ্য এবং প্রোফাইলের বিবরণ।"
                    )) ?>
                </p>
            </div>

            <div class="sm-ap-card-body">

                <div class="sm-ap-profile-banner">

                    <div class="sm-ap-avatar-wrap">
                        <?php if ($pictureUrl !== ""): ?>
                            <img
                                id="smApCurrentAvatar"
                                class="sm-ap-avatar"
                                src="<?= e($pictureUrl) ?>"
                                alt="<?= e(adminProfileText("Admin profile picture", "অ্যাডমিন প্রোফাইল ছবি")) ?>"
                            >
                        <?php else: ?>
                            <div
                                id="smApCurrentAvatar"
                                class="sm-ap-avatar-initial"
                            >
                                <?= e($initial) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="sm-ap-avatar-caption">
                        <strong class="sm-ap-avatar-name">
                            <?= e($admin["full_name"]) ?>
                        </strong>

                        <span class="sm-ap-avatar-role">
                            <?= e(adminProfileText(
                                "SolarMan Administrator",
                                "SolarMan অ্যাডমিন"
                            )) ?>
                        </span>
                    </div>

                </div>

                <div class="sm-ap-account-box">

                    <h3 class="sm-ap-account-title">
                        <?= e(adminProfileText("Account overview", "অ্যাকাউন্টের সংক্ষিপ্ত তথ্য")) ?>
                    </h3>

                    <div class="sm-ap-info-row">
                        <span class="sm-ap-info-label">
                            <?= e(adminProfileText("Account ID", "অ্যাকাউন্ট আইডি")) ?>
                        </span>

                        <span class="sm-ap-info-value">
                            #<?= e($admin["id"]) ?>
                        </span>
                    </div>

                    <div class="sm-ap-info-row">
                        <span class="sm-ap-info-label">
                            <?= e(adminProfileText("Account role", "অ্যাকাউন্টের ধরন")) ?>
                        </span>

                        <span class="sm-ap-info-value">
                            <span class="sm-ap-role-badge">
                                <?= e(adminProfileText("Administrator", "অ্যাডমিন")) ?>
                            </span>
                        </span>
                    </div>

                    <div class="sm-ap-info-row">
                        <span class="sm-ap-info-label">
                            <?= e(adminProfileText("Account status", "অ্যাকাউন্টের অবস্থা")) ?>
                        </span>

                        <span class="sm-ap-info-value">
                            <span class="sm-ap-status-badge <?= $isActive ? "sm-ap-status-active" : "sm-ap-status-inactive" ?>">
                                <?= $isActive ? "● " : "● " ?>
                                <?= e($statusLabel) ?>
                            </span>
                        </span>
                    </div>

                    <div class="sm-ap-info-row">
                        <span class="sm-ap-info-label">
                            <?= e(adminProfileText("Member since", "যোগদানের তারিখ")) ?>
                        </span>

                        <span class="sm-ap-info-value">
                            <?= e($joinedDate) ?>
                        </span>
                    </div>

                </div>

                <h3 class="sm-ap-form-section-title">
                    <?= e(adminProfileText("Edit personal information", "ব্যক্তিগত তথ্য সম্পাদনা")) ?>
                </h3>

                <form
                    method="POST"
                    action="<?= e($profileUrl) ?>"
                    enctype="multipart/form-data"
                    autocomplete="on"
                >

                    <input
                        type="hidden"
                        name="admin_profile_csrf"
                        value="<?= e($_SESSION["admin_profile_csrf"]) ?>"
                    >

                    <input type="hidden" name="form_action" value="profile">

                    <div class="sm-ap-form-group">
                        <label for="profile_picture">
                            <?= e(adminProfileText("Profile picture", "প্রোফাইল ছবি")) ?>
                        </label>

                        <input
                            class="sm-ap-input sm-ap-file-input"
                            type="file"
                            id="profile_picture"
                            name="profile_picture"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        >

                        <span class="sm-ap-field-note">
                            <?= e(adminProfileText(
                                "Upload a JPG, PNG or WEBP image. Maximum file size: 5 MB.",
                                "JPG, PNG অথবা WEBP ছবি আপলোড করুন। সর্বোচ্চ ফাইল সাইজ: ৫ এমবি।"
                            )) ?>
                        </span>

                        <div class="sm-ap-image-preview" id="smApImagePreview">
                            <img id="smApPreviewImage" src="" alt="">
                            <span id="smApPreviewText">
                                <?= e(adminProfileText("New profile picture preview", "নতুন প্রোফাইল ছবির প্রিভিউ")) ?>
                            </span>
                        </div>
                    </div>

                    <div class="sm-ap-form-group">
                        <label for="full_name">
                            <?= e(adminProfileText("Full name", "পূর্ণ নাম")) ?>
                            <span class="sm-ap-required">*</span>
                        </label>

                        <input
                            class="sm-ap-input"
                            type="text"
                            id="full_name"
                            name="full_name"
                            value="<?= e($admin["full_name"]) ?>"
                            minlength="2"
                            maxlength="150"
                            autocomplete="name"
                            required
                        >
                    </div>

                    <div class="sm-ap-form-group">
                        <label for="email">
                            <?= e(adminProfileText("Email address", "ইমেইল ঠিকানা")) ?>
                            <span class="sm-ap-required">*</span>
                        </label>

                        <input
                            class="sm-ap-input"
                            type="email"
                            id="email"
                            name="email"
                            value="<?= e($admin["email"]) ?>"
                            maxlength="255"
                            autocomplete="email"
                            required
                        >
                    </div>

                    <div class="sm-ap-form-group">
                        <label for="phone">
                            <?= e(adminProfileText("Phone number", "ফোন নম্বর")) ?>
                        </label>

                        <input
                            class="sm-ap-input"
                            type="tel"
                            id="phone"
                            name="phone"
                            value="<?= e($admin["phone"]) ?>"
                            maxlength="30"
                            autocomplete="tel"
                        >
                    </div>

                    <div class="sm-ap-form-group">
                        <label for="address">
                            <?= e(adminProfileText("Address", "ঠিকানা")) ?>
                        </label>

                        <textarea
                            class="sm-ap-textarea"
                            id="address"
                            name="address"
                            maxlength="2000"
                            autocomplete="street-address"
                        ><?= e($admin["address"]) ?></textarea>
                    </div>

                    <div class="sm-ap-form-group">
                        <label for="bio">
                            <?= e(adminProfileText("Short bio", "সংক্ষিপ্ত পরিচিতি")) ?>
                        </label>

                        <textarea
                            class="sm-ap-textarea"
                            id="bio"
                            name="bio"
                            maxlength="1000"
                        ><?= e($admin["bio"]) ?></textarea>
                    </div>

                    <button type="submit" class="sm-ap-button">
                        <span aria-hidden="true">✓</span>
                        <?= e(adminProfileText("Save profile changes", "প্রোফাইলের পরিবর্তন সংরক্ষণ করুন")) ?>
                    </button>

                </form>

            </div>
        </section>

        <!-- ACCOUNT SECURITY -->

        <section class="sm-ap-card">

            <div class="sm-ap-card-header">
                <h2 class="sm-ap-card-heading">
                    <span class="sm-ap-card-icon" aria-hidden="true">⌑</span>
                    <?= e(adminProfileText("Account security", "অ্যাকাউন্ট নিরাপত্তা")) ?>
                </h2>

                <p class="sm-ap-card-description">
                    <?= e(adminProfileText(
                        "Protect your administrator account by keeping your password secure.",
                        "আপনার পাসওয়ার্ড নিরাপদ রেখে অ্যাডমিন অ্যাকাউন্ট সুরক্ষিত রাখুন।"
                    )) ?>
                </p>
            </div>

            <div class="sm-ap-card-body">

                <h3 class="sm-ap-form-section-title">
                    <?= e(adminProfileText("Change password", "পাসওয়ার্ড পরিবর্তন")) ?>
                </h3>

                <p class="sm-ap-password-intro">
                    <?= e(adminProfileText(
                        "Choose a strong password with at least 8 characters. After changing your password, Remember Me sessions on all devices will be invalidated.",
                        "কমপক্ষে ৮টি অক্ষরের একটি শক্তিশালী পাসওয়ার্ড ব্যবহার করুন। পাসওয়ার্ড পরিবর্তনের পর সব ডিভাইসের Remember Me সেশন বাতিল হবে।"
                    )) ?>
                </p>

                <form
                    method="POST"
                    action="<?= e($profileUrl) ?>"
                    autocomplete="off"
                >

                    <input
                        type="hidden"
                        name="admin_profile_csrf"
                        value="<?= e($_SESSION["admin_profile_csrf"]) ?>"
                    >

                    <input type="hidden" name="form_action" value="password">

                    <div class="sm-ap-form-group">
                        <label for="current_password">
                            <?= e(adminProfileText("Current password", "বর্তমান পাসওয়ার্ড")) ?>
                            <span class="sm-ap-required">*</span>
                        </label>

                        <div class="sm-ap-password-wrapper">
                            <input
                                class="sm-ap-input"
                                type="password"
                                id="current_password"
                                name="current_password"
                                maxlength="4096"
                                autocomplete="current-password"
                                required
                            >

                            <button
                                type="button"
                                class="sm-ap-toggle-password"
                                data-target="current_password"
                                aria-label="<?= e(adminProfileText("Show password", "পাসওয়ার্ড দেখান")) ?>"
                            >◉</button>
                        </div>
                    </div>

                    <div class="sm-ap-form-group">
                        <label for="new_password">
                            <?= e(adminProfileText("New password", "নতুন পাসওয়ার্ড")) ?>
                            <span class="sm-ap-required">*</span>
                        </label>

                        <div class="sm-ap-password-wrapper">
                            <input
                                class="sm-ap-input"
                                type="password"
                                id="new_password"
                                name="new_password"
                                minlength="8"
                                maxlength="72"
                                autocomplete="new-password"
                                required
                            >

                            <button
                                type="button"
                                class="sm-ap-toggle-password"
                                data-target="new_password"
                                aria-label="<?= e(adminProfileText("Show password", "পাসওয়ার্ড দেখান")) ?>"
                            >◉</button>
                        </div>

                        <span class="sm-ap-field-note">
                            <?= e(adminProfileText(
                                "Use at least 8 characters.",
                                "কমপক্ষে ৮টি অক্ষর ব্যবহার করুন।"
                            )) ?>
                        </span>
                    </div>

                    <div class="sm-ap-form-group">
                        <label for="confirm_password">
                            <?= e(adminProfileText("Confirm new password", "নতুন পাসওয়ার্ড নিশ্চিত করুন")) ?>
                            <span class="sm-ap-required">*</span>
                        </label>

                        <div class="sm-ap-password-wrapper">
                            <input
                                class="sm-ap-input"
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                minlength="8"
                                maxlength="72"
                                autocomplete="new-password"
                                required
                            >

                            <button
                                type="button"
                                class="sm-ap-toggle-password"
                                data-target="confirm_password"
                                aria-label="<?= e(adminProfileText("Show password", "পাসওয়ার্ড দেখান")) ?>"
                            >◉</button>
                        </div>
                    </div>

                    <button type="submit" class="sm-ap-button">
                        <span aria-hidden="true">◆</span>
                        <?= e(adminProfileText("Update password", "পাসওয়ার্ড আপডেট করুন")) ?>
                    </button>

                </form>

                <div class="sm-ap-security-note">
                    <span aria-hidden="true">ⓘ</span>
                    <span>
                        <strong><?= e(adminProfileText("Security notice:", "নিরাপত্তা বিজ্ঞপ্তি:")) ?></strong>
                        <?= e(adminProfileText(
                            "Your current password is required to authorize this change. Your password is stored securely using password hashing.",
                            "এই পরিবর্তনের অনুমোদনের জন্য বর্তমান পাসওয়ার্ড প্রয়োজন। আপনার পাসওয়ার্ড নিরাপদ hashing পদ্ধতিতে সংরক্ষিত হয়।"
                        )) ?>
                    </span>
                </div>

            </div>
        </section>

    </div>

    <div class="sm-ap-back-row">
        <a href="<?= e($adminDashboard) ?>" class="sm-ap-back-link">
            <span aria-hidden="true">←</span>
            <?= e(adminProfileText("Back to admin dashboard", "অ্যাডমিন ড্যাশবোর্ডে ফিরে যান")) ?>
        </a>
    </div>

</main>

<script>
(function () {
    "use strict";

    // Password visibility controls.
    var passwordButtons = document.querySelectorAll(".sm-ap-toggle-password");

    for (var i = 0; i < passwordButtons.length; i++) {
        passwordButtons[i].addEventListener("click", function () {
            var targetId = this.getAttribute("data-target");
            var input = document.getElementById(targetId);

            if (!input) {
                return;
            }

            if (input.type === "password") {
                input.type = "text";
                this.textContent = "◌";
            } else {
                input.type = "password";
                this.textContent = "◉";
            }
        });
    }

    // Profile-picture preview.
    var pictureInput = document.getElementById("profile_picture");
    var previewBox = document.getElementById("smApImagePreview");
    var previewImage = document.getElementById("smApPreviewImage");
    var previewText = document.getElementById("smApPreviewText");

    var currentPreviewUrl = null;

    if (pictureInput && previewBox && previewImage) {
        pictureInput.addEventListener("change", function () {
            var file = this.files && this.files.length ? this.files[0] : null;

            if (!file) {
                previewBox.style.display = "none";
                return;
            }

            var allowedTypes = [
                "image/jpeg",
                "image/png",
                "image/webp"
            ];

            if (allowedTypes.indexOf(file.type) === -1) {
                this.value = "";
                previewBox.style.display = "none";

                alert(<?= json_encode(
                    adminProfileText(
                        "Please select a valid JPG, PNG or WEBP image.",
                        "অনুগ্রহ করে সঠিক JPG, PNG অথবা WEBP ছবি নির্বাচন করুন।"
                    ),
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                ) ?>);

                return;
            }

            if (file.size > 5 * 1024 * 1024) {
                this.value = "";
                previewBox.style.display = "none";

                alert(<?= json_encode(
                    adminProfileText(
                        "Profile picture must not exceed 5 MB.",
                        "প্রোফাইল ছবি ৫ এমবির বেশি হতে পারবে না।"
                    ),
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                ) ?>);

                return;
            }

            if (currentPreviewUrl) {
                URL.revokeObjectURL(currentPreviewUrl);
            }

            currentPreviewUrl = URL.createObjectURL(file);
            previewImage.src = currentPreviewUrl;
            previewBox.style.display = "flex";

            if (previewText) {
                previewText.textContent = <?= json_encode(
                    adminProfileText(
                        "Selected image preview",
                        "নির্বাচিত ছবির প্রিভিউ"
                    ),
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                ) ?>;
            }
        });

        window.addEventListener("beforeunload", function () {
            if (currentPreviewUrl) {
                URL.revokeObjectURL(currentPreviewUrl);
            }
        });
    }
})();
</script>

</body>
</html>
