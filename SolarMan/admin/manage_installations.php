<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("admin");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/notifications.php";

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

if (!function_exists("installationLength")) {
    function installationLength(string $value): int
    {
        return function_exists("mb_strlen")
            ? mb_strlen($value, "UTF-8")
            : strlen($value);
    }
}

if (!function_exists("installationDate")) {
    function installationDate($date): string
    {
        if (empty($date)) {
            return languageText("N/A", "প্রযোজ্য নয়");
        }

        $timestamp = strtotime((string)$date);

        return $timestamp === false
            ? languageText("N/A", "প্রযোজ্য নয়")
            : date("d M Y, h:i A", $timestamp);
    }
}

if (!function_exists("installationStatusLabel")) {
    function installationStatusLabel(string $status): string
    {
        $translations = [
            "Pending" => "অপেক্ষমাণ",
            "Assigned" => "নির্ধারিত",
            "In Progress" => "কাজ চলছে",
            "On Hold" => "স্থগিত",
            "Completed" => "সম্পন্ন",
            "Cancelled" => "বাতিল"
        ];

        return languageText(
            $status,
            $translations[$status] ?? $status
        );
    }
}

if (!function_exists("installationMoney")) {
    function installationMoney($amount): string
    {
        return "৳" . number_format((float)$amount, 2);
    }
}

if (!function_exists("validateInstallationCharge")) {
    function validateInstallationCharge($value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            throw new RuntimeException("Invalid service charge.");
        }

        $value = trim((string)$value);

        if (
            $value === "" ||
            !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $value)
        ) {
            throw new RuntimeException(
                "Service charge must be a valid amount with up to two decimal places."
            );
        }

        return number_format((float)$value, 2, ".", "");
    }
}

// ---------------------------------------------------------
// Navigation paths
// ---------------------------------------------------------

$adminDashboard = "/SolarMan/admin/admin.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/admin/admin_profile.php?lang=" . rawurlencode($lang);
$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);
$installationUrl = "/SolarMan/admin/manage_installations.php?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// Error translations
// ---------------------------------------------------------

$installationErrorTranslations = [
    "Invalid request. Please refresh the page and try again."
        => "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।",

    "Invalid form data."
        => "ফর্মের তথ্য সঠিক নয়।",

    "Please fill in all required customer and installation details."
        => "অনুগ্রহ করে গ্রাহক ও ইনস্টলেশন সম্পর্কিত সব প্রয়োজনীয় তথ্য পূরণ করুন।",

    "Customer name or phone number is too long."
        => "গ্রাহকের নাম অথবা ফোন নম্বর অনেক বড়।",

    "Address or installation details are too long."
        => "ঠিকানা অথবা ইনস্টলেশনের বিবরণ অনেক বড়।",

    "Please select a valid installation date."
        => "অনুগ্রহ করে সঠিক ইনস্টলেশনের তারিখ নির্বাচন করুন।",

    "Invalid initial installation status."
        => "প্রাথমিক ইনস্টলেশন স্ট্যাটাস সঠিক নয়।",

    "Invalid technician selected."
        => "নির্বাচিত টেকনিশিয়ানের তথ্য সঠিক নয়।",

    "Selected technician is not active or does not exist."
        => "নির্বাচিত টেকনিশিয়ান সক্রিয় নন অথবা তাঁর তথ্য পাওয়া যায়নি।",

    "Please select a technician before assigning the job."
        => "কাজটি অ্যাসাইন করার আগে অনুগ্রহ করে একজন টেকনিশিয়ান নির্বাচন করুন।",

    "Unable to identify the current administrator."
        => "বর্তমান অ্যাডমিনের পরিচয় শনাক্ত করা সম্ভব হয়নি।",

    "Invalid installation ID."
        => "ইনস্টলেশন আইডি সঠিক নয়।",

    "Invalid installation update data."
        => "ইনস্টলেশন আপডেটের তথ্য সঠিক নয়।",

    "Please select an admin action."
        => "অনুগ্রহ করে একটি অ্যাডমিন অ্যাকশন নির্বাচন করুন।",

    "The reason must not exceed 2000 characters."
        => "কারণের বিবরণ ২০০০ অক্ষরের বেশি হতে পারবে না।",

    "Installation job not found."
        => "ইনস্টলেশন কাজটি পাওয়া যায়নি।",

    "The installation order changed while processing. Please try again."
        => "প্রক্রিয়া চলাকালীন ইনস্টলেশনের অর্ডার পরিবর্তিত হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।",

    "This installation job is already finalized and cannot be updated."
        => "এই ইনস্টলেশন কাজটি ইতোমধ্যে চূড়ান্ত হয়েছে এবং আর আপডেট করা যাবে না।",

    "Invalid status change. Please follow the installation workflow."
        => "স্ট্যাটাস পরিবর্তনটি সঠিক নয়। অনুগ্রহ করে ইনস্টলেশন কার্যপ্রবাহ অনুসরণ করুন।",

    "Only the assigned technician can mark an installation as Completed."
        => "শুধুমাত্র নির্ধারিত টেকনিশিয়ান ইনস্টলেশনকে সম্পন্ন হিসেবে চিহ্নিত করতে পারবেন।",

    "Only the assigned technician can start an installation."
        => "শুধুমাত্র নির্ধারিত টেকনিশিয়ান ইনস্টলেশনের কাজ শুরু করতে পারবেন।",

    "Please provide a reason for putting this job On Hold or cancelling it."
        => "কাজটি স্থগিত বা বাতিল করার জন্য অনুগ্রহ করে কারণ উল্লেখ করুন।",

    "Please select a technician before selecting Assigned."
        => "Assigned নির্বাচন করার আগে অনুগ্রহ করে একজন টেকনিশিয়ান নির্ধারণ করুন।",

    "An In Progress job cannot be reassigned or have its technician removed. Put the job On Hold or Cancel it if necessary."
        => "কাজ চলমান থাকলে টেকনিশিয়ান পরিবর্তন বা অপসারণ করা যাবে না। প্রয়োজন হলে কাজটি স্থগিত অথবা বাতিল করুন।",

    "A technician commission record already exists for this installation. The assigned technician cannot be changed."
        => "এই ইনস্টলেশনের জন্য টেকনিশিয়ান কমিশন রেকর্ড ইতোমধ্যে রয়েছে। নির্ধারিত টেকনিশিয়ান পরিবর্তন করা যাবে না।",

    "Invalid form submission."
        => "ফর্ম জমা দেওয়ার তথ্য সঠিক নয়।",

    "Invalid service charge."
        => "সার্ভিস চার্জ সঠিক নয়।",

    "Service charge must be a valid amount with up to two decimal places."
        => "সার্ভিস চার্জ সঠিকভাবে লিখুন। সর্বোচ্চ দুই ঘর দশমিক ব্যবহার করা যাবে।",

    "Unable to process the installation request. Please try again."
        => "ইনস্টলেশনের অনুরোধটি সম্পন্ন করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।",

    "Unable to load installation information. Please check the database tables and columns."
        => "ইনস্টলেশনের তথ্য লোড করা সম্ভব হয়নি। অনুগ্রহ করে ডেটাবেজের টেবিল ও কলাম পরীক্ষা করুন।"
];

// ---------------------------------------------------------
// CSRF protection
// ---------------------------------------------------------

if (
    empty($_SESSION["installation_csrf"]) ||
    !is_string($_SESSION["installation_csrf"])
) {
    $_SESSION["installation_csrf"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

// ---------------------------------------------------------
// Handle form submissions
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["installation_csrf"], $token)
    ) {
        $error = languageText(
            "Invalid request. Please refresh the page and try again.",
            "অনুরোধটি সঠিক নয়। অনুগ্রহ করে পেজটি রিফ্রেশ করে আবার চেষ্টা করুন।"
        );

    } else {

        $action = $_POST["action"] ?? "";

        try {

            // =============================================
            // CREATE MANUAL INSTALLATION JOB
            // =============================================

            if ($action === "create") {

                $customerName = $_POST["customer_name"] ?? "";
                $phone = $_POST["phone"] ?? "";
                $address = $_POST["address"] ?? "";
                $details = $_POST["installation_details"] ?? "";
                $preferredDate = $_POST["preferred_date"] ?? "";
                $technicianId = $_POST["technician_id"] ?? "";
                $status = $_POST["status"] ?? "Pending";

                if (
                    !is_string($customerName) ||
                    !is_string($phone) ||
                    !is_string($address) ||
                    !is_string($details) ||
                    !is_string($preferredDate) ||
                    !is_string($technicianId) ||
                    !is_string($status)
                ) {
                    throw new RuntimeException("Invalid form data.");
                }

                $customerName = trim($customerName);
                $phone = trim($phone);
                $address = trim($address);
                $details = trim($details);
                $preferredDate = trim($preferredDate);

                $serviceCharge = validateInstallationCharge(
                    $_POST["service_charge"] ?? "0"
                );

                if (
                    $customerName === "" ||
                    $phone === "" ||
                    $address === "" ||
                    $details === ""
                ) {
                    throw new RuntimeException(
                        "Please fill in all required customer and installation details."
                    );
                }

                if (
                    installationLength($customerName) > 150 ||
                    installationLength($phone) > 20
                ) {
                    throw new RuntimeException(
                        "Customer name or phone number is too long."
                    );
                }

                if (
                    installationLength($address) > 10000 ||
                    installationLength($details) > 10000
                ) {
                    throw new RuntimeException(
                        "Address or installation details are too long."
                    );
                }

                if ($preferredDate !== "") {

                    $dateObject = DateTime::createFromFormat(
                        "!Y-m-d",
                        $preferredDate
                    );

                    if (
                        !$dateObject ||
                        $dateObject->format("Y-m-d") !== $preferredDate
                    ) {
                        throw new RuntimeException(
                            "Please select a valid installation date."
                        );
                    }

                } else {
                    $preferredDate = null;
                }

                if (!in_array($status, ["Pending", "Assigned"], true)) {
                    throw new RuntimeException(
                        "Invalid initial installation status."
                    );
                }

                if ($technicianId !== "") {

                    $technicianId = filter_var(
                        $technicianId,
                        FILTER_VALIDATE_INT
                    );

                    if (!$technicianId || $technicianId < 1) {
                        throw new RuntimeException(
                            "Invalid technician selected."
                        );
                    }

                    $check = $pdo->prepare("
                        SELECT id
                        FROM users
                        WHERE id = ?
                          AND role = 'technician'
                          AND status = 'active'
                        LIMIT 1
                    ");

                    $check->execute([$technicianId]);

                    if (!$check->fetch(PDO::FETCH_ASSOC)) {
                        throw new RuntimeException(
                            "Selected technician is not active or does not exist."
                        );
                    }

                } else {
                    $technicianId = null;
                }

                if (
                    $status === "Assigned" &&
                    $technicianId === null
                ) {
                    throw new RuntimeException(
                        "Please select a technician before assigning the job."
                    );
                }

                $createdBy = filter_var(
                    $_SESSION["user_id"] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (!$createdBy || $createdBy < 1) {
                    throw new RuntimeException(
                        "Unable to identify the current administrator."
                    );
                }

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    INSERT INTO installations (
                        order_id,
                        technician_id,
                        created_by,
                        customer_name,
                        phone,
                        address,
                        installation_details,
                        service_charge,
                        preferred_date,
                        status
                    )
                    VALUES (
                        NULL,
                        ?,
                        ?,
                        ?,
                        ?,
                        ?,
                        ?,
                        ?,
                        ?,
                        ?
                    )
                ");

                $stmt->execute([
                    $technicianId,
                    $createdBy,
                    $customerName,
                    $phone,
                    $address,
                    $details,
                    $serviceCharge,
                    $preferredDate,
                    $status
                ]);

                if ($technicianId !== null) {
                    solarmanCreateNotification(
                        $pdo,
                        (int)$technicianId,
                        "installation_assigned",
                        "New installation assigned",
                        "A new manual installation job has been assigned to you.",
                        "/SolarMan/technician/installations.php"
                    );
                }

                $pdo->commit();

                $message = languageText(
                    "Manual installation job created successfully!",
                    "ম্যানুয়াল ইনস্টলেশন কাজ সফলভাবে তৈরি হয়েছে!"
                );
            }

            // =============================================
            // ADMIN UPDATE INSTALLATION JOB
            // =============================================

            elseif ($action === "update") {

                $installationId = filter_var(
                    $_POST["installation_id"] ?? "",
                    FILTER_VALIDATE_INT
                );

                $technicianId = $_POST["technician_id"] ?? "";
                $status = $_POST["status"] ?? "";
                $statusReason = $_POST["status_reason"] ?? "";

                if (!$installationId || $installationId < 1) {
                    throw new RuntimeException("Invalid installation ID.");
                }

                if (
                    !is_string($technicianId) ||
                    !is_string($status) ||
                    !is_string($statusReason)
                ) {
                    throw new RuntimeException(
                        "Invalid installation update data."
                    );
                }

                $statusReason = trim($statusReason);

                if ($status === "") {
                    throw new RuntimeException(
                        "Please select an admin action."
                    );
                }

                if (installationLength($statusReason) > 2000) {
                    throw new RuntimeException(
                        "The reason must not exceed 2000 characters."
                    );
                }

                $pdo->beginTransaction();

                /*
                 * LOCKING ORDER:
                 *
                 * 1. Read the installation's order ID without locking.
                 * 2. Lock the linked order, if one exists.
                 * 3. Lock the installation.
                 * 4. Lock the technician payment record.
                 *
                 * This follows the order -> installation ->
                 * technician_payments locking sequence used by
                 * the payment and commission workflows.
                 */

                $initialLookup = $pdo->prepare("
                    SELECT order_id
                    FROM installations
                    WHERE id = ?
                    LIMIT 1
                ");

                $initialLookup->execute([$installationId]);

                $initialOrderId = $initialLookup->fetchColumn();

                if ($initialOrderId === false) {
                    throw new RuntimeException(
                        "Installation job not found."
                    );
                }

                if ($initialOrderId !== null) {

                    $orderLock = $pdo->prepare("
                        SELECT id
                        FROM orders
                        WHERE id = ?
                        LIMIT 1
                        FOR UPDATE
                    ");

                    $orderLock->execute([(int)$initialOrderId]);

                    if (!$orderLock->fetch(PDO::FETCH_ASSOC)) {
                        throw new RuntimeException(
                            "Installation job not found."
                        );
                    }
                }

                // Lock installation only after its linked order.
                $check = $pdo->prepare("
                    SELECT
                        id,
                        order_id,
                        technician_id,
                        status,
                        service_charge
                    FROM installations
                    WHERE id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $check->execute([$installationId]);

                $existingInstallation = $check->fetch(PDO::FETCH_ASSOC);

                if (!$existingInstallation) {
                    throw new RuntimeException(
                        "Installation job not found."
                    );
                }

                $currentStatus = $existingInstallation["status"];
                $currentTechnicianId = $existingInstallation["technician_id"];
                $installationOrderId = $existingInstallation["order_id"];

                if (
                    (string)($initialOrderId ?? "") !==
                    (string)($installationOrderId ?? "")
                ) {
                    throw new RuntimeException(
                        "The installation order changed while processing. Please try again."
                    );
                }

                /*
                 * Order-linked installation:
                 * Do not treat service_charge as customer billing
                 * or technician commission.
                 *
                 * Manual installation:
                 * Keep its admin-entered legacy service charge.
                 */

                if ($installationOrderId === null) {

                    $serviceCharge = validateInstallationCharge(
                        $_POST["service_charge"] ?? "0"
                    );

                } else {

                    // Preserve the existing legacy value without using it.
                    $serviceCharge = number_format(
                        (float)($existingInstallation["service_charge"] ?? 0),
                        2,
                        ".",
                        ""
                    );
                }

                if (
                    in_array(
                        $currentStatus,
                        ["Completed", "Cancelled"],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        "This installation job is already finalized and cannot be updated."
                    );
                }

                $allowedTransitions = [
                    "Pending" => [
                        "Assigned",
                        "On Hold",
                        "Cancelled"
                    ],
                    "Assigned" => [
                        "Assigned",
                        "On Hold",
                        "Cancelled"
                    ],
                    "In Progress" => [
                        "In Progress",
                        "On Hold",
                        "Cancelled"
                    ],
                    "On Hold" => [
                        "On Hold",
                        "Pending",
                        "Assigned",
                        "Cancelled"
                    ]
                ];

                if (
                    !isset($allowedTransitions[$currentStatus]) ||
                    !in_array(
                        $status,
                        $allowedTransitions[$currentStatus],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        "Invalid status change. Please follow the installation workflow."
                    );
                }

                if ($status === "Completed") {
                    throw new RuntimeException(
                        "Only the assigned technician can mark an installation as Completed."
                    );
                }

                if (
                    $status === "In Progress" &&
                    $currentStatus !== "In Progress"
                ) {
                    throw new RuntimeException(
                        "Only the assigned technician can start an installation."
                    );
                }

                if (
                    in_array($status, ["On Hold", "Cancelled"], true) &&
                    $statusReason === ""
                ) {
                    throw new RuntimeException(
                        "Please provide a reason for putting this job On Hold or cancelling it."
                    );
                }

                // Parse the submitted technician ID.
                if ($technicianId !== "") {

                    $technicianId = filter_var(
                        $technicianId,
                        FILTER_VALIDATE_INT
                    );

                    if (!$technicianId || $technicianId < 1) {
                        throw new RuntimeException(
                            "Invalid technician selected."
                        );
                    }

                } else {
                    $technicianId = null;
                }

                $oldTechnicianId = $currentTechnicianId !== null
                    ? (int)$currentTechnicianId
                    : null;

                $newTechnicianId = $technicianId !== null
                    ? (int)$technicianId
                    : null;

                $assignmentChanged = (
                    $oldTechnicianId !== $newTechnicianId
                );

                /*
                 * If the submitted technician is different from the
                 * current technician, the new technician must be active.
                 *
                 * If the assignment is unchanged, allow an existing
                 * inactive technician to remain assigned. This avoids
                 * accidentally removing an inactive technician merely
                 * because they are absent from the active dropdown.
                 */

                if (
                    $newTechnicianId !== null &&
                    $assignmentChanged
                ) {

                    $technicianCheck = $pdo->prepare("
                        SELECT id
                        FROM users
                        WHERE id = ?
                          AND role = 'technician'
                          AND status = 'active'
                        LIMIT 1
                    ");

                    $technicianCheck->execute([$newTechnicianId]);

                    if (!$technicianCheck->fetch(PDO::FETCH_ASSOC)) {
                        throw new RuntimeException(
                            "Selected technician is not active or does not exist."
                        );
                    }
                }

                if (
                    $status === "Assigned" &&
                    $newTechnicianId === null
                ) {
                    throw new RuntimeException(
                        "Please select a technician before selecting Assigned."
                    );
                }

                if ($currentStatus === "In Progress") {

                    if (
                        $oldTechnicianId === null ||
                        $newTechnicianId === null ||
                        $newTechnicianId !== $oldTechnicianId
                    ) {
                        throw new RuntimeException(
                            "An In Progress job cannot be reassigned or have its technician removed. Put the job On Hold or Cancel it if necessary."
                        );
                    }
                }

                /*
                 * Lock any existing commission/payment record.
                 *
                 * Once a technician commission record exists, its
                 * saved recipient must not be changed by reassignment.
                 *
                 * This includes Pending, Approved and Paid records.
                 */

                $paymentLock = $pdo->prepare("
                    SELECT
                        id,
                        technician_id,
                        payment_status
                    FROM technician_payments
                    WHERE installation_id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $paymentLock->execute([$installationId]);

                $existingPaymentRecord = $paymentLock->fetch(
                    PDO::FETCH_ASSOC
                );

                if (
                    $assignmentChanged &&
                    $existingPaymentRecord
                ) {
                    throw new RuntimeException(
                        "A technician commission record already exists for this installation. The assigned technician cannot be changed."
                    );
                }

                if (!in_array($status, ["On Hold", "Cancelled"], true)) {
                    $statusReason = null;
                }

                $stmt = $pdo->prepare("
                    UPDATE installations
                    SET
                        technician_id = ?,
                        service_charge = ?,
                        status = ?,
                        status_reason = ?,
                        completed_at = NULL,
                        updated_at = NOW()
                    WHERE id = ?
                      AND status = ?
                      AND status NOT IN ('Completed', 'Cancelled')
                ");

                $stmt->execute([
                    $newTechnicianId,
                    $serviceCharge,
                    $status,
                    $statusReason,
                    $installationId,
                    $currentStatus
                ]);

                /*
                 * Notify the previous technician when the assignment
                 * is changed or removed.
                 */

                if (
                    $assignmentChanged &&
                    $oldTechnicianId !== null
                ) {
                    solarmanCreateNotification(
                        $pdo,
                        $oldTechnicianId,
                        "installation_reassigned",
                        "Installation assignment changed",
                        "This installation job has been reassigned or removed from your assigned jobs.",
                        "/SolarMan/technician/installations.php"
                    );
                }

                /*
                 * Notify the newly assigned technician.
                 */

                if (
                    $assignmentChanged &&
                    $newTechnicianId !== null
                ) {
                    solarmanCreateNotification(
                        $pdo,
                        $newTechnicianId,
                        "installation_assigned",
                        "Installation assigned",
                        "An installation job has been assigned to you. Please check your installation dashboard.",
                        "/SolarMan/technician/installations.php"
                    );
                }

                /*
                 * Notify the customer for order-linked installations.
                 */

                if ($installationOrderId !== null) {

                    $customerStmt = $pdo->prepare("
                        SELECT user_id
                        FROM orders
                        WHERE id = ?
                        LIMIT 1
                    ");

                    $customerStmt->execute([
                        (int)$installationOrderId
                    ]);

                    $customerId = (int)(
                        $customerStmt->fetchColumn() ?: 0
                    );

                    if ($customerId > 0) {

                        solarmanCreateNotification(
                            $pdo,
                            $customerId,
                            "installation_updated",
                            "Installation assignment updated",
                            "Your order installation assignment or status has been updated.",
                            "/SolarMan/user/my_orders.php"
                        );
                    }
                }

                $pdo->commit();

                $message = $stmt->rowCount() > 0
                    ? languageText(
                        "Installation updated successfully!",
                        "ইনস্টলেশন সফলভাবে আপডেট হয়েছে!"
                    )
                    : languageText(
                        "No changes were necessary. The installation information is already up to date.",
                        "কোনো পরিবর্তনের প্রয়োজন হয়নি। ইনস্টলেশনের তথ্য ইতোমধ্যে হালনাগাদ রয়েছে।"
                    );

            } else {

                throw new RuntimeException(
                    "Invalid form submission."
                );
            }

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                "Admin Installation Management Error: " .
                $exception->getMessage()
            );

            if ($exception instanceof RuntimeException) {

                $englishError = $exception->getMessage();

                $error = languageText(
                    $englishError,
                    $installationErrorTranslations[$englishError] ?? $englishError
                );

            } else {

                $error = languageText(
                    "Unable to process the installation request. Please try again.",
                    "ইনস্টলেশনের অনুরোধটি সম্পন্ন করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।"
                );
            }
        }
    }

    $_SESSION["installation_csrf"] = bin2hex(random_bytes(32));
}

// The legacy technician_payment_settings percentage is intentionally ignored.
// Commission is calculated by includes/technician_commission.php.
$commissionPercentage = 0.00;

// ---------------------------------------------------------
// Fetch technicians and installation records
// ---------------------------------------------------------

$technicians = [];
$installations = [];
$completedInstallations = [];

try {

    $stmt = $pdo->query("
        SELECT
            id,
            full_name
        FROM users
        WHERE role = 'technician'
          AND status = 'active'
        ORDER BY full_name ASC
    ");

    $technicians = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query("
        SELECT
            installations.*,
            installations.id AS installation_id,
            orders.id AS order_number,
            technicians.full_name AS technician_name
        FROM installations
        LEFT JOIN orders
            ON installations.order_id = orders.id
        LEFT JOIN users AS technicians
            ON installations.technician_id = technicians.id
        ORDER BY
            installations.created_at DESC,
            installations.id DESC
    ");

    $installations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query("
        SELECT
            installations.*,
            installations.id AS installation_id,
            orders.id AS order_number,
            technicians.full_name AS technician_name
        FROM installations
        LEFT JOIN orders
            ON installations.order_id = orders.id
        LEFT JOIN users AS technicians
            ON installations.technician_id = technicians.id
        WHERE installations.status = 'Completed'
        ORDER BY
            installations.completed_at DESC,
            installations.id DESC
    ");

    $completedInstallations = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {

    error_log(
        "Admin Installation Fetch Error: " .
        $exception->getMessage()
    );

    $error = $error ?: languageText(
        "Unable to load installation information. Please check the database tables and columns.",
        "ইনস্টলেশনের তথ্য লোড করা সম্ভব হয়নি। অনুগ্রহ করে ডেটাবেজের টেবিল ও কলাম পরীক্ষা করুন।"
    );
}

// ---------------------------------------------------------
// Summary counts
// ---------------------------------------------------------

$totalJobs = count($installations);
$completedJobs = count($completedInstallations);

$pendingJobs = 0;
$activeJobs = 0;
$onHoldJobs = 0;
$cancelledJobs = 0;

foreach ($installations as $job) {

    if ($job["status"] === "Pending") {
        $pendingJobs++;
    }

    if (
        $job["status"] === "Assigned" ||
        $job["status"] === "In Progress"
    ) {
        $activeJobs++;
    }

    if ($job["status"] === "On Hold") {
        $onHoldJobs++;
    }

    if ($job["status"] === "Cancelled") {
        $cancelledJobs++;
    }
}

?>
<!DOCTYPE html>
<html lang="<?= e($lang === "en" ? "en" : "bn") ?>">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e(languageText("Manage Installations | SolarMan Admin", "ইনস্টলেশন পরিচালনা | SolarMan অ্যাডমিন")) ?></title>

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

        .topbar-links .logout-link {
            color: #b42318 !important;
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

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            color: #176b43;
            font-size: 28px;
            margin: 0 0 7px;
        }

        .page-heading p {
            color: #718078;
            font-size: 14px;
            line-height: 1.6;
            margin: 0;
        }

        .notice {
            padding: 13px 16px;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 14px;
        }

        .success {
            background: #e0f4e8;
            color: #176b43;
            border: 1px solid #b9e3c7;
        }

        .danger {
            background: #ffe8e8;
            color: #a40000;
            border: 1px solid #f3c5c5;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin: 25px 0;
        }

        .summary-card {
            background: #ffffff;
            padding: 20px;
            border-radius: 10px;
            border-left: 4px solid #218c4a;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
        }

        .summary-card h3 {
            margin: 0;
            font-size: 13px;
            color: #718078;
        }

        .summary-card p {
            margin: 9px 0 0;
            font-size: 27px;
            font-weight: bold;
            color: #176b43;
        }

        .form-section {
            background: #ffffff;
            padding: 23px;
            border-radius: 10px;
            margin: 25px 0;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
            border: 1px solid #e7eee8;
        }

        .section-heading {
            color: #176b43;
            font-size: 21px;
            margin: 0 0 7px;
        }

        .section-description {
            color: #718078;
            font-size: 13px;
            line-height: 1.6;
            margin: 0 0 20px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .full-width {
            grid-column: 1 / -1;
        }

        label {
            font-weight: bold;
            margin-bottom: 7px;
            color: #405247;
            font-size: 13px;
        }

        input,
        textarea,
        select {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccd8cf;
            border-radius: 7px;
            font-family: Arial, sans-serif;
            font-size: 14px;
            background: #ffffff;
            color: #24352c;
        }

        input:focus,
        textarea:focus,
        select:focus {
            outline: none;
            border-color: #218c4a;
        }

        input[readonly] {
            background: #f0f7f2;
            color: #176b43;
            font-weight: bold;
            cursor: not-allowed;
        }

        textarea {
            min-height: 90px;
            resize: vertical;
        }

        .add-btn {
            padding: 12px 18px;
            background: #176b43;
            color: #ffffff;
            border: none;
            border-radius: 7px;
            font-weight: bold;
            font-size: 14px;
            cursor: pointer;
        }

        .add-btn:hover,
        .update-btn:hover {
            background: #267447;
        }

        .admin-note {
            background: #ffffff;
            border: 1px solid #dce6df;
            border-left: 4px solid #176b43;
            padding: 14px 16px;
            margin: 15px 0 20px;
            line-height: 1.6;
            border-radius: 7px;
            font-size: 13px;
            color: #405247;
        }

        .tag {
            color: #718078;
            font-size: 13px;
            line-height: 1.6;
        }

        .table-wrap {
            overflow-x: auto;
            background: #ffffff;
            border-radius: 10px;
            padding: 15px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
            margin: 20px 0 25px;
            border: 1px solid #e7eee8;
        }

        table {
            width: 100%;
            min-width: 1450px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 13px;
            text-align: left;
            vertical-align: top;
            border-bottom: 1px solid #e5ebe6;
        }

        th {
            background: #176b43;
            color: #ffffff;
            white-space: nowrap;
            font-size: 13px;
        }

        td {
            font-size: 13px;
            line-height: 1.6;
        }

        tbody tr:hover {
            background: #f8faf9;
        }

        td select {
            margin-bottom: 10px;
        }

        .status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 15px;
            font-weight: bold;
            font-size: 12px;
            white-space: nowrap;
        }

        .status-progress {
            background: #dcecff;
            color: #15549a;
        }

        .status-completed {
            background: #e0f4e8;
            color: #176b43;
        }

        .status-cancelled {
            background: #ffe8e8;
            color: #a40000;
        }

        .status-hold {
            background: #fce8d5;
            color: #9a4d00;
        }

        .status-assigned {
            background: #e9e4ff;
            color: #51409a;
        }

        .status-pending {
            background: #fff0cf;
            color: #805600;
        }

        .update-btn {
            width: 100%;
            padding: 11px;
            background: #176b43;
            color: #ffffff;
            border: none;
            border-radius: 7px;
            cursor: pointer;
            font-weight: bold;
            font-size: 13px;
        }

        .current-status {
            margin-bottom: 10px;
        }

        .final-message {
            min-width: 180px;
            color: #64756a;
            font-size: 13px;
            line-height: 1.5;
        }

        .final-message p {
            margin: 9px 0 0;
        }

        .reason-box {
            background: #fff8e9;
            border-left: 3px solid #d69a32;
            padding: 9px;
            margin-top: 9px;
            border-radius: 5px;
            color: #704c16;
            overflow-wrap: anywhere;
            font-size: 12px;
        }

        .charge-box {
            background: #f0f7f2;
            border: 1px solid #dce9df;
            border-radius: 7px;
            padding: 10px;
            margin-bottom: 10px;
            min-width: 145px;
        }

        .charge-box strong {
            display: block;
            color: #176b43;
            font-size: 15px;
            margin-top: 4px;
        }

        .automatic-charge-note {
            display: block;
            margin-top: 6px;
            color: #176b43;
            font-size: 12px;
            line-height: 1.5;
        }

        .empty {
            background: #ffffff;
            padding: 35px 20px;
            text-align: center;
            border-radius: 10px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.04);
            border: 1px solid #e7eee8;
            margin: 20px 0;
        }

        .empty h3,
        .empty h2 {
            color: #176b43;
            margin: 0 0 8px;
        }

        .empty p {
            color: #718078;
            font-size: 14px;
            margin: 0;
        }

        footer {
            max-width: 1150px;
            margin: 40px auto 0;
            padding: 18px 0;
            border-top: 1px solid #dce6df;
            color: #718078;
            text-align: center;
            font-size: 13px;
        }

        @media (max-width: 900px) {
            .summary-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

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

            .page-heading h1 {
                font-size: 24px;
            }

            .summary-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 10px;
            }

            .summary-card {
                padding: 14px;
            }

            .summary-card p {
                font-size: 23px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .full-width {
                grid-column: auto;
            }

            .form-section {
                padding: 17px;
            }

            .table-wrap {
                padding: 10px;
            }

            .add-btn {
                width: 100%;
            }
        }
    </style>


</head>
<body>




<div class="container">

    <!-- STANDARD ADMIN HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>


<main class="container">



    <?php if ($message !== ""): ?>
        <div class="notice success"><?= e($message) ?></div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="notice danger"><?= e($error) ?></div>
    <?php endif; ?>

    <!-- SUMMARY CARDS -->

    <section class="summary-grid">

        <div class="summary-card">
            <h3><?= e(languageText("Total Installations", "মোট ইনস্টলেশন")) ?></h3>
            <p><?= $totalJobs ?></p>
        </div>

        <div class="summary-card">
            <h3><?= e(languageText("Pending Jobs", "অপেক্ষমাণ কাজ")) ?></h3>
            <p><?= $pendingJobs ?></p>
        </div>

        <div class="summary-card">
            <h3><?= e(languageText("Active Jobs", "চলমান কাজ")) ?></h3>
            <p><?= $activeJobs ?></p>
        </div>

        <div class="summary-card">
            <h3><?= e(languageText("On Hold Jobs", "স্থগিত কাজ")) ?></h3>
            <p><?= $onHoldJobs ?></p>
        </div>

        <div class="summary-card">
            <h3><?= e(languageText("Completed Jobs", "সম্পন্ন কাজ")) ?></h3>
            <p><?= $completedJobs ?></p>
        </div>

        <div class="summary-card">
            <h3><?= e(languageText("Cancelled Jobs", "বাতিল কাজ")) ?></h3>
            <p><?= $cancelledJobs ?></p>
        </div>

    </section>

    <!-- COMMISSION INFORMATION -->

    <div class="admin-note">
        <strong><?= e(languageText("Technician commission:", "টেকনিশিয়ান কমিশন:")) ?></strong>

        <?= e(languageText(
            "For order-linked installations, the technician earns ৳500 when the fully verified product payment is below ৳25,000, or 2% when it is ৳25,000 or more. The earning is created only after the technician and customer both confirm completion. Admin approval and payout are managed separately in Technician Payments.",
            "অর্ডার-সংযুক্ত ইনস্টলেশনের ক্ষেত্রে সম্পূর্ণ যাচাইকৃত পণ্যের পেমেন্ট ৳২৫,০০০-এর কম হলে টেকনিশিয়ান ৳৫০০ পাবেন, অথবা ৳২৫,০০০ বা বেশি হলে ২% পাবেন। টেকনিশিয়ান ও গ্রাহক উভয়েই কাজ সম্পন্ন নিশ্চিত করার পরই আয় তৈরি হবে। অ্যাডমিন অনুমোদন ও পেমেন্ট আলাদাভাবে Technician Payments-এ পরিচালিত হবে।"
        )) ?>

        <br><br>

        <strong>
            <?= e(languageText(
                "No separate installation charge is collected from the customer.",
                "গ্রাহকের কাছ থেকে আলাদা ইনস্টলেশন চার্জ নেওয়া হয় না।"
            )) ?>
        </strong>

        <p class="tag">
            <?= e(languageText(
                "Manual installation service charges are internal records only and do not create product-based technician commission.",
                "ম্যানুয়াল ইনস্টলেশনের সার্ভিস চার্জ শুধুমাত্র অভ্যন্তরীণ রেকর্ড; এটি পণ্যভিত্তিক টেকনিশিয়ান কমিশন তৈরি করে না।"
            )) ?>
        </p>
    </div>

    <!-- CREATE MANUAL INSTALLATION -->

    <section class="form-section">

        <h2 class="section-heading">
            <?= e(languageText("Create Manual Installation Job", "ম্যানুয়াল ইনস্টলেশন কাজ তৈরি করুন")) ?>
        </h2>

        <p class="section-description">
            <?= e(languageText(
                "Use this form to create an installation without a customer order.",
                "গ্রাহকের অর্ডার ছাড়াই ইনস্টলেশন কাজ তৈরি করতে এই ফর্মটি ব্যবহার করুন।"
            )) ?>
        </p>

        <form method="POST" action="<?= e($installationUrl) ?>">

            <input type="hidden" name="csrf_token" value="<?= e($_SESSION["installation_csrf"]) ?>">
            <input type="hidden" name="action" value="create">

            <div class="form-grid">

                <div class="form-group">
                    <label for="customer_name">
                        <?= e(languageText("Customer Name *", "গ্রাহকের নাম *")) ?>
                    </label>

                    <input
                        type="text"
                        id="customer_name"
                        name="customer_name"
                        maxlength="150"
                        required
                        placeholder="<?= e(languageText("Enter customer name", "গ্রাহকের নাম লিখুন")) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="phone">
                        <?= e(languageText("Phone Number *", "ফোন নম্বর *")) ?>
                    </label>

                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        maxlength="20"
                        required
                        placeholder="<?= e(languageText("Enter phone number", "ফোন নম্বর লিখুন")) ?>"
                    >
                </div>

                <div class="form-group full-width">
                    <label for="address">
                        <?= e(languageText("Customer Address *", "গ্রাহকের ঠিকানা *")) ?>
                    </label>

                    <textarea
                        id="address"
                        name="address"
                        maxlength="10000"
                        required
                        placeholder="<?= e(languageText("Enter complete installation address", "ইনস্টলেশনের সম্পূর্ণ ঠিকানা লিখুন")) ?>"
                    ></textarea>
                </div>

                <div class="form-group full-width">
                    <label for="installation_details">
                        <?= e(languageText("Installation Details *", "ইনস্টলেশনের বিবরণ *")) ?>
                    </label>

                    <textarea
                        id="installation_details"
                        name="installation_details"
                        maxlength="10000"
                        required
                        placeholder="<?= e(languageText(
                            "Example: Install 2 solar panels, 1 battery and 1 inverter.",
                            "উদাহরণ: ২টি সোলার প্যানেল, ১টি ব্যাটারি এবং ১টি ইনভার্টার স্থাপন করুন।"
                        )) ?>"
                    ></textarea>
                </div>

                <div class="form-group">
                    <label for="service_charge">
                        <?= e(languageText("Internal Manual Service Charge (BDT) *", "অভ্যন্তরীণ ম্যানুয়াল সার্ভিস চার্জ (টাকা) *")) ?>
                    </label>

                    <input
                        type="number"
                        id="service_charge"
                        name="service_charge"
                        min="0"
                        max="9999999999.99"
                        step="0.01"
                        value="0.00"
                        required
                    >

                    <span class="tag">
                        <?= e(languageText(
                            "Internal manual-job record only. This is not a customer product-order charge or technician product commission.",
                            "শুধুমাত্র ম্যানুয়াল কাজের অভ্যন্তরীণ রেকর্ড। এটি গ্রাহকের পণ্য অর্ডারের চার্জ বা টেকনিশিয়ানের পণ্য কমিশন নয়।"
                        )) ?>
                    </span>
                </div>

                <div class="form-group">
                    <label for="preferred_date">
                        <?= e(languageText("Preferred Installation Date", "পছন্দের ইনস্টলেশনের তারিখ")) ?>
                    </label>

                    <input type="date" id="preferred_date" name="preferred_date">
                </div>

                <div class="form-group">
                    <label for="create_technician_id">
                        <?= e(languageText("Assign Technician", "টেকনিশিয়ান নির্ধারণ করুন")) ?>
                    </label>

                    <select id="create_technician_id" name="technician_id">

                        <option value="">
                            <?= e(languageText("Not Assigned", "নির্ধারিত নয়")) ?>
                        </option>

                        <?php foreach ($technicians as $technician): ?>
                            <option value="<?= (int)$technician["id"] ?>">
                                <?= e($technician["full_name"]) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="form-group">
                    <label for="create_status">
                        <?= e(languageText("Initial Status", "প্রাথমিক স্ট্যাটাস")) ?>
                    </label>

                    <select id="create_status" name="status" required>
                        <option value="Pending">
                            <?= e(installationStatusLabel("Pending")) ?>
                        </option>

                        <option value="Assigned">
                            <?= e(installationStatusLabel("Assigned")) ?>
                        </option>
                    </select>
                </div>

                <div class="form-group full-width">
                    <button type="submit" class="add-btn">
                        + <?= e(languageText("Create Installation Job", "ইনস্টলেশন কাজ তৈরি করুন")) ?>
                    </button>
                </div>

            </div>

        </form>

    </section>

    <!-- ALL INSTALLATION JOBS -->

    <section>

        <h2 class="section-heading">
            <?= e(languageText("All Installation Jobs", "সকল ইনস্টলেশন কাজ")) ?>
        </h2>

        <p class="section-description">
            <?= e(languageText(
                "Admin can assign or reassign jobs before work starts, put jobs On Hold or cancel them. Only the assigned technician can mark a job In Progress or Completed.",
                "কাজ শুরু হওয়ার আগে অ্যাডমিন কাজ নির্ধারণ বা পুনরায় নির্ধারণ করতে পারবেন, কাজ স্থগিত বা বাতিল করতে পারবেন। শুধুমাত্র নির্ধারিত টেকনিশিয়ান কাজ চলমান বা সম্পন্ন হিসেবে চিহ্নিত করতে পারবেন।"
            )) ?>
        </p>

        <div class="admin-note">
            <strong><?= e(languageText("Important:", "গুরুত্বপূর্ণ:")) ?></strong>

            <?= e(languageText(
                "If a customer reports a payment issue or another temporary problem, select On Hold and enter the reason. If the job must be stopped permanently, select Cancelled and provide the reason. An In Progress job cannot be reassigned by the admin. Once a technician commission record exists, its assigned technician cannot be changed.",
                "গ্রাহক পেমেন্ট সমস্যা বা অন্য কোনো সাময়িক সমস্যার কথা জানালে On Hold নির্বাচন করে কারণ লিখুন। কাজটি স্থায়ীভাবে বন্ধ করতে হলে Cancelled নির্বাচন করে কারণ উল্লেখ করুন। কাজ চলমান অবস্থায় অ্যাডমিন টেকনিশিয়ান পরিবর্তন করতে পারবেন না। টেকনিশিয়ান কমিশন রেকর্ড তৈরি হওয়ার পর নির্ধারিত টেকনিশিয়ান পরিবর্তন করা যাবে না।"
            )) ?>
        </div>

        <?php if (!empty($installations)): ?>

            <div class="table-wrap">

                <table>

                    <thead>
                        <tr>
                            <th><?= e(languageText("Installation ID", "ইনস্টলেশন আইডি")) ?></th>
                            <th><?= e(languageText("Order ID", "অর্ডার আইডি")) ?></th>
                            <th><?= e(languageText("Customer", "গ্রাহক")) ?></th>
                            <th><?= e(languageText("Phone", "ফোন")) ?></th>
                            <th><?= e(languageText("Address", "ঠিকানা")) ?></th>
                            <th><?= e(languageText("Installation Details", "ইনস্টলেশনের বিবরণ")) ?></th>
                            <th><?= e(languageText("Service Charge", "সার্ভিস চার্জ")) ?></th>
                            <th><?= e(languageText("Technician", "টেকনিশিয়ান")) ?></th>
                            <th><?= e(languageText("Status", "স্ট্যাটাস")) ?></th>
                            <th><?= e(languageText("Admin Actions", "অ্যাডমিন অ্যাকশন")) ?></th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($installations as $installation): ?>

                            <?php

                            $currentStatus = $installation["status"];

                            $isFinalized = in_array(
                                $currentStatus,
                                ["Completed", "Cancelled"],
                                true
                            );

                            $isOrderLinked = $installation["order_id"] !== null;

                            $statusClass = "status-pending";

                            if ($currentStatus === "In Progress") {
                                $statusClass = "status-progress";
                            } elseif ($currentStatus === "Completed") {
                                $statusClass = "status-completed";
                            } elseif ($currentStatus === "Cancelled") {
                                $statusClass = "status-cancelled";
                            } elseif ($currentStatus === "On Hold") {
                                $statusClass = "status-hold";
                            } elseif ($currentStatus === "Assigned") {
                                $statusClass = "status-assigned";
                            }

                            $statusOptions = [
                                "Pending" => [
                                    "Assigned",
                                    "On Hold",
                                    "Cancelled"
                                ],
                                "Assigned" => [
                                    "Assigned",
                                    "On Hold",
                                    "Cancelled"
                                ],
                                "In Progress" => [
                                    "In Progress",
                                    "On Hold",
                                    "Cancelled"
                                ],
                                "On Hold" => [
                                    "On Hold",
                                    "Pending",
                                    "Assigned",
                                    "Cancelled"
                                ]
                            ];

                            $availableStatuses = $statusOptions[$currentStatus] ?? [];

                            $technicianLocked = (
                                $currentStatus === "In Progress"
                            );

                            $serviceChargeValue = (float)($installation["service_charge"] ?? 0);

                            $currentAssignedTechnicianId = $installation["technician_id"] !== null
                                ? (int)$installation["technician_id"]
                                : null;

                            $currentTechnicianIsActive = false;

                            foreach ($technicians as $activeTechnician) {
                                if (
                                    $currentAssignedTechnicianId !== null &&
                                    (int)$activeTechnician["id"] === $currentAssignedTechnicianId
                                ) {
                                    $currentTechnicianIsActive = true;
                                    break;
                                }
                            }

                            ?>

                            <tr>

                                <td>#<?= (int)$installation["installation_id"] ?></td>

                                <td>
                                    <?= $installation["order_number"]
                                        ? "#" . (int)$installation["order_number"]
                                        : e(languageText("Manual Job", "ম্যানুয়াল কাজ")) ?>
                                </td>

                                <td><?= e($installation["customer_name"]) ?></td>

                                <td><?= e($installation["phone"]) ?></td>

                                <td><?= nl2br(e($installation["address"])) ?></td>

                                <td><?= nl2br(e($installation["installation_details"])) ?></td>

                                <td>
                                    <div class="charge-box">

                                        <?php if ($isOrderLinked): ?>

                                            <strong>
                                                <?= e(languageText(
                                                    "No separate installation charge",
                                                    "আলাদা ইনস্টলেশন চার্জ নেই"
                                                )) ?>
                                            </strong>

                                            <span class="automatic-charge-note">
                                                <?= e(languageText(
                                                    "Technician commission is based on verified product payment after both completion confirmations.",
                                                    "উভয়ের কাজ সম্পন্ন নিশ্চিতকরণের পর যাচাইকৃত পণ্যের পেমেন্ট থেকে টেকনিশিয়ান কমিশন হিসাব হবে।"
                                                )) ?>
                                            </span>

                                        <?php else: ?>

                                            <?= e(languageText("Manual service charge", "ম্যানুয়াল সার্ভিস চার্জ")) ?>

                                            <strong>
                                                <?= e(installationMoney($serviceChargeValue)) ?>
                                            </strong>

                                        <?php endif; ?>

                                    </div>
                                </td>

                                <td>
                                    <?= e($installation["technician_name"] ?? languageText("Not assigned", "নির্ধারিত নয়")) ?>
                                </td>

                                <td>

                                    <span class="status <?= e($statusClass) ?>">
                                        <?= e(installationStatusLabel($currentStatus)) ?>
                                    </span>

                                    <?php if (!empty($installation["status_reason"])): ?>
                                        <div class="reason-box">
                                            <strong><?= e(languageText("Reason:", "কারণ:")) ?></strong><br>
                                            <?= nl2br(e($installation["status_reason"])) ?>
                                        </div>
                                    <?php endif; ?>

                                </td>

                                <td>

                                    <?php if ($isFinalized): ?>

                                        <div class="final-message">

                                            <span class="status <?= e($statusClass) ?>">
                                                <?= e(installationStatusLabel($currentStatus)) ?>
                                            </span>

                                            <p>
                                                <?= e(languageText(
                                                    "This job is finalized. No further updates are allowed.",
                                                    "এই কাজটি চূড়ান্ত হয়েছে। আর কোনো আপডেট করা যাবে না।"
                                                )) ?>
                                            </p>

                                            <?php if ($currentStatus === "Completed"): ?>
                                                <p>
                                                    <?= e(languageText(
                                                        "Completed by the technician.",
                                                        "টেকনিশিয়ান কাজটি সম্পন্ন করেছেন।"
                                                    )) ?>
                                                </p>
                                            <?php endif; ?>

                                        </div>

                                    <?php else: ?>

                                        <form method="POST" action="<?= e($installationUrl) ?>">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($_SESSION["installation_csrf"]) ?>"
                                            >

                                            <input type="hidden" name="action" value="update">

                                            <input
                                                type="hidden"
                                                name="installation_id"
                                                value="<?= (int)$installation["installation_id"] ?>"
                                            >

                                            <div class="current-status">
                                                <strong><?= e(languageText("Current:", "বর্তমান:")) ?></strong>

                                                <span class="status <?= e($statusClass) ?>">
                                                    <?= e(installationStatusLabel($currentStatus)) ?>
                                                </span>
                                            </div>

                                            <label>
                                                <?= e(languageText("Installation Service Charge (BDT)", "ইনস্টলেশন সার্ভিস চার্জ (টাকা)")) ?>
                                            </label>

                                            <input
                                                type="number"
                                                name="service_charge"
                                                min="0"
                                                max="9999999999.99"
                                                step="0.01"
                                                value="<?= e(number_format($serviceChargeValue, 2, ".", "")) ?>"
                                                <?= $isOrderLinked ? "readonly" : "" ?>
                                                required
                                            >

                                            <?php if ($isOrderLinked): ?>

                                                <p class="tag">
                                                    <?= e(languageText(
                                                        "No separate installation charge applies to an order-linked installation. This legacy field is not used for customer billing or technician commission.",
                                                        "অর্ডার-সংযুক্ত ইনস্টলেশনে আলাদা ইনস্টলেশন চার্জ প্রযোজ্য নয়। এই পুরোনো ফিল্ড গ্রাহকের বিল বা টেকনিশিয়ান কমিশনে ব্যবহার করা হয় না।"
                                                    )) ?>
                                                </p>

                                            <?php else: ?>

                                                <p class="tag">
                                                    <?= e(languageText(
                                                        "Manual job: this internal service charge can be edited by admin.",
                                                        "ম্যানুয়াল কাজ: অ্যাডমিন এই অভ্যন্তরীণ সার্ভিস চার্জ পরিবর্তন করতে পারবেন।"
                                                    )) ?>
                                                </p>

                                            <?php endif; ?>

                                            <label>
                                                <?= e(languageText("Assign / Reassign Technician", "টেকনিশিয়ান নির্ধারণ / পরিবর্তন")) ?>
                                            </label>

                                            <select
                                                name="technician_id"
                                                <?= $technicianLocked ? "disabled" : "" ?>
                                            >

                                                <?php if ($technicianLocked): ?>

                                                    <option value="<?= (int)$installation["technician_id"] ?>">
                                                        <?= e($installation["technician_name"] ?? languageText("Assigned technician", "নির্ধারিত টেকনিশিয়ান")) ?>
                                                    </option>

                                                <?php else: ?>

                                                    <option value="">
                                                        <?= e(languageText("Not Assigned", "নির্ধারিত নয়")) ?>
                                                    </option>

                                                    <?php if (
                                                        $currentAssignedTechnicianId !== null &&
                                                        !$currentTechnicianIsActive
                                                    ): ?>
                                                        <option
                                                            value="<?= $currentAssignedTechnicianId ?>"
                                                            selected
                                                        >
                                                            <?= e(
                                                                $installation["technician_name"] ??
                                                                languageText(
                                                                    "Existing technician",
                                                                    "বর্তমান টেকনিশিয়ান"
                                                                )
                                                            ) ?>
                                                            (<?= e(languageText("Inactive", "নিষ্ক্রিয়")) ?>)
                                                        </option>
                                                    <?php endif; ?>

                                                    <?php foreach ($technicians as $technician): ?>
                                                        <option
                                                            value="<?= (int)$technician["id"] ?>"
                                                            <?= $currentAssignedTechnicianId === (int)$technician["id"]
                                                                ? "selected"
                                                                : "" ?>
                                                        >
                                                            <?= e($technician["full_name"]) ?>
                                                        </option>
                                                    <?php endforeach; ?>

                                                <?php endif; ?>

                                            </select>

                                            <?php if ($technicianLocked): ?>

                                                <input
                                                    type="hidden"
                                                    name="technician_id"
                                                    value="<?= (int)$installation["technician_id"] ?>"
                                                >

                                                <p class="tag">
                                                    <?= e(languageText(
                                                        "Technician assignment is locked because work has started.",
                                                        "কাজ শুরু হয়ে যাওয়ায় টেকনিশিয়ান পরিবর্তনের অপশন বন্ধ রয়েছে।"
                                                    )) ?>
                                                </p>

                                            <?php endif; ?>

                                            <label>
                                                <?= e(languageText("Admin Action", "অ্যাডমিন অ্যাকশন")) ?>
                                            </label>

                                            <select
                                                name="status"
                                                class="admin-status-select"
                                                required
                                            >

                                                <option value="" selected disabled>
                                                    <?= e(languageText("Select an action", "একটি অ্যাকশন নির্বাচন করুন")) ?>
                                                </option>

                                                <?php foreach ($availableStatuses as $availableStatus): ?>
                                                    <option value="<?= e($availableStatus) ?>">
                                                        <?= e(installationStatusLabel($availableStatus)) ?>
                                                    </option>
                                                <?php endforeach; ?>

                                            </select>

                                            <label>
                                                <?= e(languageText(
                                                    "Reason (required for On Hold / Cancelled)",
                                                    "কারণ (স্থগিত / বাতিলের ক্ষেত্রে আবশ্যক)"
                                                )) ?>
                                            </label>

                                            <textarea
                                                name="status_reason"
                                                class="status-reason"
                                                maxlength="2000"
                                                placeholder="<?= e(languageText(
                                                    "Explain payment issue, customer issue or cancellation reason...",
                                                    "পেমেন্ট সমস্যা, গ্রাহকের সমস্যা অথবা বাতিলের কারণ লিখুন..."
                                                )) ?>"
                                            ><?= e(
                                                in_array(
                                                    $currentStatus,
                                                    ["On Hold", "Cancelled"],
                                                    true
                                                )
                                                    ? $installation["status_reason"]
                                                    : ""
                                            ) ?></textarea>

                                            <button type="submit" class="update-btn">
                                                <?= e(languageText("Update Job", "কাজ আপডেট করুন")) ?>
                                            </button>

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

                <h2><?= e(languageText("No Installation Jobs Found", "কোনো ইনস্টলেশন কাজ পাওয়া যায়নি")) ?></h2>

                <p>
                    <?= e(languageText(
                        "Create your first manual installation job using the form above.",
                        "উপরের ফর্ম ব্যবহার করে আপনার প্রথম ম্যানুয়াল ইনস্টলেশন কাজ তৈরি করুন।"
                    )) ?>
                </p>

            </div>

        <?php endif; ?>

    </section>

    <!-- INSTALLATION COMPLETION HISTORY -->

    <section class="form-section">

        <h2 class="section-heading">
            <?= e(languageText(
                "Installation History & Completion Reports",
                "ইনস্টলেশন ইতিহাস ও সম্পন্ন কাজের রিপোর্ট"
            )) ?>
        </h2>

        <p class="section-description">
            <?= e(languageText(
                "Review completed installation jobs, their applicable service-charge records and completion dates. Product-based commission records are managed separately.",
                "সম্পন্ন ইনস্টলেশন কাজ, প্রযোজ্য সার্ভিস চার্জের রেকর্ড এবং সম্পন্ন হওয়ার তারিখ দেখুন। পণ্যভিত্তিক কমিশন রেকর্ড আলাদাভাবে পরিচালিত হয়।"
            )) ?>
        </p>

        <?php if (!empty($completedInstallations)): ?>

            <div class="table-wrap">

                <table>

                    <thead>
                        <tr>
                            <th><?= e(languageText("Installation ID", "ইনস্টলেশন আইডি")) ?></th>
                            <th><?= e(languageText("Order ID", "অর্ডার আইডি")) ?></th>
                            <th><?= e(languageText("Customer", "গ্রাহক")) ?></th>
                            <th><?= e(languageText("Phone", "ফোন")) ?></th>
                            <th><?= e(languageText("Address", "ঠিকানা")) ?></th>
                            <th><?= e(languageText("Installation Details", "ইনস্টলেশনের বিবরণ")) ?></th>
                            <th><?= e(languageText("Service Charge", "সার্ভিস চার্জ")) ?></th>
                            <th><?= e(languageText("Commission Record", "কমিশন রেকর্ড")) ?></th>
                            <th><?= e(languageText("Technician", "টেকনিশিয়ান")) ?></th>
                            <th><?= e(languageText("Completion Date", "সম্পন্ন হওয়ার তারিখ")) ?></th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($completedInstallations as $job): ?>

                            <?php
                            $historyServiceCharge = (float)($job["service_charge"] ?? 0);
                            ?>

                            <tr>

                                <td>#<?= (int)$job["installation_id"] ?></td>

                                <td>
                                    <?= $job["order_number"]
                                        ? "#" . (int)$job["order_number"]
                                        : e(languageText("Manual Job", "ম্যানুয়াল কাজ")) ?>
                                </td>

                                <td><?= e($job["customer_name"]) ?></td>

                                <td><?= e($job["phone"]) ?></td>

                                <td><?= nl2br(e($job["address"])) ?></td>

                                <td><?= nl2br(e($job["installation_details"])) ?></td>

                                <td>

                                    <?php if (!empty($job["order_number"])): ?>

                                        <strong>
                                            <?= e(languageText(
                                                "No separate charge",
                                                "আলাদা চার্জ নেই"
                                            )) ?>
                                        </strong>

                                    <?php else: ?>

                                        <strong>
                                            <?= e(installationMoney($historyServiceCharge)) ?>
                                        </strong>

                                        <span class="tag">
                                            <?= e(languageText(
                                                "Manual internal service-charge record",
                                                "ম্যানুয়াল অভ্যন্তরীণ সার্ভিস চার্জের রেকর্ড"
                                            )) ?>
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <?php if (!empty($job["order_number"])): ?>

                                        <?= e(languageText(
                                            "See Technician Payments for the saved commission ledger.",
                                            "সংরক্ষিত কমিশন লেজার দেখতে Technician Payments দেখুন।"
                                        )) ?>

                                    <?php else: ?>

                                        <?= e(languageText(
                                            "Manual job; product commission does not apply.",
                                            "ম্যানুয়াল কাজ; পণ্যের কমিশন প্রযোজ্য নয়।"
                                        )) ?>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= e($job["technician_name"] ?? languageText("Not assigned", "নির্ধারিত নয়")) ?>
                                </td>

                                <td>
                                    <strong>
                                        <?= e(installationDate($job["completed_at"])) ?>
                                    </strong>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php else: ?>

            <div class="empty">

                <h3>
                    <?= e(languageText("No Completed Installations Yet", "এখনো কোনো ইনস্টলেশন সম্পন্ন হয়নি")) ?>
                </h3>

                <p>
                    <?= e(languageText(
                        "Completed installation reports will appear here.",
                        "সম্পন্ন হওয়া ইনস্টলেশনের রিপোর্ট এখানে দেখা যাবে।"
                    )) ?>
                </p>

            </div>

        <?php endif; ?>

    </section>

</main>

<footer>
    &copy; <?= date("Y") ?> SolarMan.
    <?= e(languageText("Admin Installation Management.", "অ্যাডমিন ইনস্টলেশন ব্যবস্থাপনা।")) ?>
</footer>

<script>
document.querySelectorAll(".admin-status-select").forEach(function(select) {

    const form = select.closest("form");
    const reasonField = form.querySelector(".status-reason");

    function updateReasonRequirement() {

        const needsReason = (
            select.value === "On Hold" ||
            select.value === "Cancelled"
        );

        reasonField.required = needsReason;

        if (needsReason) {

            reasonField.placeholder = <?= json_encode(
                languageText(
                    "Please explain why this job is being put On Hold or Cancelled.",
                    "কাজটি স্থগিত বা বাতিল করার কারণ লিখুন।"
                ),
                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
            ) ?>;

        } else {

            reasonField.placeholder = <?= json_encode(
                languageText(
                    "Reason is required only for On Hold or Cancelled.",
                    "শুধুমাত্র স্থগিত বা বাতিল করার ক্ষেত্রে কারণ উল্লেখ করতে হবে।"
                ),
                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
            ) ?>;
        }
    }

    select.addEventListener("change", updateReasonRequirement);

    updateReasonRequirement();

});
</script>

</body>
</html>
