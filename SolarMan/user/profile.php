<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

if (function_exists("requireActiveAccount")) {
    requireActiveAccount();
}

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/profile_picture.php";

// ---------------------------------------------------------
// Session and account validation
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if ($userId === false || $userId === null) {
    http_response_code(403);
    exit("Invalid user session.");
}

$userId = (int)$userId;

// ---------------------------------------------------------
// Helper functions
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

function profileText(
    string $key,
    string $english,
    string $bangla
): string {
    return languageText($english, $bangla);
}

function profileStatusLabel($status): string
{
    $status = strtolower(trim((string)$status));

    switch ($status) {
        case "active":
            return profileText("status_active", "Active", "সক্রিয়");

        case "blocked":
            return profileText("status_blocked", "Blocked", "ব্লক করা");

        case "inactive":
            return profileText("status_inactive", "Inactive", "নিষ্ক্রিয়");

        case "pending":
            return profileText("status_pending", "Pending", "অপেক্ষমাণ");

        default:
            return ucfirst($status);
    }
}

function profileDate($date): string
{
    if (!is_string($date) || trim($date) === "") {
        return profileText(
            "not_available",
            "Not available",
            "পাওয়া যায়নি"
        );
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return profileText(
            "not_available",
            "Not available",
            "পাওয়া যায়নি"
        );
    }

    $formattedDate = date("d M Y, h:i A", $timestamp);

    if (($GLOBALS["lang"] ?? "en") === "en") {
        return $formattedDate;
    }

    $englishNumbers = [
        "0", "1", "2", "3", "4",
        "5", "6", "7", "8", "9"
    ];

    $banglaNumbers = [
        "০", "১", "২", "৩", "৪",
        "৫", "৬", "৭", "৮", "৯"
    ];

    $monthsEnglish = [
        "Jan", "Feb", "Mar", "Apr",
        "May", "Jun", "Jul", "Aug",
        "Sep", "Oct", "Nov", "Dec"
    ];

    $monthsBangla = [
        "জানু", "ফেব্রু", "মার্চ", "এপ্রিল",
        "মে", "জুন", "জুলাই", "আগস্ট",
        "সেপ্টে", "অক্টো", "নভে", "ডিসে"
    ];

    $banglaDate = str_replace(
        $englishNumbers,
        $banglaNumbers,
        $formattedDate
    );

    $banglaDate = str_replace(
        $monthsEnglish,
        $monthsBangla,
        $banglaDate
    );

    return str_replace(
        ["AM", "PM"],
        ["পূর্বাহ্ণ", "অপরাহ্ণ"],
        $banglaDate
    );
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$homeUrl = "/SolarMan/index.php";
$dashboardUrl = "/SolarMan/user/user.php";
$notificationsUrl = "/SolarMan/notifications.php";
$profileUrl = "/SolarMan/user/profile.php";
$cartUrl = "/SolarMan/user/cart.php";
$logoutUrl = "/SolarMan/logout.php";

$langQuery = "?lang=" . rawurlencode($lang);

$homeUrl .= $langQuery;
$dashboardUrl .= $langQuery;
$notificationsUrl .= $langQuery;
$profileUrl .= $langQuery;
$cartUrl .= $langQuery;
$logoutUrl .= $langQuery;

$englishLanguageUrl = languageUrl("en");
$banglaLanguageUrl = languageUrl("bn");

// ---------------------------------------------------------
// Dynamic cart count
// ---------------------------------------------------------

$cartCount = 0;
$cart = $_SESSION["cart"] ?? [];

if (is_array($cart)) {
    foreach ($cart as $item) {
        if (is_array($item)) {
            $quantity = filter_var(
                $item["quantity"] ?? 1,
                FILTER_VALIDATE_INT
            );
        } else {
            $quantity = filter_var(
                $item,
                FILTER_VALIDATE_INT
            );
        }

        if ($quantity !== false && $quantity > 0) {
            $cartCount += $quantity;
        }
    }
}

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    !isset($_SESSION["profile_csrf"]) ||
    !is_string($_SESSION["profile_csrf"]) ||
    strlen($_SESSION["profile_csrf"]) !== 64
) {
    $_SESSION["profile_csrf"] = bin2hex(random_bytes(32));
}

$success = "";
$error = "";
$pictureError = "";
$pictureUpload = "";

// ---------------------------------------------------------
// Remember Me cookie settings
// ---------------------------------------------------------

$cookieName = "solarman_remember";
$cookiePath = "/SolarMan/";

$isSecure = (
    !empty($_SERVER["HTTPS"]) &&
    $_SERVER["HTTPS"] !== "off"
);

// ---------------------------------------------------------
// Fetch customer account
// ---------------------------------------------------------

try {
    $stmt = $pdo->prepare("
        SELECT
            id,
            full_name,
            email,
            role,
            status,
            created_at
        FROM users
        WHERE id = ?
          AND role = 'user'
        LIMIT 1
    ");

    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log(
        "Customer Profile Fetch Error: " .
        $exception->getMessage()
    );

    http_response_code(500);

    exit(
        profileText(
            "profile_load_error",
            "Unable to load your account. Please try again later.",
            "আপনার অ্যাকাউন্ট লোড করা যাচ্ছে না। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
        )
    );
}

if (!$user) {
    http_response_code(404);

    exit(
        profileText(
            "profile_not_found",
            "Account not found.",
            "অ্যাকাউন্ট খুঁজে পাওয়া যায়নি।"
        )
    );
}

// ---------------------------------------------------------
// Handle profile actions
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["profile_csrf"], $token)
    ) {
        $error = profileText(
            "profile_invalid_token",
            "Invalid security token. Please refresh the page.",
            "নিরাপত্তা টোকেন সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করুন।"
        );

    } else {
        $action = $_POST["action"] ?? "";

        if (!is_string($action)) {
            $action = "";
        }

        // =============================================
        // UPDATE PROFILE
        // =============================================

        if ($action === "update_profile") {
            $fullName = $_POST["full_name"] ?? "";
            $email = $_POST["email"] ?? "";

            if (
                !is_string($fullName) ||
                !is_string($email)
            ) {
                $error = profileText(
                    "profile_invalid_information",
                    "Invalid profile information.",
                    "প্রোফাইলের তথ্য সঠিক নয়।"
                );

            } else {
                $fullName = trim($fullName);
                $email = trim($email);

                if (
                    mb_strlen($fullName, "UTF-8") < 2 ||
                    mb_strlen($fullName, "UTF-8") > 150
                ) {
                    $error = profileText(
                        "profile_invalid_name",
                        "Please enter a valid full name.",
                        "অনুগ্রহ করে সঠিক পূর্ণ নাম লিখুন।"
                    );

                } elseif (
                    !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                    strlen($email) > 255
                ) {
                    $error = profileText(
                        "profile_invalid_email",
                        "Please enter a valid email address.",
                        "অনুগ্রহ করে সঠিক ইমেইল ঠিকানা লিখুন।"
                    );

                } elseif (
                    ($pictureUpload = solarmanProfilePictureUpload(
                        $_FILES["profile_picture"] ?? null,
                        $pictureError
                    )) === null
                ) {
                    $pictureUpload = "";
                    $error = $pictureError;

                } else {
                    try {
                        $pdo->beginTransaction();

                        $lockStmt = $pdo->prepare("
                            SELECT id
                            FROM users
                            WHERE id = ?
                              AND role = 'user'
                            FOR UPDATE
                        ");

                        $lockStmt->execute([$userId]);

                        if (!$lockStmt->fetchColumn()) {
                            throw new RuntimeException(
                                "Account not found."
                            );
                        }

                        $check = $pdo->prepare("
                            SELECT id
                            FROM users
                            WHERE email = ?
                              AND id != ?
                            LIMIT 1
                        ");

                        $check->execute([
                            $email,
                            $userId
                        ]);

                        if ($check->fetchColumn()) {
                            $pdo->rollBack();

                            $error = profileText(
                                "profile_email_exists",
                                "This email address is already registered.",
                                "এই ইমেইল ঠিকানাটি ইতোমধ্যে নিবন্ধিত।"
                            );

                        } else {
                            $update = $pdo->prepare("
                                UPDATE users
                                SET
                                    full_name = ?,
                                    email = ?
                                WHERE id = ?
                                  AND role = 'user'
                            ");

                            $update->execute([
                                $fullName,
                                $email,
                                $userId
                            ]);

                            $pdo->commit();

                            $_SESSION["full_name"] = $fullName;
                            $_SESSION["email"] = $email;

                            $pictureSaved = solarmanProfilePictureApply(
                                $pdo,
                                (int) $userId,
                                (string) $pictureUpload,
                                isset($_POST["remove_picture"]) &&
                                    $_POST["remove_picture"] === "1"
                            );

                            $success = profileText(
                                "profile_updated",
                                "Profile updated successfully.",
                                "প্রোফাইল সফলভাবে আপডেট হয়েছে।"
                            );

                            if (!$pictureSaved) {
                                $success = "";
                                $error = profileText(
                                    "profile_picture_error",
                                    "Your details were saved, but the picture could not be stored.",
                                    "আপনার তথ্য সংরক্ষিত হয়েছে, কিন্তু ছবিটি সংরক্ষণ করা যায়নি।"
                                );
                            }
                        }

                    } catch (PDOException $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        solarmanProfilePictureDelete($pictureUpload);

                        error_log(
                            "Customer Profile Update Error: " .
                            $exception->getMessage()
                        );

                        $error = profileText(
                            "profile_update_error",
                            "Unable to update your profile. The email address may already be in use.",
                            "আপনার প্রোফাইল আপডেট করা যাচ্ছে না। ইমেইল ঠিকানাটি আগে থেকেই ব্যবহৃত হতে পারে।"
                        );

                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        solarmanProfilePictureDelete($pictureUpload);

                        error_log(
                            "Customer Profile Update Error: " .
                            $exception->getMessage()
                        );

                        $error = profileText(
                            "profile_update_retry",
                            "Unable to update your profile. Please try again.",
                            "আপনার প্রোফাইল আপডেট করা যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
                        );
                    }
                }
            }

        }

        // =============================================
        // CHANGE PASSWORD
        // =============================================

        elseif ($action === "change_password") {
            $currentPassword = $_POST["current_password"] ?? "";
            $newPassword = $_POST["new_password"] ?? "";
            $confirmPassword = $_POST["confirm_password"] ?? "";

            if (
                !is_string($currentPassword) ||
                !is_string($newPassword) ||
                !is_string($confirmPassword)
            ) {
                $error = profileText(
                    "profile_invalid_password_information",
                    "Invalid password information.",
                    "পাসওয়ার্ডের তথ্য সঠিক নয়।"
                );

            } elseif (
                $currentPassword === "" ||
                $newPassword === "" ||
                $confirmPassword === ""
            ) {
                $error = profileText(
                    "profile_complete_password_fields",
                    "Please complete all password fields.",
                    "অনুগ্রহ করে পাসওয়ার্ডের সব ঘর পূরণ করুন।"
                );

            } elseif (strlen($newPassword) < 8) {
                $error = profileText(
                    "profile_password_minimum",
                    "New password must contain at least 8 characters.",
                    "নতুন পাসওয়ার্ডে কমপক্ষে ৮টি অক্ষর থাকতে হবে।"
                );

            } elseif (
                strlen($newPassword) > 4096 ||
                strlen($currentPassword) > 4096 ||
                strlen($confirmPassword) > 4096
            ) {
                $error = profileText(
                    "profile_password_too_long",
                    "Password is too long.",
                    "পাসওয়ার্ডটি অনেক বড়।"
                );

            } elseif ($newPassword !== $confirmPassword) {
                $error = profileText(
                    "profile_password_mismatch",
                    "New password and confirmation do not match.",
                    "নতুন পাসওয়ার্ড এবং নিশ্চিতকরণ পাসওয়ার্ড মিলছে না।"
                );

            } elseif ($currentPassword === $newPassword) {
                $error = profileText(
                    "profile_password_same",
                    "Your new password must be different from your current password.",
                    "নতুন পাসওয়ার্ডটি বর্তমান পাসওয়ার্ড থেকে আলাদা হতে হবে।"
                );

            } else {
                try {
                    $pdo->beginTransaction();

                    $check = $pdo->prepare("
                        SELECT password
                        FROM users
                        WHERE id = ?
                          AND role = 'user'
                        LIMIT 1
                        FOR UPDATE
                    ");

                    $check->execute([$userId]);
                    $passwordData = $check->fetch(PDO::FETCH_ASSOC);

                    if (
                        !$passwordData ||
                        !password_verify(
                            $currentPassword,
                            $passwordData["password"]
                        )
                    ) {
                        $pdo->rollBack();

                        $error = profileText(
                            "profile_current_password_wrong",
                            "Your current password is incorrect.",
                            "আপনার বর্তমান পাসওয়ার্ডটি সঠিক নয়।"
                        );

                    } else {
                        $hashedPassword = password_hash(
                            $newPassword,
                            PASSWORD_DEFAULT
                        );

                        if ($hashedPassword === false) {
                            throw new RuntimeException(
                                "Password hashing failed."
                            );
                        }

                        $update = $pdo->prepare("
                            UPDATE users
                            SET password = ?
                            WHERE id = ?
                              AND role = 'user'
                        ");

                        $update->execute([
                            $hashedPassword,
                            $userId
                        ]);

                        // Revoke Remember Me tokens on every device.
                        $deleteTokens = $pdo->prepare("
                            DELETE FROM user_remember_tokens
                            WHERE user_id = ?
                        ");

                        $deleteTokens->execute([$userId]);

                        $pdo->commit();

                        // Clear this browser's Remember Me cookie.
                        setcookie($cookieName, "", [
                            "expires" => time() - 3600,
                            "path" => $cookiePath,
                            "secure" => $isSecure,
                            "httponly" => true,
                            "samesite" => "Lax"
                        ]);

                        unset($_COOKIE[$cookieName]);

                        // Regenerate the current session ID.
                        session_regenerate_id(true);

                        $success = profileText(
                            "profile_password_changed",
                            "Password changed successfully. Remember Me sessions on all devices have been invalidated.",
                            "পাসওয়ার্ড সফলভাবে পরিবর্তন হয়েছে। সব ডিভাইসের Remember Me সেশন বাতিল করা হয়েছে।"
                        );
                    }

                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log(
                        "Customer Password Change Error: " .
                        $exception->getMessage()
                    );

                    $error = profileText(
                        "profile_password_change_error",
                        "Unable to change password. Please try again.",
                        "পাসওয়ার্ড পরিবর্তন করা যাচ্ছে না। অনুগ্রহ করে আবার চেষ্টা করুন।"
                    );

                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log(
                        "Customer Password Change Error: " .
                        $exception->getMessage()
                    );

                    $error = profileText(
                        "profile_password_change_error",
                        "Unable to change password. Please try again.",
                        "পাসওয়ার্ড পরিবর্তন করা যাচ্ছে না। অনুগ্রহ করে আবার চেষ্টা করুন।"
                    );
                }
            }

        } else {
            $error = profileText(
                "profile_invalid_request",
                "Invalid request.",
                "অনুরোধটি সঠিক নয়।"
            );
        }

        // Rotate CSRF token after a valid-token POST attempt.
        $_SESSION["profile_csrf"] = bin2hex(random_bytes(32));
    }

    // -----------------------------------------------------
    // Refresh account information
    // -----------------------------------------------------

    try {
        $stmt = $pdo->prepare("
            SELECT
                id,
                full_name,
                email,
                role,
                status,
                created_at
            FROM users
            WHERE id = ?
              AND role = 'user'
            LIMIT 1
        ");

        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            http_response_code(404);

            exit(
                profileText(
                    "profile_not_found",
                    "Account not found.",
                    "অ্যাকাউন্ট খুঁজে পাওয়া যায়নি।"
                )
            );
        }

    } catch (PDOException $exception) {
        error_log(
            "Customer Profile Refresh Error: " .
            $exception->getMessage()
        );

        http_response_code(500);

        exit(
            profileText(
                "profile_refresh_error",
                "Unable to refresh your account information.",
                "আপনার অ্যাকাউন্টের তথ্য আপডেট করে দেখানো যাচ্ছে না।"
            )
        );
    }
}

?>
<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(profileText("profile_title", "My Profile", "আমার প্রোফাইল")) ?>
        | SolarMan
    </title>

    <link rel="icon" href="/SolarMan/assets/images/solarman-logo.png">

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
            line-height: 1.6;
        }

        .container {
            max-width: 1150px;
            margin: auto;
        }

        /* HEADER */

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

        .header-right a.logout {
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

        /* LANGUAGE SWITCHER */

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

        /* PAGE HEADING */

        h1,
        h2 {
            color: #176b43;
        }

        h1 {
            margin: 0 0 8px;
            font-size: 28px;
        }

        .page-description {
            color: #64746b;
            margin: 0 0 25px;
        }

        /* PROFILE GRID */

        .profile-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 22px;
            align-items: start;
        }

        .card {
            background: #ffffff;
            padding: 25px;
            border: 1px solid #e1e9e3;
            border-radius: 10px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 18px;
            font-size: 20px;
        }

        /* ACCOUNT INFORMATION */

        .account-info {
            background: #f3f6f4;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 22px;
        }

        .account-info p {
            margin: 5px 0;
            overflow-wrap: anywhere;
        }

        .badge {
            display: inline-block;
            padding: 4px 10px;
            background: #e0f4e8;
            color: #176b43;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        /* FORMS */

        label {
            display: block;
            font-weight: bold;
            margin: 16px 0 7px;
            font-size: 14px;
        }

        input {
            width: 100%;
            padding: 12px;
            border: 1px solid #cbd8ce;
            border-radius: 7px;
            font-size: 15px;
            font-family: Arial, sans-serif;
            color: #24352c;
        }

        input:focus {
            outline: 2px solid #bbdcca;
            border-color: #176b43;
        }

        /* PASSWORD VISIBILITY */

        .password-wrapper {
            position: relative;
            width: 100%;
        }

        .password-wrapper input {
            padding-right: 50px;
        }

        .toggle-password {
            position: absolute;
            right: 5px;
            top: 50%;
            transform: translateY(-50%);
            width: 38px;
            height: 38px;
            margin: 0;
            padding: 0;
            background: transparent;
            color: #176b43;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 19px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .toggle-password:hover {
            background: #e0f4e8;
        }

        .toggle-password:focus {
            outline: 2px solid #176b43;
            outline-offset: 1px;
        }

        /* BUTTONS */

        .submit-button {
            margin-top: 20px;
            padding: 12px 18px;
            background: #176b43;
            color: #ffffff;
            border: none;
            border-radius: 7px;
            cursor: pointer;
            font-weight: bold;
            font-size: 14px;
        }

        .submit-button:hover {
            background: #267447;
        }

        /* MESSAGES */

        .message {
            padding: 12px 15px;
            border-radius: 8px;
            margin-bottom: 18px;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
            border: 1px solid #b8ddc2;
        }

        .error {
            background: #ffe8e8;
            color: #a40000;
            border: 1px solid #f2c4c4;
        }

        /* FOOTER */

        .footer {
            text-align: center;
            padding: 22px;
            color: #64746b;
            margin-top: 25px;
            font-size: 13px;
        }

        /* RESPONSIVE */

        @media (max-width: 700px) {
            .profile-grid {
                grid-template-columns: 1fr;
            }

            .card {
                padding: 20px;
            }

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

            .language-switcher {
                width: 150px;
                margin: 0;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            h1 {
                font-size: 25px;
            }
        }
    </style>

</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <main>



        <?php if ($success !== ""): ?>
            <div class="message success" role="status">
                <?= e($success) ?>
            </div>
        <?php endif; ?>

        <?php if ($error !== ""): ?>
            <div class="message error" role="alert">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <div class="profile-grid">

            <!-- ACCOUNT INFORMATION AND PROFILE UPDATE -->

            <section class="card">

                <h2>
                    <?= e(profileText(
                        "account_information",
                        "Account Information",
                        "অ্যাকাউন্টের তথ্য"
                    )) ?>
                </h2>

                <div class="account-info">

                    <p>
                        <strong>
                            <?= e(profileText("account_id", "Account ID:", "অ্যাকাউন্ট আইডি:")) ?>
                        </strong>
                        #<?= (int)$user["id"] ?>
                    </p>

                    <p>
                        <strong>
                            <?= e(profileText("account_role", "Account Role:", "অ্যাকাউন্টের ধরন:")) ?>
                        </strong>
                        <?= e(profileText("customer", "Customer", "গ্রাহক")) ?>
                    </p>

                    <p>
                        <strong>
                            <?= e(profileText("account_status", "Account Status:", "অ্যাকাউন্টের অবস্থা:")) ?>
                        </strong>

                        <span class="badge">
                            <?= e(profileStatusLabel($user["status"] ?? "")) ?>
                        </span>
                    </p>

                    <p>
                        <strong>
                            <?= e(profileText("joined", "Joined:", "যোগদানের তারিখ:")) ?>
                        </strong>
                        <?= e(profileDate($user["created_at"] ?? null)) ?>
                    </p>

                </div>

                <h2>
                    <?= e(profileText(
                        "update_profile",
                        "Update Profile",
                        "প্রোফাইল আপডেট করুন"
                    )) ?>
                </h2>

                <?php
                $profilePictureUrl = solarmanProfilePictureUrl(
                    solarmanProfilePictureFor($pdo, (int) $userId)
                );
                ?>

                <form
                    method="POST"
                    action="<?= e(languageUrl($lang)) ?>"
                    autocomplete="on"
                    enctype="multipart/form-data"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($_SESSION["profile_csrf"]) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="update_profile"
                    >

                    <label for="profile_picture">
                        <?= e(profileText("profile_picture", "Profile Picture", "প্রোফাইল ছবি")) ?>
                    </label>

                    <div style="display:flex;align-items:center;gap:16px;margin-bottom:16px">
                        <?php if ($profilePictureUrl !== ""): ?>
                            <img src="<?= e($profilePictureUrl) ?>" alt="" style="width:84px;height:84px;border-radius:50%;object-fit:cover;box-shadow:0 2px 10px rgba(13,59,44,.2)">
                        <?php else: ?>
                            <span style="width:84px;height:84px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;background:linear-gradient(135deg,#cdf0dc,#9edab9);color:#0d3b2c;font-weight:800;font-size:32px"><?= e(mb_strtoupper(mb_substr((string) ($user["full_name"] ?? "S"), 0, 1, "UTF-8"), "UTF-8")) ?></span>
                        <?php endif; ?>

                        <div>
                            <input type="file" id="profile_picture" name="profile_picture" accept="image/jpeg,image/png,image/webp">
                            <small style="display:block;margin-top:6px;opacity:.7"><?= e(profileText("profile_picture_help", "JPG, PNG or WEBP, up to 5 MB.", "JPG, PNG বা WEBP, সর্বোচ্চ ৫ এমবি।")) ?></small>

                            <?php if ($profilePictureUrl !== ""): ?>
                                <label style="display:flex;align-items:center;gap:8px;margin-top:8px;font-weight:500">
                                    <input type="checkbox" name="remove_picture" value="1" style="width:auto;margin:0">
                                    <?= e(profileText("remove_picture", "Remove current picture", "বর্তমান ছবি মুছুন")) ?>
                                </label>
                            <?php endif; ?>
                        </div>
                    </div>

                    <label for="full_name">
                        <?= e(profileText("full_name", "Full Name", "পূর্ণ নাম")) ?>
                    </label>

                    <input
                        type="text"
                        id="full_name"
                        name="full_name"
                        minlength="2"
                        maxlength="150"
                        autocomplete="name"
                        value="<?= e($user["full_name"]) ?>"
                        required
                    >

                    <label for="email">
                        <?= e(profileText("email_address", "Email Address", "ইমেইল ঠিকানা")) ?>
                    </label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        maxlength="255"
                        autocomplete="email"
                        value="<?= e($user["email"]) ?>"
                        required
                    >

                    <button type="submit" class="submit-button">
                        <?= e(profileText(
                            "update_profile_button",
                            "Update Profile",
                            "প্রোফাইল আপডেট করুন"
                        )) ?>
                    </button>

                </form>

            </section>

            <!-- CHANGE PASSWORD -->

            <section class="card">

                <h2>
                    <?= e(profileText(
                        "change_password",
                        "Change Password",
                        "পাসওয়ার্ড পরিবর্তন করুন"
                    )) ?>
                </h2>

                <p>
                    <?= e(profileText(
                        "password_instruction",
                        "Use a strong password containing at least 8 characters. Changing your password will invalidate Remember Me sessions on all devices.",
                        "কমপক্ষে ৮টি অক্ষর দিয়ে একটি শক্তিশালী পাসওয়ার্ড ব্যবহার করুন। পাসওয়ার্ড পরিবর্তন করলে সব ডিভাইসের Remember Me সেশন বাতিল হয়ে যাবে।"
                    )) ?>
                </p>

                <form
                    method="POST"
                    action="<?= e(languageUrl($lang)) ?>"
                    autocomplete="on"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($_SESSION["profile_csrf"]) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="change_password"
                    >

                    <label for="current_password">
                        <?= e(profileText("current_password", "Current Password", "বর্তমান পাসওয়ার্ড")) ?>
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="current_password"
                            name="current_password"
                            maxlength="4096"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('current_password', this)"
                            aria-label="<?= e(profileText("show_current_password", "Show current password", "বর্তমান পাসওয়ার্ড দেখান")) ?>"
                            title="<?= e(profileText("show_password", "Show password", "পাসওয়ার্ড দেখান")) ?>"
                        >👁</button>

                    </div>

                    <label for="new_password">
                        <?= e(profileText("new_password", "New Password", "নতুন পাসওয়ার্ড")) ?>
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="new_password"
                            name="new_password"
                            minlength="8"
                            maxlength="4096"
                            autocomplete="new-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('new_password', this)"
                            aria-label="<?= e(profileText("show_new_password", "Show new password", "নতুন পাসওয়ার্ড দেখান")) ?>"
                            title="<?= e(profileText("show_password", "Show password", "পাসওয়ার্ড দেখান")) ?>"
                        >👁</button>

                    </div>

                    <label for="confirm_password">
                        <?= e(profileText("confirm_password", "Confirm New Password", "নতুন পাসওয়ার্ড নিশ্চিত করুন")) ?>
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            minlength="8"
                            maxlength="4096"
                            autocomplete="new-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('confirm_password', this)"
                            aria-label="<?= e(profileText("show_confirm_password", "Show confirm password", "নিশ্চিতকরণ পাসওয়ার্ড দেখান")) ?>"
                            title="<?= e(profileText("show_password", "Show password", "পাসওয়ার্ড দেখান")) ?>"
                        >👁</button>

                    </div>

                    <button type="submit" class="submit-button">
                        <?= e(profileText(
                            "change_password_button",
                            "Change Password",
                            "পাসওয়ার্ড পরিবর্তন করুন"
                        )) ?>
                    </button>

                </form>

            </section>

        </div>

    </main>

    <footer class="footer">
        <?= e(profileText(
            "copyright",
            "© " . date("Y") . " SolarMan. All Rights Reserved.",
            "© " . date("Y") . " SolarMan. সর্বস্বত্ব সংরক্ষিত।"
        )) ?>
    </footer>

</div>

<script>
const passwordTranslations = {
    show: <?= json_encode(
        profileText("show_password", "Show password", "পাসওয়ার্ড দেখান"),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ) ?>,

    hide: <?= json_encode(
        profileText("hide_password", "Hide password", "পাসওয়ার্ড লুকান"),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
    ) ?>
};

function togglePassword(inputId, button) {
    const input = document.getElementById(inputId);

    if (!input) {
        return;
    }

    if (input.type === "password") {
        input.type = "text";
        button.textContent = "🙈";

        button.setAttribute(
            "aria-label",
            passwordTranslations.hide
        );

        button.setAttribute(
            "title",
            passwordTranslations.hide
        );

    } else {
        input.type = "password";
        button.textContent = "👁";

        button.setAttribute(
            "aria-label",
            passwordTranslations.show
        );

        button.setAttribute(
            "title",
            passwordTranslations.show
        );
    }
}
</script>

<!-- FLOATING SOLARMAN CHATBOT -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>

