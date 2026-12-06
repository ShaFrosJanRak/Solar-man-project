<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/notifications.php";
require_once __DIR__ . "/../includes/technician_commission.php";

// ---------------------------------------------------------
// Validate logged-in customer
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT
);

if ($userId === false || $userId === null || $userId < 1) {
    http_response_code(403);
    exit("Unauthorized access.");
}

$userId = (int)$userId;

// ---------------------------------------------------------
// Redirect helper
// ---------------------------------------------------------

function customerInstallationRedirect(string $result): never
{
    global $lang;

    header(
        "Location: my_orders.php?lang=" .
        rawurlencode($lang) .
        "&installation_confirmation=" .
        rawurlencode($result)
    );

    exit;
}

// ---------------------------------------------------------
// Only POST requests are allowed
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header(
        "Location: my_orders.php?lang=" .
        rawurlencode($lang)
    );
    exit;
}

// ---------------------------------------------------------
// Validate order ID
// ---------------------------------------------------------

$orderId = filter_input(
    INPUT_POST,
    "order_id",
    FILTER_VALIDATE_INT
);

if (!$orderId || $orderId < 1) {
    customerInstallationRedirect("invalid");
}

$orderId = (int)$orderId;

// ---------------------------------------------------------
// Validate CSRF token
// ---------------------------------------------------------

$submittedToken = $_POST["customer_installation_csrf"] ?? "";
$sessionToken = $_SESSION["customer_installation_csrf"] ?? "";

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === "" ||
    !hash_equals($sessionToken, $submittedToken)
) {
    customerInstallationRedirect("security_error");
}

// ---------------------------------------------------------
// Confirm installation
// ---------------------------------------------------------

try {

    $pdo->beginTransaction();

    // -----------------------------------------------------
    // Lock the customer's order FIRST.
    //
    // This establishes the same order-first locking sequence
    // used by the payment and installation workflows.
    //
    // It also verifies that the order belongs to this user.
    // -----------------------------------------------------

    $orderStmt = $pdo->prepare("
        SELECT
            id,
            user_id
        FROM orders
        WHERE id = ?
        AND user_id = ?
        LIMIT 1
        FOR UPDATE
    ");

    $orderStmt->execute([
        $orderId,
        $userId
    ]);

    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        $pdo->rollBack();
        customerInstallationRedirect("not_found");
    }

    // -----------------------------------------------------
    // Lock the installation SECOND.
    //
    // Only an installation linked to the verified customer
    // order can be confirmed.
    // -----------------------------------------------------

    $installationStmt = $pdo->prepare("
        SELECT
            id,
            order_id,
            technician_id,
            status,
            customer_confirmed_at
        FROM installations
        WHERE order_id = ?
        LIMIT 1
        FOR UPDATE
    ");

    $installationStmt->execute([$orderId]);

    $installation = $installationStmt->fetch(PDO::FETCH_ASSOC);

    if (!$installation) {
        $pdo->rollBack();
        customerInstallationRedirect("not_found");
    }

    // -----------------------------------------------------
    // Only completed installations can be confirmed.
    // -----------------------------------------------------

    if ($installation["status"] !== "Completed") {
        $pdo->rollBack();
        customerInstallationRedirect("not_completed");
    }

    // -----------------------------------------------------
    // Prevent duplicate customer confirmation.
    // -----------------------------------------------------

    if (!empty($installation["customer_confirmed_at"])) {
        $pdo->rollBack();
        customerInstallationRedirect("already_confirmed");
    }

    // -----------------------------------------------------
    // Save customer confirmation.
    // -----------------------------------------------------

    $installationId = (int)$installation["id"];

    $confirmStmt = $pdo->prepare("
        UPDATE installations
        SET
            customer_confirmed_at = NOW(),
            updated_at = NOW()
        WHERE id = ?
        AND order_id = ?
        AND status = 'Completed'
        AND customer_confirmed_at IS NULL
    ");

    $confirmStmt->execute([
        $installationId,
        $orderId
    ]);

    if ($confirmStmt->rowCount() !== 1) {
        $pdo->rollBack();
        customerInstallationRedirect("already_confirmed");
    }

    // -----------------------------------------------------
    // Synchronize technician commission eligibility.
    //
    // The shared helper checks:
    // 1. Installation is Completed.
    // 2. Customer confirmation is saved.
    // 3. A linked product order exists.
    // 4. Full product payment is verified.
    // 5. A technician is assigned.
    //
    // Eligible commission remains Pending for admin approval.
    // This does not approve or pay the technician.
    // -----------------------------------------------------

    solarmanSyncTechnicianCommission(
        $pdo,
        $installationId
    );

    // -----------------------------------------------------
    // Notify assigned technician.
    // -----------------------------------------------------

    $technicianId = (int)($installation["technician_id"] ?? 0);

    if ($technicianId > 0) {

        solarmanCreateNotification(
            $pdo,
            $technicianId,
            "installation_customer_confirmed",
            "Customer confirmed installation completion",
            "The customer has confirmed that installation is complete. Your commission will be available for admin review after full product payment is verified.",
            "/SolarMan/technician/my_earnings.php"
        );
    }

    // -----------------------------------------------------
    // Notify administrators.
    // -----------------------------------------------------

    solarmanNotifyAdmins(
        $pdo,
        "installation_customer_confirmed",
        "Customer confirmed installation",
        "Customer #" . $userId .
            " confirmed installation #" . $installationId . ".",
        "/SolarMan/admin/manage_installations.php"
    );

    // -----------------------------------------------------
    // Commit confirmation, commission synchronization,
    // and notifications together.
    // -----------------------------------------------------

    $pdo->commit();

    // -----------------------------------------------------
    // Rotate CSRF token after successful confirmation.
    // -----------------------------------------------------

    $_SESSION["customer_installation_csrf"] = bin2hex(
        random_bytes(32)
    );

    // Commission, if eligible, is still Pending admin approval.
    customerInstallationRedirect("success");

} catch (Throwable $exception) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        "SolarMan Customer Installation Confirmation Error: " .
        $exception->getMessage()
    );

    customerInstallationRedirect("error");
}