<?php

declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

if (function_exists("requireActiveAccount")) {
    requireActiveAccount();
}

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Customer validation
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

function technicianReviewText(
    string $english,
    string $bangla
): string {
    return languageText($english, $bangla);
}

function technicianReviewRedirect(string $result, int $installationId): never
{
    global $lang;

    header(
        "Location: write_technician_review.php?installation_id=" .
        $installationId .
        "&lang=" . rawurlencode($lang) .
        "&result=" . rawurlencode($result)
    );

    exit;
}

// ---------------------------------------------------------
// Validate installation ID
// ---------------------------------------------------------

$installationId = filter_input(
    INPUT_GET,
    "installation_id",
    FILTER_VALIDATE_INT
);

if (
    ($_SERVER["REQUEST_METHOD"] === "POST") &&
    isset($_POST["installation_id"])
) {
    $installationId = filter_var(
        $_POST["installation_id"],
        FILTER_VALIDATE_INT
    );
}

if (
    $installationId === false ||
    $installationId === null ||
    $installationId < 1
) {
    http_response_code(400);
    exit(
        technicianReviewText(
            "Invalid installation.",
            "ইনস্টলেশন আইডি সঠিক নয়।"
        )
    );
}

$installationId = (int)$installationId;

// ---------------------------------------------------------
// CSRF token
// ---------------------------------------------------------

if (
    empty($_SESSION["technician_review_csrf"]) ||
    !is_string($_SESSION["technician_review_csrf"])
) {
    $_SESSION["technician_review_csrf"] = bin2hex(
        random_bytes(32)
    );
}

$csrfToken = $_SESSION["technician_review_csrf"];

// ---------------------------------------------------------
// Submit review
// ---------------------------------------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $submittedToken = $_POST["technician_review_csrf"] ?? "";

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        technicianReviewRedirect("security_error", $installationId);
    }

    $rating = filter_var(
        $_POST["rating"] ?? null,
        FILTER_VALIDATE_INT
    );

    $reviewText = trim(
        (string)($_POST["review_text"] ?? "")
    );

    $reviewLength = function_exists("mb_strlen")
        ? mb_strlen($reviewText, "UTF-8")
        : strlen($reviewText);

    if (
        $rating === false ||
        $rating === null ||
        $rating < 1 ||
        $rating > 5
    ) {
        technicianReviewRedirect("invalid_rating", $installationId);
    }

    if ($reviewLength < 5 || $reviewLength > 2000) {
        technicianReviewRedirect("invalid_text", $installationId);
    }

    try {

        $pdo->beginTransaction();

        // -------------------------------------------------
        // Lock customer's order FIRST.
        // -------------------------------------------------

        $orderStmt = $pdo->prepare("
            SELECT
                o.id,
                o.user_id
            FROM installations i
            INNER JOIN orders o
                ON o.id = i.order_id
            WHERE i.id = ?
              AND o.user_id = ?
            LIMIT 1
        ");

        $orderStmt->execute([
            $installationId,
            $userId
        ]);

        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            $pdo->rollBack();
            technicianReviewRedirect("not_found", $installationId);
        }

        $orderId = (int)$order["id"];

        // Lock order before installation to follow the
        // project's order-first locking convention.

        $lockOrderStmt = $pdo->prepare("
            SELECT id
            FROM orders
            WHERE id = ?
              AND user_id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $lockOrderStmt->execute([
            $orderId,
            $userId
        ]);

        if (!$lockOrderStmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->rollBack();
            technicianReviewRedirect("not_found", $installationId);
        }

        // -------------------------------------------------
        // Lock and verify installation SECOND.
        // -------------------------------------------------

        $installationStmt = $pdo->prepare("
            SELECT
                id,
                order_id,
                technician_id,
                status,
                customer_confirmed_at
            FROM installations
            WHERE id = ?
              AND order_id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $installationStmt->execute([
            $installationId,
            $orderId
        ]);

        $installation = $installationStmt->fetch(PDO::FETCH_ASSOC);

        if (!$installation) {
            $pdo->rollBack();
            technicianReviewRedirect("not_found", $installationId);
        }

        $technicianId = (int)($installation["technician_id"] ?? 0);

        if (
            $installation["status"] !== "Completed" ||
            empty($installation["customer_confirmed_at"]) ||
            $technicianId < 1
        ) {
            $pdo->rollBack();
            technicianReviewRedirect("not_eligible", $installationId);
        }

        // -------------------------------------------------
        // Prevent duplicate reviews.
        // -------------------------------------------------

        $existingStmt = $pdo->prepare("
            SELECT id
            FROM technician_reviews
            WHERE installation_id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $existingStmt->execute([$installationId]);

        if ($existingStmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->rollBack();
            technicianReviewRedirect("already_reviewed", $installationId);
        }

        // -------------------------------------------------
        // Insert pending review.
        // -------------------------------------------------

        $insertStmt = $pdo->prepare("
            INSERT INTO technician_reviews (
                installation_id,
                user_id,
                technician_id,
                rating,
                review_text,
                status,
                created_at
            ) VALUES (
                ?, ?, ?, ?, ?, 'Pending', NOW()
            )
        ");

        $insertStmt->execute([
            $installationId,
            $userId,
            $technicianId,
            $rating,
            $reviewText
        ]);

        $pdo->commit();

        // Rotate token after successful submission.

        $_SESSION["technician_review_csrf"] = bin2hex(
            random_bytes(32)
        );

        technicianReviewRedirect("success", $installationId);

    } catch (PDOException $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // Also handle a duplicate-key race safely.

        if ($exception->getCode() === "23000") {
            technicianReviewRedirect("already_reviewed", $installationId);
        }

        error_log(
            "SolarMan Technician Review Submission Error: " .
            $exception->getMessage()
        );

        technicianReviewRedirect("error", $installationId);

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            "SolarMan Technician Review Error: " .
            $exception->getMessage()
        );

        technicianReviewRedirect("error", $installationId);
    }
}

// ---------------------------------------------------------
// Load installation and technician information
// ---------------------------------------------------------

try {

    $stmt = $pdo->prepare("
        SELECT
            i.id AS installation_id,
            i.order_id,
            i.technician_id,
            i.status AS installation_status,
            i.customer_confirmed_at,
            u.full_name AS technician_name
        FROM installations i
        INNER JOIN orders o
            ON o.id = i.order_id
        LEFT JOIN users u
            ON u.id = i.technician_id
        WHERE i.id = ?
          AND o.user_id = ?
        LIMIT 1
    ");

    $stmt->execute([
        $installationId,
        $userId
    ]);

    $installation = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$installation) {
        http_response_code(404);
        exit(
            technicianReviewText(
                "Installation not found.",
                "ইনস্টলেশন খুঁজে পাওয়া যায়নি।"
            )
        );
    }

    // Check whether this installation already has a review.

    $reviewStmt = $pdo->prepare("
        SELECT
            id,
            rating,
            review_text,
            status,
            created_at
        FROM technician_reviews
        WHERE installation_id = ?
          AND user_id = ?
        LIMIT 1
    ");

    $reviewStmt->execute([
        $installationId,
        $userId
    ]);

    $existingReview = $reviewStmt->fetch(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log(
        "SolarMan Technician Review Loading Error: " .
        $exception->getMessage()
    );

    http_response_code(500);
    exit(
        technicianReviewText(
            "Unable to load the review page.",
            "রিভিউ পেজ লোড করা যাচ্ছে না।"
        )
    );
}

// ---------------------------------------------------------
// Eligibility
// ---------------------------------------------------------

$technicianId = (int)($installation["technician_id"] ?? 0);

$isEligible = (
    $installation["installation_status"] === "Completed" &&
    !empty($installation["customer_confirmed_at"]) &&
    $technicianId > 0
);

// ---------------------------------------------------------
// Flash messages
// ---------------------------------------------------------

$result = $_GET["result"] ?? "";

$flashMessage = "";
$flashClass = "info";

if (is_string($result)) {

    $messages = [
        "success" => [
            "Your technician review was submitted successfully. It is waiting for admin approval.",
            "আপনার টেকনিশিয়ান রিভিউ সফলভাবে জমা হয়েছে। এটি অ্যাডমিনের অনুমোদনের অপেক্ষায় রয়েছে।",
            "success"
        ],
        "already_reviewed" => [
            "You have already submitted a review for this installation.",
            "আপনি এই ইনস্টলেশনের জন্য ইতোমধ্যে একটি রিভিউ জমা দিয়েছেন।",
            "warning"
        ],
        "not_eligible" => [
            "You can review the technician only after the installation is completed and customer-confirmed.",
            "ইনস্টলেশন সম্পন্ন এবং গ্রাহক কর্তৃক নিশ্চিত হওয়ার পরেই আপনি টেকনিশিয়ানকে রিভিউ দিতে পারবেন।",
            "warning"
        ],
        "not_found" => [
            "The installation was not found or does not belong to your account.",
            "ইনস্টলেশনটি পাওয়া যায়নি অথবা এটি আপনার অ্যাকাউন্টের নয়।",
            "error"
        ],
        "invalid_rating" => [
            "Please select a valid rating between 1 and 5 stars.",
            "অনুগ্রহ করে ১ থেকে ৫ তারকার মধ্যে একটি সঠিক রেটিং নির্বাচন করুন।",
            "warning"
        ],
        "invalid_text" => [
            "Your review must contain between 5 and 2,000 characters.",
            "আপনার রিভিউতে ৫ থেকে ২,০০০ অক্ষর থাকতে হবে।",
            "warning"
        ],
        "security_error" => [
            "Security verification failed. Please try again.",
            "নিরাপত্তা যাচাই ব্যর্থ হয়েছে। অনুগ্রহ করে আবার চেষ্টা করুন।",
            "error"
        ],
        "error" => [
            "Unable to submit your review. Please try again later.",
            "আপনার রিভিউ জমা দেওয়া যাচ্ছে না। অনুগ্রহ করে পরে আবার চেষ্টা করুন।",
            "error"
        ]
    ];

    if (isset($messages[$result])) {
        $flashMessage = technicianReviewText(
            $messages[$result][0],
            $messages[$result][1]
        );

        $flashClass = $messages[$result][2];
    }
}

// ---------------------------------------------------------
// Navigation
// ---------------------------------------------------------

$homeUrl = "/SolarMan/index.php?lang=" . rawurlencode($lang);
$dashboardUrl = "/SolarMan/user/user.php?lang=" . rawurlencode($lang);
$profileUrl = "/SolarMan/user/profile.php?lang=" . rawurlencode($lang);
$cartUrl = "/SolarMan/user/cart.php?lang=" . rawurlencode($lang);
$logoutUrl = "/SolarMan/logout.php?lang=" . rawurlencode($lang);

// ---------------------------------------------------------
// Cart count
// ---------------------------------------------------------

$cartCount = 0;

if (isset($_SESSION["cart"]) && is_array($_SESSION["cart"])) {

    foreach ($_SESSION["cart"] as $cartItem) {

        $quantity = is_array($cartItem)
            ? ($cartItem["quantity"] ?? 1)
            : $cartItem;

        if (
            is_int($quantity) ||
            (is_string($quantity) && ctype_digit($quantity))
        ) {
            $quantity = (int)$quantity;

            if ($quantity > 0) {
                $cartCount += $quantity;
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="<?= $lang === "en" ? "en" : "bn" ?>">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(technicianReviewText(
            "Review Technician",
            "টেকনিশিয়ানকে রিভিউ দিন"
        )) ?>
        | SolarMan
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
            line-height: 1.6;
        }

        .container {
            max-width: 850px;
            margin: auto;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 30px;
            padding-bottom: 15px;
            border-bottom: 1px solid #dce6df;
        }

        .logo img {
            width: 230px;
            height: 65px;
            object-fit: contain;
        }

        .nav {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: flex-end;
            gap: 17px;
        }

        .nav a {
            color: #176b43;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
        }

        .nav a:hover {
            text-decoration: underline;
        }

        .nav .logout {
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

        .language-switcher {
            display: flex;
            align-items: center;
            width: 150px;
            height: 40px;
            padding: 4px;
            border-radius: 30px;
            background: #e4ece6;
            border: 1px solid #cbd9ce;
        }

        .language-switcher a {
            display: flex;
            justify-content: center;
            align-items: center;
            width: 50%;
            height: 30px;
            border-radius: 25px;
            color: #176b43;
            font-size: 13px;
        }

        .language-switcher a.active {
            background: #176b43;
            color: white;
        }

        .heading h1 {
            margin: 0 0 5px;
            color: #176b43;
            font-size: 27px;
        }

        .heading p {
            margin: 0 0 22px;
            color: #687572;
            font-size: 14px;
        }

        .review-card {
            background: white;
            padding: 28px;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .technician-info {
            background: #f3f8f5;
            border: 1px solid #d5e7da;
            border-radius: 9px;
            padding: 18px;
            margin-bottom: 22px;
        }

        .technician-info h2 {
            margin: 0 0 8px;
            color: #176b43;
            font-size: 20px;
        }

        .technician-info p {
            margin: 5px 0;
            color: #52645a;
            font-size: 14px;
        }

        .field-label {
            display: block;
            color: #176b43;
            font-weight: bold;
            margin: 18px 0 8px;
        }

        .stars {
            display: flex;
            flex-direction: row-reverse;
            justify-content: flex-end;
            gap: 5px;
        }

        .stars input {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }

        .stars label {
            color: #cbd5ce;
            font-size: 39px;
            cursor: pointer;
            line-height: 1.2;
        }

        .stars label:hover,
        .stars label:hover ~ label,
        .stars input:checked ~ label {
            color: #f5b301;
        }

        .stars input:focus-visible + label {
            outline: 2px solid #176b43;
            outline-offset: 3px;
            border-radius: 4px;
        }

        textarea {
            width: 100%;
            min-height: 150px;
            resize: vertical;
            border: 1px solid #cbd9ce;
            border-radius: 8px;
            padding: 13px;
            font-family: Arial, sans-serif;
            font-size: 14px;
            line-height: 1.6;
        }

        textarea:focus {
            outline: none;
            border-color: #176b43;
            box-shadow: 0 0 0 3px #176b4320;
        }

        .hint {
            color: #718076;
            font-size: 12px;
            margin-top: 6px;
        }

        .submit-btn {
            display: inline-block;
            margin-top: 20px;
            padding: 12px 22px;
            border: none;
            border-radius: 7px;
            background: #176b43;
            color: white;
            font-size: 14px;
            font-weight: bold;
            cursor: pointer;
        }

        .submit-btn:hover {
            background: #267447;
        }

        .back-btn {
            display: inline-block;
            margin-top: 18px;
            color: #176b43;
            text-decoration: none;
            font-size: 14px;
            font-weight: bold;
        }

        .flash {
            padding: 13px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .success {
            background: #d4edda;
            color: #155724;
        }

        .warning {
            background: #fff3cd;
            color: #856404;
        }

        .error {
            background: #f8d7da;
            color: #721c24;
        }

        .info {
            background: #e2e8f0;
            color: #475569;
        }

        .existing-review {
            background: #f3f8f5;
            border: 1px solid #d5e7da;
            border-radius: 9px;
            padding: 20px;
        }

        .existing-review h3 {
            color: #176b43;
            margin: 0 0 10px;
        }

        .existing-review p {
            overflow-wrap: anywhere;
        }

        .existing-rating {
            color: #e0a400;
            font-size: 22px;
            letter-spacing: 2px;
        }

        footer {
            text-align: center;
            padding: 25px 10px;
            color: #718076;
            font-size: 13px;
        }

        @media (max-width: 700px) {
            body {
                padding: 15px;
            }

            .topbar {
                justify-content: center;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            .nav {
                justify-content: center;
                gap: 13px;
            }

            .nav a {
                font-size: 13px;
            }

            .heading h1 {
                font-size: 23px;
            }

            .review-card {
                padding: 19px;
            }
        }
    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>




    <?php if ($flashMessage !== ""): ?>

        <div class="flash <?= e($flashClass) ?>" role="alert">
            <?= e($flashMessage) ?>
        </div>

    <?php endif; ?>

    <section class="review-card">

        <div class="technician-info">

            <h2>
                <?= e($installation["technician_name"] ?? "Technician") ?>
            </h2>

            <p>
                <?= e(technicianReviewText("Installation ID:", "ইনস্টলেশন আইডি:")) ?>
                #<?= $installationId ?>
            </p>

            <p>
                <?= e(technicianReviewText("Order ID:", "অর্ডার আইডি:")) ?>
                #<?= (int)$installation["order_id"] ?>
            </p>

        </div>

        <?php if ($existingReview): ?>

            <div class="existing-review">

                <h3>
                    <?= e(technicianReviewText(
                        "Your Review",
                        "আপনার রিভিউ"
                    )) ?>
                </h3>

                <div class="existing-rating">
                    <?= str_repeat("★", (int)$existingReview["rating"]) ?>
                    <?= str_repeat("☆", 5 - (int)$existingReview["rating"]) ?>
                </div>

                <p><?= nl2br(e($existingReview["review_text"])) ?></p>

                <p>
                    <strong>
                        <?= e(technicianReviewText("Review Status:", "রিভিউয়ের অবস্থা:")) ?>
                    </strong>
                    <?= e(technicianReviewText(
                        (string)$existingReview["status"],
                        $existingReview["status"] === "Approved"
                            ? "অনুমোদিত"
                            : (
                                $existingReview["status"] === "Rejected"
                                    ? "বাতিল"
                                    : "অপেক্ষমাণ"
                            )
                    )) ?>
                </p>

                <p>
                    <?= e(technicianReviewText(
                        "You have already submitted your review for this installation.",
                        "আপনি এই ইনস্টলেশনের জন্য ইতোমধ্যে রিভিউ জমা দিয়েছেন।"
                    )) ?>
                </p>

            </div>

        <?php elseif (!$isEligible): ?>

            <div class="flash warning">

                <?= e(technicianReviewText(
                    "You can submit a technician review only after your installation is completed and you have confirmed it.",
                    "ইনস্টলেশন সম্পন্ন এবং আপনি নিশ্চিত করার পরেই টেকনিশিয়ানকে রিভিউ দিতে পারবেন।"
                )) ?>

            </div>

        <?php else: ?>

            <form method="POST" action="write_technician_review.php?lang=<?= e(rawurlencode($lang)) ?>">

                <input
                    type="hidden"
                    name="installation_id"
                    value="<?= $installationId ?>"
                >

                <input
                    type="hidden"
                    name="technician_review_csrf"
                    value="<?= e($csrfToken) ?>"
                >

                <label class="field-label">
                    <?= e(technicianReviewText(
                        "Your Rating",
                        "আপনার রেটিং"
                    )) ?>
                </label>

                <div class="stars" role="radiogroup" aria-label="Select rating">

                    <?php for ($star = 5; $star >= 1; $star--): ?>

                        <input
                            type="radio"
                            id="rating-<?= $star ?>"
                            name="rating"
                            value="<?= $star ?>"
                            required
                        >

                        <label
                            for="rating-<?= $star ?>"
                            title="<?= $star ?> stars"
                        >★</label>

                    <?php endfor; ?>

                </div>

                <label class="field-label" for="review_text">
                    <?= e(technicianReviewText(
                        "Write Your Review",
                        "আপনার রিভিউ লিখুন"
                    )) ?>
                </label>

                <textarea
                    id="review_text"
                    name="review_text"
                    minlength="5"
                    maxlength="2000"
                    required
                    placeholder="<?= e(technicianReviewText(
                        "Describe your experience with the technician...",
                        "টেকনিশিয়ানের সাথে আপনার অভিজ্ঞতা লিখুন..."
                    )) ?>"
                ></textarea>

                <p class="hint">
                    <?= e(technicianReviewText(
                        "Minimum 5 characters and maximum 2,000 characters.",
                        "সর্বনিম্ন ৫ এবং সর্বোচ্চ ২,০০০ অক্ষর লিখুন।"
                    )) ?>
                </p>

                <button type="submit" class="submit-btn">
                    ★
                    <?= e(technicianReviewText(
                        "Submit Review",
                        "রিভিউ জমা দিন"
                    )) ?>
                </button>

            </form>

        <?php endif; ?>

        <a href="my_orders.php?lang=<?= e(rawurlencode($lang)) ?>" class="back-btn">
            ←
            <?= e(technicianReviewText(
                "Back to My Orders",
                "আমার অর্ডারে ফিরে যান"
            )) ?>
        </a>

    </section>

</main>

<footer>
    &copy; <?= date("Y") ?> SolarMan.
    <?= e(technicianReviewText(
        "Solar Plant Installation and Management System",
        "সোলার প্ল্যান্ট স্থাপন ও ব্যবস্থাপনা সিস্টেম"
    )) ?>
</footer>

</body>
</html>

