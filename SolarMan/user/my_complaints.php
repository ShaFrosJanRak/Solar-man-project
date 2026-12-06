<?php
declare(strict_types=1);

require_once __DIR__ . "/../includes/auth.php";
requireRole("user");

require_once __DIR__ . "/../includes/language.php";
require_once __DIR__ . "/../includes/db.php";

// ---------------------------------------------------------
// Translation helper
// ---------------------------------------------------------

function complaintText(string $key, string $english, string $bangla): string
{
    return languageText($english, $bangla);
}

// ---------------------------------------------------------
// Validate logged-in customer
// ---------------------------------------------------------

$userId = filter_var(
    $_SESSION["user_id"] ?? null,
    FILTER_VALIDATE_INT
);

if ($userId === false || $userId === null || $userId < 1) {
    http_response_code(403);
    exit(complaintText(
        "unauthorized",
        "Unauthorized access.",
        "অননুমোদিত প্রবেশ।"
    ));
}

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
// Complaint status styling
// ---------------------------------------------------------

function complaintStatusClass($status): string
{
    switch ($status) {
        case "Pending":
            return "pending";

        case "Under Review":
            return "review";

        case "Resolved":
            return "resolved";

        case "Rejected":
            return "rejected";

        default:
            return "unknown";
    }
}

// ---------------------------------------------------------
// Complaint status translation
// ---------------------------------------------------------

function complaintStatusLabel($status): string
{
    switch ($status) {
        case "Pending":
            return complaintText(
                "pending",
                "Pending",
                "অপেক্ষমাণ"
            );

        case "Under Review":
            return complaintText(
                "under_review",
                "Under Review",
                "পর্যালোচনাধীন"
            );

        case "Resolved":
            return complaintText(
                "resolved",
                "Resolved",
                "সমাধান করা হয়েছে"
            );

        case "Rejected":
            return complaintText(
                "rejected",
                "Rejected",
                "প্রত্যাখ্যাত"
            );

        default:
            return complaintText(
                "unknown",
                "Unknown",
                "অজানা"
            );
    }
}

// ---------------------------------------------------------
// Format date safely
// ---------------------------------------------------------

function complaintDate($date): string
{
    if (!is_string($date) || trim($date) === "") {
        return complaintText(
            "not_available",
            "Not available",
            "পাওয়া যায়নি"
        );
    }

    $timestamp = strtotime($date);

    return $timestamp !== false
        ? date("d M Y, h:i A", $timestamp)
        : complaintText(
            "not_available",
            "Not available",
            "পাওয়া যায়নি"
        );
}

// ---------------------------------------------------------
// Calculate dynamic cart count
// ---------------------------------------------------------

$cartCount = 0;

if (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"])) {

    foreach ($_SESSION["cart"] as $cartItem) {

        $quantity = is_array($cartItem)
            ? ($cartItem["quantity"] ?? 0)
            : $cartItem;

        $quantity = filter_var(
            $quantity,
            FILTER_VALIDATE_INT
        );

        if (
            $quantity !== false &&
            $quantity !== null &&
            $quantity > 0
        ) {
            $cartCount += $quantity;
        }
    }
}

// ---------------------------------------------------------
// Initialize statistics
// ---------------------------------------------------------

$complaints = [];
$databaseError = "";

$totalComplaints = 0;
$pendingCount = 0;
$reviewCount = 0;
$resolvedCount = 0;
$rejectedCount = 0;

// ---------------------------------------------------------
// Fetch only complaints belonging to this customer
// ---------------------------------------------------------

try {

    $stmt = $pdo->prepare("
        SELECT
            c.complaint_id,
            c.user_id,
            c.technician_id,
            c.installation_id,
            c.subject,
            c.complaint_message,
            c.status,
            c.admin_response,
            c.created_at,
            c.updated_at
        FROM complaints c
        WHERE c.user_id = ?
        ORDER BY
            c.created_at DESC,
            c.complaint_id DESC
    ");

    $stmt->execute([$userId]);

    $complaints = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalComplaints = count($complaints);

    foreach ($complaints as $complaint) {

        switch ($complaint["status"] ?? "") {

            case "Pending":
                $pendingCount++;
                break;

            case "Under Review":
                $reviewCount++;
                break;

            case "Resolved":
                $resolvedCount++;
                break;

            case "Rejected":
                $rejectedCount++;
                break;
        }
    }

} catch (Throwable $exception) {

    error_log(
        "SolarMan My Complaints Error: " .
        $exception->getMessage()
    );

    $databaseError = complaintText(
        "complaints_load_error",
        "Unable to load your complaints right now. Please try again later.",
        "এই মুহূর্তে আপনার অভিযোগগুলো লোড করা যাচ্ছে না। অনুগ্রহ করে পরে আবার চেষ্টা করুন।"
    );
}

// ---------------------------------------------------------
// Customer navigation
// ---------------------------------------------------------

$languageQuery = "?lang=" . rawurlencode($lang);

$homeUrl = "/SolarMan/index.php" . $languageQuery;
$dashboardUrl = "/SolarMan/user/user.php" . $languageQuery;
$profileUrl = "/SolarMan/user/profile.php" . $languageQuery;
$cartUrl = "/SolarMan/user/cart.php" . $languageQuery;
$logoutUrl = "/SolarMan/logout.php" . $languageQuery;

$submitComplaintUrl = "/SolarMan/user/submit_complaint.php" . $languageQuery;

$htmlLang = $lang === "en" ? "en" : "bn";

?>

<!DOCTYPE html>
<html lang="<?= e($htmlLang) ?>">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        <?= e(complaintText(
            "my_complaints_title",
            "My Complaints | SolarMan",
            "আমার অভিযোগসমূহ | SolarMan"
        )) ?>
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
        }

        .container {
            max-width: 1150px;
            margin: auto;
        }

        /* -------------------------------------------------
           Standard customer header
        ------------------------------------------------- */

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
        }

        .header-right a:hover {
            color: #267447;
            text-decoration: underline;
        }

        .header-right .logout {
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

        /* -------------------------------------------------
           Standard sliding language switcher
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

        /* -------------------------------------------------
           Page heading
        ------------------------------------------------- */

        .page-heading {
            margin-bottom: 20px;
        }

        .page-heading h1 {
            margin: 0;
            color: #176b43;
            font-size: 27px;
        }

        .page-heading p {
            color: #68776d;
            margin-top: 6px;
            line-height: 1.6;
        }

        /* -------------------------------------------------
           Statistics
        ------------------------------------------------- */

        .stats {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fff;
            padding: 18px;
            border-radius: 10px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .stat-card span {
            display: block;
            font-size: 13px;
            color: #718076;
        }

        .stat-card strong {
            display: block;
            font-size: 27px;
            margin-top: 5px;
            color: #176b43;
        }

        /* -------------------------------------------------
           Complaint cards
        ------------------------------------------------- */

        .complaint-card {
            background: #fff;
            border-radius: 12px;
            padding: 24px;
            margin-bottom: 20px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .complaint-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 12px;
            border-bottom: 1px solid #e7ece8;
            padding-bottom: 15px;
            margin-bottom: 18px;
        }

        .complaint-header h2 {
            color: #176b43;
            font-size: 19px;
            margin: 0;
            overflow-wrap: anywhere;
        }

        .complaint-id {
            color: #718076;
            font-size: 13px;
            margin-top: 5px;
        }

        /* -------------------------------------------------
           Status badges
        ------------------------------------------------- */

        .status {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .pending {
            background: #fff3d6;
            color: #8a5b00;
        }

        .review {
            background: #e5efff;
            color: #2457a6;
        }

        .resolved {
            background: #e1f5e8;
            color: #176b43;
        }

        .rejected {
            background: #ffe5e5;
            color: #b42318;
        }

        .unknown {
            background: #eee;
            color: #555;
        }

        /* -------------------------------------------------
           Complaint details
        ------------------------------------------------- */

        .details-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 18px;
        }

        .detail {
            background: #f7f9f7;
            padding: 12px;
            border-radius: 7px;
            min-width: 0;
        }

        .detail span {
            display: block;
            color: #718076;
            font-size: 12px;
            margin-bottom: 4px;
        }

        .detail strong {
            color: #304638;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .section-title {
            font-size: 14px;
            color: #176b43;
            margin: 18px 0 7px;
        }

        .complaint-text {
            background: #f7f9f7;
            padding: 14px;
            border-radius: 7px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            font-size: 14px;
            line-height: 1.7;
        }

        .admin-response {
            background: #eaf5ee;
            border-left: 4px solid #176b43;
            padding: 14px;
            border-radius: 6px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            font-size: 14px;
            line-height: 1.7;
        }

        .no-response {
            color: #7b887f;
            font-size: 13px;
            font-style: italic;
        }

        /* -------------------------------------------------
           Empty and error states
        ------------------------------------------------- */

        .empty-state {
            background: #fff;
            padding: 45px 20px;
            text-align: center;
            border-radius: 12px;
            box-shadow: 0 3px 12px #0000000d;
        }

        .empty-state h2 {
            color: #176b43;
        }

        .empty-state p {
            color: #718076;
            line-height: 1.6;
        }

        .primary-btn {
            display: inline-block;
            background: #176b43;
            color: #fff;
            text-decoration: none;
            padding: 11px 18px;
            border-radius: 7px;
            font-weight: bold;
            margin-top: 12px;
        }

        .primary-btn:hover {
            background: #267447;
        }

        .error-message {
            background: #fff0f0;
            color: #b42318;
            padding: 15px;
            border-radius: 8px;
            border: 1px solid #f1c1c1;
            line-height: 1.6;
        }

        .submit-another {
            text-align: center;
            margin: 25px 0;
        }

        footer {
            text-align: center;
            padding: 25px 10px;
            color: #718076;
            font-size: 13px;
        }

        /* -------------------------------------------------
           Responsive design
        ------------------------------------------------- */

        @media (max-width: 850px) {

            .stats {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

        }

        @media (max-width: 700px) {

            body {
                padding: 15px;
            }

            .topbar {
                justify-content: center;
                text-align: center;
            }

            .logo img {
                width: 180px;
                height: 55px;
            }

            .header-right {
                justify-content: center;
                gap: 14px;
            }

            .stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 10px;
            }

            .details-grid {
                grid-template-columns: 1fr;
            }

            .complaint-card {
                padding: 17px;
            }

            .page-heading h1 {
                font-size: 23px;
            }

        }

    </style>


</head>

<body>



<div class="container">

    <!-- STANDARD CUSTOMER HEADER -->

    <?php require_once __DIR__ . "/../includes/navigation.php"; ?>

    <!-- Page Heading -->



    <?php if ($databaseError !== ""): ?>

        <div class="error-message" role="alert">
            <?= e($databaseError) ?>
        </div>

    <?php else: ?>

        <!-- Complaint Statistics -->

        <section class="stats">

            <div class="stat-card">
                <span>
                    <?= e(complaintText(
                        "total_complaints",
                        "Total Complaints",
                        "মোট অভিযোগ"
                    )) ?>
                </span>
                <strong><?= (int)$totalComplaints ?></strong>
            </div>

            <div class="stat-card">
                <span>
                    <?= e(complaintText(
                        "pending",
                        "Pending",
                        "অপেক্ষমাণ"
                    )) ?>
                </span>
                <strong><?= (int)$pendingCount ?></strong>
            </div>

            <div class="stat-card">
                <span>
                    <?= e(complaintText(
                        "under_review",
                        "Under Review",
                        "পর্যালোচনাধীন"
                    )) ?>
                </span>
                <strong><?= (int)$reviewCount ?></strong>
            </div>

            <div class="stat-card">
                <span>
                    <?= e(complaintText(
                        "resolved",
                        "Resolved",
                        "সমাধান করা হয়েছে"
                    )) ?>
                </span>
                <strong><?= (int)$resolvedCount ?></strong>
            </div>

            <div class="stat-card">
                <span>
                    <?= e(complaintText(
                        "rejected",
                        "Rejected",
                        "প্রত্যাখ্যাত"
                    )) ?>
                </span>
                <strong><?= (int)$rejectedCount ?></strong>
            </div>

        </section>

        <?php if (empty($complaints)): ?>

            <!-- Empty State -->

            <section class="empty-state">

                <h2>
                    <?= e(complaintText(
                        "no_complaints_yet",
                        "No Complaints Yet",
                        "এখনো কোনো অভিযোগ নেই"
                    )) ?>
                </h2>

                <p>
                    <?= e(complaintText(
                        "no_complaints_description",
                        "You have not submitted any technician complaints.",
                        "আপনি এখনো টেকনিশিয়ান সম্পর্কিত কোনো অভিযোগ জমা দেননি।"
                    )) ?>
                </p>

                <a
                    href="<?= e($submitComplaintUrl) ?>"
                    class="primary-btn"
                >
                    <?= e(complaintText(
                        "submit_complaint",
                        "Submit a Complaint",
                        "অভিযোগ জমা দিন"
                    )) ?>
                </a>

            </section>

        <?php else: ?>

            <!-- Complaint List -->

            <?php foreach ($complaints as $complaint): ?>

                <article class="complaint-card">

                    <div class="complaint-header">

                        <div>

                            <h2>
                                <?= e($complaint["subject"]) ?>
                            </h2>

                            <div class="complaint-id">
                                <?= e(complaintText(
                                    "complaint_number",
                                    "Complaint #",
                                    "অভিযোগ নং #"
                                )) ?>
                                <?= (int)$complaint["complaint_id"] ?>
                            </div>

                        </div>

                        <span class="status <?= e(
                            complaintStatusClass($complaint["status"] ?? "")
                        ) ?>">
                            <?= e(complaintStatusLabel(
                                $complaint["status"] ?? ""
                            )) ?>
                        </span>

                    </div>

                    <!-- Complaint Details -->

                    <div class="details-grid">

                        <div class="detail">

                            <span>
                                <?= e(complaintText(
                                    "installation_id",
                                    "Installation ID",
                                    "ইনস্টলেশন আইডি"
                                )) ?>
                            </span>

                            <strong>

                                <?php if (!empty($complaint["installation_id"])): ?>

                                    #<?= (int)$complaint["installation_id"] ?>

                                <?php else: ?>

                                    <?= e(complaintText(
                                        "not_linked",
                                        "Not linked",
                                        "সংযুক্ত নয়"
                                    )) ?>

                                <?php endif; ?>

                            </strong>

                        </div>

                        <div class="detail">

                            <span>
                                <?= e(complaintText(
                                    "assigned_technician",
                                    "Assigned Technician",
                                    "নির্ধারিত টেকনিশিয়ান"
                                )) ?>
                            </span>

                            <strong>

                                <?php if (!empty($complaint["technician_id"])): ?>

                                    <?= e(complaintText(
                                        "technician_number",
                                        "Technician #",
                                        "টেকনিশিয়ান #"
                                    )) ?>
                                    <?= (int)$complaint["technician_id"] ?>

                                <?php else: ?>

                                    <?= e(complaintText(
                                        "not_assigned",
                                        "Not assigned",
                                        "নির্ধারণ করা হয়নি"
                                    )) ?>

                                <?php endif; ?>

                            </strong>

                        </div>

                        <div class="detail">

                            <span>
                                <?= e(complaintText(
                                    "submitted_on",
                                    "Submitted On",
                                    "জমা দেওয়ার তারিখ"
                                )) ?>
                            </span>

                            <strong>
                                <?= e(complaintDate(
                                    $complaint["created_at"] ?? null
                                )) ?>
                            </strong>

                        </div>

                        <div class="detail">

                            <span>
                                <?= e(complaintText(
                                    "last_updated",
                                    "Last Updated",
                                    "সর্বশেষ আপডেট"
                                )) ?>
                            </span>

                            <strong>
                                <?= e(complaintDate(
                                    $complaint["updated_at"] ?? null
                                )) ?>
                            </strong>

                        </div>

                    </div>

                    <!-- Customer Complaint -->

                    <h3 class="section-title">
                        <?= e(complaintText(
                            "your_complaint",
                            "Your Complaint",
                            "আপনার অভিযোগ"
                        )) ?>
                    </h3>

                    <div class="complaint-text"><?= e(
                        $complaint["complaint_message"]
                    ) ?></div>

                    <!-- Administrator Response -->

                    <h3 class="section-title">
                        <?= e(complaintText(
                            "administrator_response",
                            "Administrator Response",
                            "অ্যাডমিনের উত্তর"
                        )) ?>
                    </h3>

                    <?php if (!empty($complaint["admin_response"])): ?>

                        <div class="admin-response"><?= e(
                            $complaint["admin_response"]
                        ) ?></div>

                    <?php else: ?>

                        <p class="no-response">
                            <?= e(complaintText(
                                "no_admin_response",
                                "No administrator response yet. Please check again later.",
                                "এখনো অ্যাডমিনের কোনো উত্তর পাওয়া যায়নি। অনুগ্রহ করে পরে আবার দেখুন।"
                            )) ?>
                        </p>

                    <?php endif; ?>

                </article>

            <?php endforeach; ?>

            <!-- Submit Another Complaint -->

            <div class="submit-another">

                <a
                    href="<?= e($submitComplaintUrl) ?>"
                    class="primary-btn"
                >
                    <?= e(complaintText(
                        "submit_another_complaint",
                        "Submit Another Complaint",
                        "আরেকটি অভিযোগ জমা দিন"
                    )) ?>
                </a>

            </div>

        <?php endif; ?>

    <?php endif; ?>

</div>

<footer>
    &copy; <?= date("Y") ?> SolarMan.
    <?= e(complaintText(
        "solar_system_footer",
        "Solar Plant Installation and Management System.",
        "সোলার প্ল্যান্ট ইনস্টলেশন ও ব্যবস্থাপনা সিস্টেম।"
    )) ?>
</footer>

<!-- =====================================================
     FLOATING SOLARMAN CHATBOT
===================================================== -->

<?php require_once __DIR__ . "/../includes/chatbot.php"; ?>

</body>
</html>
