<?php
declare(strict_types=1);

require_once __DIR__ . "/security_headers.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/lead_mailer.php";
require_once __DIR__ . "/lead_automation.php";
require_once __DIR__ . "/customer_query_limits.php";
require_once __DIR__ . "/customer_validation.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = !empty($_SERVER["HTTPS"]) && strtolower($_SERVER["HTTPS"]) !== "off";
    session_set_cookie_params([
        "lifetime" => 0,
        "path" => "/",
        "secure" => $isHttps,
        "httponly" => true,
        "samesite" => "Lax",
    ]);
    session_start();
}

const CUSTOMER_LOGIN_URL = "customer_login.html";

function cd_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function cd_redirect(string $url): void
{
    header("Location: " . $url);
    exit();
}

function cd_set_flash(string $type, string $message): void
{
    $_SESSION["customer_dashboard_flash"] = ["type" => $type, "message" => $message];
}

function cd_get_flash(): ?array
{
    if (!isset($_SESSION["customer_dashboard_flash"]) || !is_array($_SESSION["customer_dashboard_flash"])) {
        return null;
    }
    $flash = $_SESSION["customer_dashboard_flash"];
    unset($_SESSION["customer_dashboard_flash"]);
    return $flash;
}

function cd_end_session(): void
{
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), "", [
            "expires" => time() - 42000,
            "path" => $cookie["path"],
            "domain" => $cookie["domain"],
            "secure" => $cookie["secure"],
            "httponly" => $cookie["httponly"],
            "samesite" => $cookie["samesite"] ?: "Lax",
        ]);
    }
    session_destroy();
}

function cd_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $parts = array_values(array_filter($parts, static fn(string $p): bool => $p !== ""));
    if (!$parts) {
        return "CU";
    }
    if (count($parts) === 1) {
        return mb_strtoupper(mb_substr($parts[0], 0, 2, "UTF-8"), "UTF-8");
    }
    return mb_strtoupper(
        mb_substr($parts[0], 0, 1, "UTF-8") .
        mb_substr($parts[count($parts) - 1], 0, 1, "UTF-8"),
        "UTF-8"
    );
}

function cd_status_class(string $status): string
{
    return match ($status) {
        "In Review" => "status-review",
        "Contacted" => "status-contacted",
        "Completed" => "status-completed",
        "Lost" => "status-lost",
        default => "status-received",
    };
}

/**
 * Maps internal CRM lead statuses to customer-facing inquiry statuses and messages.
 * The existing customer_inquiries enum has no Lost value, so the dashboard reads
 * that terminal label from the linked CRM lead when displaying inquiry history.
 *
 * @return array{status: string, message: string}
 */
function cd_map_lead_status(string $leadStatus): array
{
    return match ($leadStatus) {
        "Contacted" => [
            "status" => "Contacted",
            "message" => "Our team has reached out regarding this inquiry.",
        ],
        "Qualified" => [
            "status" => "In Review",
            "message" => "Your inquiry is qualified and currently under review by our team.",
        ],
        "Converted" => [
            "status" => "Completed",
            "message" => "Great news! This inquiry has moved forward and been marked completed.",
        ],
        "Lost" => [
            "status" => "Completed",
            "message" => "This inquiry has been closed as lost by our team.",
        ],
        default => [
            "status" => "Received",
            "message" => "Your previous inquiry has been received and linked to your account.",
        ],
    };
}

/**
 * Syncs previous inquiries sent from the same verified email (in `leads`)
 * into `customer_inquiries` so they appear automatically on the dashboard.
 */
function cd_sync_email_leads(mysqli $conn, int $customerId, string $customerEmail): void
{
    $email = trim($customerEmail);
    if ($email === "") {
        return;
    }

    $leadStmt = $conn->prepare(
        "SELECT l.id, l.interest, l.details, l.source, l.status, l.assigned_to, l.created_at,
                s.name AS employee_name
         FROM leads l
         LEFT JOIN signup s ON s.id = l.assigned_to
         WHERE LOWER(l.email) = LOWER(?)
         ORDER BY l.created_at ASC, l.id ASC"
    );
    $leadStmt->bind_param("s", $email);
    $leadStmt->execute();
    $matchedLeads = $leadStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $leadStmt->close();

    if (!$matchedLeads) {
        return;
    }

    $checkStmt = $conn->prepare(
        "SELECT id, customer_id, status, lead_id, assigned_employee_id, assigned_employee_name
         FROM customer_inquiries
         WHERE lead_id = ? OR reference = ?
         LIMIT 1"
    );
    $insStmt = $conn->prepare(
        "INSERT INTO customer_inquiries
            (customer_id, lead_id, reference, title, category, timeline, budget, description, status, assigned_employee_id, assigned_employee_name, latest_update, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, 'To be confirmed', 'To be discussed', ?, ?, ?, ?, ?, ?, ?)"
    );
    $updSyncStmt = $conn->prepare(
        "UPDATE customer_inquiries
         SET lead_id = ?, status = ?, assigned_employee_id = ?, assigned_employee_name = ?, latest_update = ?, updated_at = NOW()
         WHERE id = ? AND customer_id = ?"
    );
    $updMetaStmt = $conn->prepare(
        "UPDATE customer_inquiries
         SET lead_id = ?, assigned_employee_id = ?, assigned_employee_name = ?
         WHERE id = ? AND customer_id = ?"
    );
    $addUpdateStmt = $conn->prepare(
        "INSERT INTO inquiry_updates (inquiry_id, author_type, author_name, message, created_at)
         VALUES (?, 'team', 'Speed Technolabs Team', ?, ?)"
    );

    try {
        foreach ($matchedLeads as $lead) {
            $leadId = (int) $lead["id"];
            $reference = "LEAD-" . $leadId;
            $mapped = cd_map_lead_status((string) ($lead["status"] ?? "New"));
            $mappedStatus = $mapped["status"];
            $mappedMsg = $mapped["message"];
            $agentId = $lead["assigned_to"] !== null ? (int) $lead["assigned_to"] : null;
            $agentName = ($lead["employee_name"] !== null && $lead["employee_name"] !== "") ? (string) $lead["employee_name"] : null;

            $checkStmt->bind_param("is", $leadId, $reference);
            $checkStmt->execute();
            $existing = $checkStmt->get_result()->fetch_assoc();

            if (!$existing) {
                $title = trim((string) ($lead["interest"] ?? ""));
                if ($title === "") {
                    $title = "Previous Inquiry";
                }
                $title = mb_substr($title, 0, 255, "UTF-8");

                $rawSource = trim((string) ($lead["source"] ?? ""));
                $category = ($rawSource !== "" && $rawSource !== "Unknown")
                    ? $rawSource . " Inquiry"
                    : "Previous Inquiry";
                $category = mb_substr($category, 0, 100, "UTF-8");

                $description = trim((string) ($lead["details"] ?? ""));
                if ($description === "") {
                    $description = "Inquiry originally submitted via " . $category . " with your email address.";
                }

                $createdAt = !empty($lead["created_at"]) ? (string) $lead["created_at"] : date("Y-m-d H:i:s");
                $initialMsg = $agentName !== null
                    ? $mappedMsg . " Assigned agent: " . $agentName . "."
                    : $mappedMsg;

                $insStmt->bind_param(
                    "iisssssissss",
                    $customerId,
                    $leadId,
                    $reference,
                    $title,
                    $category,
                    $description,
                    $mappedStatus,
                    $agentId,
                    $agentName,
                    $initialMsg,
                    $createdAt,
                    $createdAt
                );
                $insStmt->execute();
                $newInqId = (int) $conn->insert_id;

                $addUpdateStmt->bind_param("iss", $newInqId, $initialMsg, $createdAt);
                $addUpdateStmt->execute();
            } elseif ((int) $existing["customer_id"] === $customerId) {
                $inqId = (int) $existing["id"];
                $statusChanged = $existing["status"] !== $mappedStatus;
                $oldAgentId = $existing["assigned_employee_id"] !== null ? (int) $existing["assigned_employee_id"] : null;
                $agentChanged = $oldAgentId !== $agentId;

                if ($statusChanged || $agentChanged) {
                    $parts = [];
                    if ($agentChanged && $agentName !== null) {
                        $parts[] = "Agent {$agentName} has been assigned to your inquiry.";
                    }
                    if ($statusChanged) {
                        $parts[] = $mappedMsg;
                    }
                    $syncMsg = implode(" ", $parts) ?: $mappedMsg;
                    $nowStr = date("Y-m-d H:i:s");

                    $updSyncStmt->bind_param("isissii", $leadId, $mappedStatus, $agentId, $agentName, $syncMsg, $inqId, $customerId);
                    $updSyncStmt->execute();

                    $addUpdateStmt->bind_param("iss", $inqId, $syncMsg, $nowStr);
                    $addUpdateStmt->execute();
                } elseif ($existing["lead_id"] === null || $existing["assigned_employee_name"] !== $agentName) {
                    $updMetaStmt->bind_param("iisii", $leadId, $agentId, $agentName, $inqId, $customerId);
                    $updMetaStmt->execute();
                }
            }
        }
    } finally {
        $checkStmt->close();
        $insStmt->close();
        $updSyncStmt->close();
        $updMetaStmt->close();
        $addUpdateStmt->close();
    }
}

// Require authenticated customer session.
if (
    !isset($_SESSION["customer_id"]) ||
    !is_int($_SESSION["customer_id"]) ||
    $_SESSION["customer_id"] < 1 ||
    ($_SESSION["role"] ?? null) !== "customer"
) {
    cd_redirect(CUSTOMER_LOGIN_URL);
}

// Idle session timeout (15 minutes).
if (
    isset($_SESSION["last_activity"]) &&
    is_int($_SESSION["last_activity"]) &&
    time() - $_SESSION["last_activity"] > 900
) {
    cd_end_session();
    cd_redirect(CUSTOMER_LOGIN_URL . "?error=expired");
}
$_SESSION["last_activity"] = time();

$customerId = $_SESSION["customer_id"];
$csrfToken = csrf_get_token();

$sectionTitles = [
    "overview" => "Overview",
    "inquiries" => "My Inquiries",
    "messages" => "Agent Chat",
    "updates" => "Updates",
    "account" => "Account",
];
$tab = isset($_GET["tab"]) && is_string($_GET["tab"]) && array_key_exists($_GET["tab"], $sectionTitles)
    ? $_GET["tab"]
    : "overview";

$validStatuses = ["Received", "In Review", "Contacted", "Completed", "Lost"];
$progressStatuses = ["Received", "In Review", "Contacted", "Completed"];
$statusFilter = isset($_GET["status"]) && is_string($_GET["status"]) && in_array($_GET["status"], $validStatuses, true)
    ? $_GET["status"]
    : "All";

$searchQuery = isset($_GET["q"]) && is_string($_GET["q"]) ? trim($_GET["q"]) : "";
$viewInquiryId = (!is_array($_GET["view"] ?? null)) ? max(0, (int) ($_GET["view"] ?? 0)) : 0;

$categories = [
    "Web Development",
    "Technical Support",
    "UI & Design",
    "Automation",
    "Custom Tooling",
    "General Inquiry",
];
$timelines = [
    "ASAP (1-2 weeks)",
    "2-3 weeks",
    "4-6 weeks",
    "Flexible / Planning",
];

$conn = null;
$customer = null;
$inquiries = [];
$updatesByInquiry = [];
$allUpdatesFeed = [];
$queryLimits = ["verified" => false, "active_count" => 0];

try {
    $conn = db_connect();

    // Load customer profile from demo.customers.
    $custStmt = $conn->prepare(
        "SELECT customer_id, full_name, email, phone, account_type, company_name,
                email_verified_at, created_at, profile_image_path
         FROM customers
         WHERE customer_id = ?
         LIMIT 1"
    );
    $custStmt->bind_param("i", $customerId);
    $custStmt->execute();
    $customer = $custStmt->get_result()->fetch_assoc();
    $custStmt->close();

    if (!$customer || $customer["email_verified_at"] === null) {
        $conn->close();
        cd_end_session();
        cd_redirect(CUSTOMER_LOGIN_URL . "?error=unavailable");
    }

    // Handle POST actions.
    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        csrf_require_same_origin();
        if (!csrf_verify_token($_POST["csrf_token"] ?? null)) {
            $conn->close();
            http_response_code(403);
            exit("Invalid security token. Please refresh the page and try again.");
        }

        $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";

        // Logout.
        if ($action === "logout") {
            $conn->close();
            cd_end_session();
            cd_redirect(CUSTOMER_LOGIN_URL);
        }

        // Submit new inquiry.
        if ($action === "new_inquiry") {
            $title = isset($_POST["title"]) && is_string($_POST["title"]) ? trim($_POST["title"]) : "";
            $category = isset($_POST["category"]) && is_string($_POST["category"]) ? trim($_POST["category"]) : "General Inquiry";
            $timeline = isset($_POST["timeline"]) && is_string($_POST["timeline"]) ? trim($_POST["timeline"]) : "2-3 weeks";
            $budget = isset($_POST["budget"]) && is_string($_POST["budget"]) ? mb_substr(trim($_POST["budget"]), 0, 100, "UTF-8") : "";
            $description = isset($_POST["description"]) && is_string($_POST["description"]) ? trim($_POST["description"]) : "";

            if (!in_array($category, $categories, true)) {
                $category = "General Inquiry";
            }
            if (!in_array($timeline, $timelines, true)) {
                $timeline = "2-3 weeks";
            }
            if ($budget === "") {
                $budget = "To be discussed";
            }

            if (mb_strlen($title, "UTF-8") < 4 || mb_strlen($title, "UTF-8") > 255 || mb_strlen($description, "UTF-8") < 10 || mb_strlen($description, "UTF-8") > 5000) {
                cd_set_flash("error", "Please enter a title (4–255 chars) and project details (10–5,000 chars).");
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=" . rawurlencode($tab));
            }

            $reference = "INQ-" . strtoupper(bin2hex(random_bytes(3)));
            $initialUpdate = "Your request has been received. Our team will review the details and assign an agent shortly.";
            $newLeadId = null;

            $conn->begin_transaction();
            try {
                $queryLimits = customer_query_limits($conn, (string) $customer["email"], $customerId);
                if (!$queryLimits["verified"]) {
                    $conn->rollback();
                    $conn->close();
                    cd_end_session();
                    cd_redirect(CUSTOMER_LOGIN_URL . "?error=unverified");
                }

                $limitMessage = customer_query_limit_message($queryLimits);
                if ($limitMessage !== "") {
                    $conn->rollback();
                    cd_set_flash("error", $limitMessage);
                    $conn->close();
                    cd_redirect("customer_dashboard.php?tab=" . rawurlencode($tab));
                }

                // Mirror into CRM leads so admins see it immediately and can assign an agent.
                $leadName = mb_substr((string) $customer["full_name"], 0, 100, "UTF-8");
                $leadEmail = (string) $customer["email"];
                $leadPhone = mb_substr(trim((string) ($customer["phone"] ?? "")), 0, 30, "UTF-8");
                $leadCompany = mb_substr(trim((string) ($customer["company_name"] ?? "")), 0, 150, "UTF-8");
                $leadInterest = mb_substr($title, 0, 100, "UTF-8");
                $leadDetails = mb_substr("[{$reference} · {$category} · {$timeline} · Budget: {$budget}]\n" . $description, 0, 2000, "UTF-8");
                $leadSource = "Website";
                $leadIns = $conn->prepare(
                    "INSERT INTO leads (name, email, phone, company, interest, details, source, status, temperature)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'New', 'Warm')"
                );
                $leadIns->bind_param("sssssss", $leadName, $leadEmail, $leadPhone, $leadCompany, $leadInterest, $leadDetails, $leadSource);
                $leadIns->execute();
                $newLeadId = (int) $conn->insert_id;
                $leadIns->close();

                $insStmt = $conn->prepare(
                    "INSERT INTO customer_inquiries
                        (customer_id, lead_id, reference, title, category, timeline, budget, description, status, latest_update, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Received', ?, NOW(), NOW())"
                );
                $insStmt->bind_param(
                    "iisssssss",
                    $customerId,
                    $newLeadId,
                    $reference,
                    $title,
                    $category,
                    $timeline,
                    $budget,
                    $description,
                    $initialUpdate
                );
                $insStmt->execute();
                $newInqId = (int) $conn->insert_id;
                $insStmt->close();

                $welcomeMsg = "We received your inquiry {$reference} and added it to our review queue.";
                $updStmt = $conn->prepare(
                    "INSERT INTO inquiry_updates (inquiry_id, author_type, author_name, message, created_at)
                     VALUES (?, 'team', 'Support Team', ?, NOW())"
                );
                $updStmt->bind_param("is", $newInqId, $welcomeMsg);
                $updStmt->execute();
                $updStmt->close();
                $conn->commit();
            } catch (mysqli_sql_exception $error) {
                $conn->rollback();
                throw $error;
            }

            if ($newLeadId !== null) {
                lead_notify_admins_new_lead($conn, [
                    "id" => $newLeadId,
                    "name" => $customer["full_name"],
                    "email" => $customer["email"],
                    "phone" => $leadPhone,
                    "company" => $leadCompany,
                    "interest" => $title,
                    "source" => "Customer Portal",
                    "temperature" => "Warm",
                    "details" => $description,
                ], "Customer Portal ({$reference})");
                lead_automation_process_queue_if_enabled($conn);
            }

            cd_set_flash("success", "Inquiry {$reference} submitted successfully.");
            $conn->close();
            cd_redirect("customer_dashboard.php?tab=inquiries&view=" . $newInqId);
        }

        // Complete pending customer action.
        if ($action === "complete_action") {
            $inqId = filter_var($_POST["inquiry_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
            $note = isset($_POST["action_note"]) && is_string($_POST["action_note"]) ? trim($_POST["action_note"]) : "";
            if ($note === "") {
                $note = "Confirmed from customer dashboard.";
            }
            $note = mb_substr($note, 0, 2000, "UTF-8");

            if ($inqId !== false && $inqId !== null) {
                $checkStmt = $conn->prepare(
                    "SELECT id FROM customer_inquiries WHERE id = ? AND customer_id = ? LIMIT 1"
                );
                $checkStmt->bind_param("ii", $inqId, $customerId);
                $checkStmt->execute();
                $owned = $checkStmt->get_result()->num_rows === 1;
                $checkStmt->close();

                if ($owned) {
                    $conn->begin_transaction();
                    try {
                        $latest = "Action completed by you: " . $note;
                        $actStmt = $conn->prepare(
                            "UPDATE customer_inquiries
                             SET action_completed = 1, action_response = ?, latest_update = ?, updated_at = NOW()
                             WHERE id = ? AND customer_id = ?"
                        );
                        $actStmt->bind_param("ssii", $note, $latest, $inqId, $customerId);
                        $actStmt->execute();
                        $actStmt->close();

                        $authorName = (string) $customer["full_name"];
                        $msg = "Completed requested action: " . $note;
                        $logStmt = $conn->prepare(
                            "INSERT INTO inquiry_updates (inquiry_id, author_type, author_name, message, created_at)
                             VALUES (?, 'customer', ?, ?, NOW())"
                        );
                        $logStmt->bind_param("iss", $inqId, $authorName, $msg);
                        $logStmt->execute();
                        $logStmt->close();
                        $conn->commit();
                        cd_set_flash("success", "Action marked complete.");
                    } catch (mysqli_sql_exception $error) {
                        $conn->rollback();
                        throw $error;
                    }
                }
            }
            $conn->close();
            cd_redirect("customer_dashboard.php?tab=" . rawurlencode($tab) . ($inqId ? "&view=" . (int) $inqId : ""));
        }

        // Send reply on an inquiry.
        if ($action === "send_reply") {
            $inqId = filter_var($_POST["inquiry_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
            $message = isset($_POST["message"]) && is_string($_POST["message"]) ? trim($_POST["message"]) : "";

            if ($message === "" || mb_strlen($message, "UTF-8") > 2000) {
                cd_set_flash("error", "Please enter a message between 1 and 2,000 characters.");
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=" . rawurlencode($tab) . ($inqId ? "&view=" . (int) $inqId : ""));
            }

            if ($inqId !== false && $inqId !== null) {
                $checkStmt = $conn->prepare(
                    "SELECT id FROM customer_inquiries WHERE id = ? AND customer_id = ? LIMIT 1"
                );
                $checkStmt->bind_param("ii", $inqId, $customerId);
                $checkStmt->execute();
                $owned = $checkStmt->get_result()->num_rows === 1;
                $checkStmt->close();

                if ($owned) {
                    $conn->begin_transaction();
                    try {
                        $authorName = (string) $customer["full_name"];
                        $replyStmt = $conn->prepare(
                            "INSERT INTO inquiry_updates (inquiry_id, author_type, author_name, message, created_at)
                             VALUES (?, 'customer', ?, ?, NOW())"
                        );
                        $replyStmt->bind_param("iss", $inqId, $authorName, $message);
                        $replyStmt->execute();
                        $replyStmt->close();

                        $touchStmt = $conn->prepare(
                            "UPDATE customer_inquiries SET latest_update = ?, updated_at = NOW() WHERE id = ? AND customer_id = ?"
                        );
                        $touchStmt->bind_param("sii", $message, $inqId, $customerId);
                        $touchStmt->execute();
                        $touchStmt->close();
                        $conn->commit();
                        cd_set_flash("success", "Reply sent to the team.");
                    } catch (mysqli_sql_exception $error) {
                        $conn->rollback();
                        throw $error;
                    }
                }
            }
            $conn->close();
            cd_redirect("customer_dashboard.php?tab=" . rawurlencode($tab) . ($inqId ? "&view=" . (int) $inqId : ""));
        }

        // Update customer profile details.
        if ($action === "update_profile") {
            $newName = isset($_POST["full_name"]) && is_string($_POST["full_name"]) ? trim($_POST["full_name"]) : "";
            $newPhone = isset($_POST["phone"]) && is_string($_POST["phone"]) ? trim($_POST["phone"]) : "";
            $newAccountType = isset($_POST["account_type"]) && is_string($_POST["account_type"]) ? $_POST["account_type"] : "";
            $newCompanyName = isset($_POST["company_name"]) && is_string($_POST["company_name"]) ? trim($_POST["company_name"]) : "";

            if ($newName === "" || mb_strlen($newName, "UTF-8") > 120) {
                cd_set_flash("error", "Please enter a valid full name (max 120 characters).");
            } elseif (!customer_phone_is_valid($newPhone)) {
                cd_set_flash("error", "Please enter a valid phone number (7–15 digits).");
            } elseif (!in_array($newAccountType, ["individual", "company"], true)) {
                cd_set_flash("error", "Choose Individual or Company as your account type.");
            } elseif ($newAccountType === "company" && ($newCompanyName === "" || mb_strlen($newCompanyName, "UTF-8") > 150)) {
                cd_set_flash("error", "Please enter your company name (max 150 characters).");
            } else {
                $storedCompanyName = $newAccountType === "company" ? $newCompanyName : null;
                $updProf = $conn->prepare(
                    "UPDATE customers
                     SET full_name = ?, phone = ?, account_type = ?, company_name = ?
                     WHERE customer_id = ?"
                );
                $updProf->bind_param("ssssi", $newName, $newPhone, $newAccountType, $storedCompanyName, $customerId);
                $updProf->execute();
                $updProf->close();
                $_SESSION["customer_name"] = $newName;
                cd_set_flash("success", "Profile updated successfully.");
            }
            $conn->close();
            cd_redirect("customer_dashboard.php?tab=account");
        }

        // Upload profile picture (preserves existing private upload flow).
        if ($action === "update_profile_image") {
            $upload = $_FILES["profile_image"] ?? null;
            if (!is_array($upload) || !isset($upload["error"]) || !is_int($upload["error"])) {
                cd_set_flash("error", "Choose a profile picture to upload.");
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=account");
            }
            if ($upload["error"] !== UPLOAD_ERR_OK) {
                $uploadMessage = $upload["error"] === UPLOAD_ERR_NO_FILE
                    ? "Choose a profile picture to upload."
                    : "The picture could not be uploaded. Choose an image up to 5 MB and try again.";
                cd_set_flash("error", $uploadMessage);
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=account");
            }

            $temporaryPath = isset($upload["tmp_name"]) && is_string($upload["tmp_name"])
                ? $upload["tmp_name"]
                : "";
            $fileSize = $temporaryPath !== "" && is_uploaded_file($temporaryPath)
                ? filesize($temporaryPath)
                : false;
            if ($fileSize === false || $fileSize < 1 || $fileSize > 5 * 1024 * 1024) {
                cd_set_flash("error", "Choose an image file no larger than 5 MB.");
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=account");
            }

            $imageInfo = @getimagesize($temporaryPath);
            $fileInfo = new finfo(FILEINFO_MIME_TYPE);
            $mimeType = $fileInfo->file($temporaryPath);
            $allowedImageTypes = [
                "image/jpeg" => "jpg",
                "image/png" => "png",
                "image/webp" => "webp",
            ];
            if (
                !is_array($imageInfo) ||
                !isset($imageInfo["mime"]) ||
                !is_string($mimeType) ||
                !isset($allowedImageTypes[$mimeType]) ||
                $imageInfo["mime"] !== $mimeType ||
                $imageInfo[0] < 1 ||
                $imageInfo[1] < 1 ||
                $imageInfo[0] * $imageInfo[1] > 20000000
            ) {
                cd_set_flash("error", "Upload a valid JPG, PNG, or WebP image.");
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=account");
            }

            $storageDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . "customer-profile-uploads";
            if (
                !is_dir($storageDirectory) &&
                !@mkdir($storageDirectory, 0750, true) &&
                !is_dir($storageDirectory)
            ) {
                cd_set_flash("error", "The picture could not be saved right now.");
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=account");
            }

            $extension = $allowedImageTypes[$mimeType];
            $imageName = $customerId . "_" . bin2hex(random_bytes(32)) . "." . $extension;
            $imagePath = $storageDirectory . DIRECTORY_SEPARATOR . $imageName;
            if (!move_uploaded_file($temporaryPath, $imagePath)) {
                cd_set_flash("error", "The picture could not be saved right now.");
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=account");
            }

            try {
                $updateImage = $conn->prepare(
                    "UPDATE customers SET profile_image_path = ? WHERE customer_id = ?"
                );
                $updateImage->bind_param("si", $imageName, $customerId);
                $updateImage->execute();
                $updateImage->close();
            } catch (mysqli_sql_exception $error) {
                if (is_file($imagePath)) {
                    @unlink($imagePath);
                }
                error_log("Customer profile picture update failed: " . $error->getMessage());
                cd_set_flash("error", "The picture could not be saved right now.");
                $conn->close();
                cd_redirect("customer_dashboard.php?tab=account");
            }

            $oldImageName = $customer["profile_image_path"];
            $imagePattern = '/\A' . preg_quote((string) $customerId, '/') . '_[a-f0-9]{64}\.(?:jpg|png|webp)\z/D';
            if (is_string($oldImageName) && preg_match($imagePattern, $oldImageName)) {
                $oldImagePath = $storageDirectory . DIRECTORY_SEPARATOR . $oldImageName;
                if (is_file($oldImagePath)) {
                    @unlink($oldImagePath);
                }
            }

            cd_set_flash("success", "Profile picture updated.");
            $conn->close();
            cd_redirect("customer_dashboard.php?tab=account");
        }

        // Change customer password.
        if ($action === "change_password") {
            $currentPw = isset($_POST["current_password"]) && is_string($_POST["current_password"]) ? $_POST["current_password"] : "";
            $newPw = isset($_POST["new_password"]) && is_string($_POST["new_password"]) ? $_POST["new_password"] : "";
            $confirmPw = isset($_POST["confirm_password"]) && is_string($_POST["confirm_password"]) ? $_POST["confirm_password"] : "";

            if (strlen($newPw) < 8 || strlen($newPw) > 72) {
                cd_set_flash("error", "New password must be between 8 and 72 characters.");
            } elseif ($newPw !== $confirmPw) {
                cd_set_flash("error", "New password and confirm password do not match.");
            } else {
                $pwStmt = $conn->prepare("SELECT password_hash FROM customers WHERE customer_id = ? LIMIT 1");
                $pwStmt->bind_param("i", $customerId);
                $pwStmt->execute();
                $pwRow = $pwStmt->get_result()->fetch_assoc();
                $pwStmt->close();

                if (!$pwRow || !password_verify($currentPw, (string) $pwRow["password_hash"])) {
                    cd_set_flash("error", "Current password is incorrect.");
                } else {
                    $newHash = password_hash($newPw, PASSWORD_DEFAULT);
                    $savePw = $conn->prepare("UPDATE customers SET password_hash = ? WHERE customer_id = ?");
                    $savePw->bind_param("si", $newHash, $customerId);
                    $savePw->execute();
                    $savePw->close();
                    cd_set_flash("success", "Password updated successfully.");
                }
            }
            $conn->close();
            cd_redirect("customer_dashboard.php?tab=account");
        }
    }

    // Auto-sync any previous inquiries sent from this verified email via query.php / leads.
    cd_sync_email_leads($conn, $customerId, (string) $customer["email"]);
    $queryLimits = customer_query_limits($conn, (string) $customer["email"]);

    // Fetch all inquiries for this customer.
    $inqStmt = $conn->prepare(
        "SELECT i.id, i.lead_id, i.reference, i.title, i.category, i.timeline, i.budget, i.description,
                CASE
                    WHEN l.status = 'Lost' THEN 'Lost'
                    WHEN l.status = 'Converted' THEN 'Completed'
                    ELSE i.status
                END AS status,
                i.assigned_employee_id, i.assigned_employee_name,
                i.latest_update, i.action_prompt, i.action_due_date, i.action_completed, i.action_response,
                i.created_at, i.updated_at
         FROM customer_inquiries i
         LEFT JOIN leads l ON l.id = i.lead_id
         WHERE i.customer_id = ?
         ORDER BY i.updated_at DESC, i.id DESC"
    );
    $inqStmt->bind_param("i", $customerId);
    $inqStmt->execute();
    $inquiries = $inqStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $inqStmt->close();

    // Unread agent chat messages count for sidebar badge.
    $chatUnreadStmt = $conn->prepare(
        "SELECT COUNT(*) FROM customer_agent_messages
         WHERE customer_id = ? AND read_by_customer = 0 AND sender_role <> 'customer'"
    );
    $chatUnreadStmt->bind_param("i", $customerId);
    $chatUnreadStmt->execute();
    $chatUnreadCount = (int) $chatUnreadStmt->get_result()->fetch_row()[0];
    $chatUnreadStmt->close();

    // Fetch updates for this customer's inquiries.
    $updStmt = $conn->prepare(
        "SELECT u.id, u.inquiry_id, u.author_type, u.author_name, u.message, u.created_at,
                i.reference, i.title,
                CASE
                    WHEN l.status = 'Lost' THEN 'Lost'
                    WHEN l.status = 'Converted' THEN 'Completed'
                    ELSE i.status
                END AS status
         FROM inquiry_updates u
         INNER JOIN customer_inquiries i ON i.id = u.inquiry_id
         LEFT JOIN leads l ON l.id = i.lead_id
         WHERE i.customer_id = ?
         ORDER BY u.created_at DESC, u.id DESC"
    );
    $updStmt->bind_param("i", $customerId);
    $updStmt->execute();
    $updRows = $updStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $updStmt->close();

    foreach ($updRows as $u) {
        $updatesByInquiry[(int) $u["inquiry_id"]][] = $u;
        $allUpdatesFeed[] = $u;
    }

    $conn->close();
} catch (Throwable $error) {
    if ($conn) {
        $conn->close();
    }
    error_log("Customer dashboard error: " . $error->getMessage());
    http_response_code(500);
    exit("Customer dashboard is temporarily unavailable. Please try again shortly.");
}

// Compute counts and apply filters.
$totalCount = count($inquiries);
$activeCount = 0;
$completedCount = 0;
$pendingActions = [];
$selectedInquiry = null;

foreach ($inquiries as $inq) {
    if (in_array($inq["status"], ["Completed", "Lost"], true)) {
        if ($inq["status"] === "Completed") {
            $completedCount++;
        }
    } else {
        $activeCount++;
    }
    if (!empty($inq["action_prompt"]) && (int) $inq["action_completed"] === 0) {
        $pendingActions[] = $inq;
    }
    if ($viewInquiryId > 0 && (int) $inq["id"] === $viewInquiryId) {
        $selectedInquiry = $inq;
    }
}
$actionsNeededCount = count($pendingActions);
$canSubmitQuery = customer_query_limit_message($queryLimits) === "";
$queryLimitMessage = customer_query_limit_message($queryLimits);

$filteredInquiries = array_values(array_filter(
    $inquiries,
    static function (array $inq) use ($statusFilter, $searchQuery): bool {
        if ($statusFilter !== "All" && $inq["status"] !== $statusFilter) {
            return false;
        }
        if ($searchQuery !== "") {
            $needle = mb_strtolower($searchQuery, "UTF-8");
            $haystack = mb_strtolower($inq["title"] . " " . $inq["reference"] . " " . $inq["category"], "UTF-8");
            return str_contains($haystack, $needle);
        }
        return true;
    }
));

$customerName = (string) $customer["full_name"];
$customerEmail = (string) $customer["email"];
$customerPhone = (string) ($customer["phone"] ?? "");
$customerAccountType = in_array($customer["account_type"] ?? null, ["individual", "company"], true)
    ? (string) $customer["account_type"]
    : "individual";
$customerCompanyName = (string) ($customer["company_name"] ?? "");
$memberSince = date("d M Y", strtotime((string) $customer["created_at"]));
$firstName = explode(" ", trim($customerName))[0] ?: $customerName;
$profileImagePattern = '/\A' . preg_quote((string) $customerId, '/') . '_[a-f0-9]{64}\.(?:jpg|png|webp)\z/D';
$profileImageName = $customer["profile_image_path"] ?? "";
$hasProfileImage = is_string($profileImageName) && preg_match($profileImagePattern, $profileImageName);
$flash = cd_get_flash();
$closeDrawerUrl = "customer_dashboard.php?tab=" . rawurlencode($tab) . "&status=" . rawurlencode($statusFilter) . ($searchQuery !== "" ? "&q=" . rawurlencode($searchQuery) : "");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Dashboard | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261230">
    <style>
        body.customer-dashboard { background: #f5f3ff; color: #1e293b; }
        .cd-sidebar-account { display: flex; align-items: center; gap: 10px; margin: 0 0 10px; padding: 10px; border: 1px solid rgba(148, 163, 184, .16); border-radius: 11px; color: #e2e8f0; background: rgba(255, 255, 255, .04); }
        .cd-sidebar-account:hover { background: rgba(255, 255, 255, .08); }
        .cd-sidebar-avatar { display: grid; flex: 0 0 38px; width: 38px; height: 38px; place-items: center; border: 1.5px solid rgba(255, 255, 255, .65); border-radius: 50%; object-fit: cover; color: #312e81; background: #fff; font-size: .78rem; font-weight: 800; }
        .cd-sidebar-meta { min-width: 0; }
        .cd-sidebar-meta strong, .cd-sidebar-meta span { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cd-sidebar-meta strong { font-size: .85rem; color: #fff; }
        .cd-sidebar-meta span { font-size: .73rem; color: #9fb3cc; }
        .admin-sidebar .badge.badge-amber { background: #fef3c7; color: #92400e; }

        .cd-topbar { position: sticky; top: 0; z-index: 8; display: flex; align-items: center; justify-content: space-between; gap: 14px; min-height: 62px; padding: 10px 24px; border-bottom: 1px solid #e7e5f4; background: rgba(255, 255, 255, .94); backdrop-filter: blur(10px); }
        .cd-crumb { display: flex; align-items: center; gap: 8px; color: #64748b; font-size: .9rem; }
        .cd-crumb strong { color: #312e81; }
        .cd-topbar-right { display: flex; align-items: center; gap: 10px; }
        .cd-mobile-nav { display: none; width: auto; min-width: 135px; padding: 8px 10px; font-size: .86rem; border-radius: 8px; }

        .cd-main { width: calc(100% - 36px); max-width: 1360px; margin: 0 auto; padding: 26px 0 60px; }
        .cd-hero { display: flex; align-items: center; justify-content: space-between; gap: 20px; flex-wrap: wrap; margin-bottom: 22px; padding: 26px 30px; border: 1px solid #ddd6fe; border-radius: 18px; color: #fff; background: linear-gradient(120deg, #312e81, #6d28d9 62%, #a855f7); box-shadow: 0 16px 34px rgba(76, 29, 149, .16); }
        .cd-welcome { display: flex; align-items: center; gap: 18px; min-width: 0; }
        .cd-avatar-lg { display: grid; flex: 0 0 68px; width: 68px; height: 68px; place-items: center; border: 2px solid rgba(255, 255, 255, .82); border-radius: 50%; object-fit: cover; color: #312e81; background: #fff; font-size: 1.35rem; font-weight: 800; box-shadow: 0 6px 16px rgba(15, 23, 42, .18); }
        .cd-eyebrow { color: #c4b5fd; font-size: .74rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        .cd-hero h1 { margin: 4px 0 6px; color: #fff; font-size: clamp(1.75rem, 3.6vw, 2.35rem); }
        .cd-hero-sub { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; color: #ede9fe; font-size: .92rem; }
        .cd-verified-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; background: rgba(209, 250, 229, .2); border: 1px solid rgba(167, 243, 208, .55); color: #ecfdf5; font-size: .76rem; font-weight: 700; }
        .cd-verified-chip::before { width: 6px; height: 6px; border-radius: 50%; background: #6ee7b7; content: ""; }
        .cd-hero .button { background: #fff; color: #4c1d95; }
        .cd-hero .button:hover { background: #ede9fe; }

        .customer-dashboard .button { background: #6d28d9; padding: 9px 16px; font-size: .9rem; white-space: nowrap; }
        .customer-dashboard .button:hover { background: #5b21b6; }
        .customer-dashboard .button-outline { background: #fff; color: #4c1d95; border: 1px solid #ddd6fe; }
        .customer-dashboard .button-outline:hover { background: #f5f3ff; }
        .customer-dashboard .button-danger { background: #fff; color: #b91c1c; border: 1px solid #fecaca; }
        .customer-dashboard .button-danger:hover { background: #fef2f2; }
        .customer-dashboard input:focus, .customer-dashboard select:focus, .customer-dashboard textarea:focus { outline: 3px solid #ddd6fe; border-color: #8b5cf6; }
        .customer-dashboard [hidden] { display: none !important; }

        .cd-flash { margin: 0 0 20px; padding: 12px 16px; border-radius: 10px; font-weight: 600; font-size: .92rem; }
        .cd-flash.success { border: 1px solid #a7f3d0; background: #ecfdf5; color: #047857; }
        .cd-flash.error { border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; }
        .cd-quota-notice { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 16px; margin: 0 0 20px; padding: 12px 16px; border: 1px solid #ddd6fe; border-radius: 10px; background: #faf8ff; color: #4c1d95; font-size: .9rem; }
        .cd-quota-notice strong { color: #312e81; }
        .cd-quota-notice .cd-quota-limit { flex-basis: 100%; margin: 0; color: #92400e; font-weight: 700; }
        .cd-topbar-right .button:disabled { cursor: not-allowed; opacity: .58; }

        .cd-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: 24px; }
        .cd-kpi { display: block; position: relative; overflow: hidden; min-height: 112px; padding: 20px; border: 1px solid #e7e5f4; border-top: 4px solid var(--kpi-color); border-radius: 14px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .055); transition: transform .16s ease, box-shadow .16s ease; }
        .cd-kpi:hover { transform: translateY(-2px); box-shadow: 0 12px 26px rgba(49, 46, 129, .09); }
        .cd-kpi::after { position: absolute; right: -18px; bottom: -34px; width: 92px; height: 92px; border-radius: 50%; background: var(--kpi-tint); content: ""; }
        .kpi-total { --kpi-color: #7c3aed; --kpi-tint: #ede9fe; }
        .kpi-progress { --kpi-color: #0891b2; --kpi-tint: #cffafe; }
        .kpi-done { --kpi-color: #059669; --kpi-tint: #d1fae5; }
        .kpi-action { --kpi-color: #d97706; --kpi-tint: #fef3c7; }
        .cd-kpi-label { color: #64748b; font-size: .86rem; font-weight: 700; }
        .cd-kpi-value { position: relative; z-index: 1; margin-top: 8px; color: #1e1b4b; font-size: 2rem; font-weight: 800; line-height: 1.1; }
        .kpi-action.has-pending .cd-kpi-value { color: #b45309; }

        .cd-overview-grid { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(290px, .85fr); gap: 20px; align-items: start; }
        .cd-panel { border: 1px solid #e7e5f4; border-radius: 16px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .055); overflow: hidden; }
        .cd-panel-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 16px 20px; border-bottom: 1px solid #edeaf6; }
        .cd-panel-head h2 { margin: 0; color: #312e81; font-size: 1.15rem; }
        .cd-link { color: #6d28d9; font-size: .86rem; font-weight: 700; }
        .cd-link:hover { text-decoration: underline; }
        .cd-page-title { margin: 0 0 4px; color: #312e81; font-size: 1.7rem; }
        .cd-page-sub { margin: 0 0 20px; color: #64748b; font-size: .95rem; }

        .cd-filter-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 12px 18px; border-bottom: 1px solid #edeaf6; background: #faf9ff; }
        .cd-pill-tabs { display: flex; align-items: center; gap: 6px; overflow-x: auto; padding-bottom: 2px; }
        .cd-pill-tab { padding: 6px 12px; border: 1px solid transparent; border-radius: 8px; color: #475569; font-size: .82rem; font-weight: 700; white-space: nowrap; }
        .cd-pill-tab:hover { color: #4c1d95; background: #ede9fe; }
        .cd-pill-tab.active { color: #fff; background: #6d28d9; }
        .cd-search-form { display: flex; align-items: center; gap: 8px; }
        .cd-search-form input[type="search"] { width: 220px; padding: 8px 12px; font-size: .86rem; border-radius: 8px; }

        .cd-table-wrap { overflow-x: auto; }
        .cd-table { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .cd-table th, .cd-table td { padding: 13px 16px; border-bottom: 1px solid #edeaf6; text-align: left; vertical-align: middle; }
        .cd-table th { color: #4c1d95; background: #f5f3ff; font-size: .74rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        .cd-table tbody tr:last-child td { border-bottom: 0; }
        .cd-table tbody tr:hover { background: #faf9ff; }
        .cd-ref { font-family: monospace; font-size: .8rem; font-weight: 700; color: #5b21b6; background: #f5f3ff; padding: 2px 7px; border-radius: 6px; white-space: nowrap; }
        .cd-row-title { color: #312e81; font-weight: 700; }
        .cd-row-title:hover { color: #6d28d9; text-decoration: underline; }
        .cd-row-sub { margin-top: 3px; color: #64748b; font-size: .8rem; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        .cd-action-tag { color: #92400e; background: #fef3c7; padding: 1px 7px; border-radius: 999px; font-size: .72rem; font-weight: 800; }
        .cd-status { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: .76rem; font-weight: 800; white-space: nowrap; }
        .status-received { color: #0369a1; background: #e0f2fe; }
        .status-review { color: #92400e; background: #fef3c7; }
        .status-contacted { color: #0f766e; background: #ccfbf1; }
        .status-completed { color: #047857; background: #d1fae5; }
        .status-lost { color: #b91c1c; background: #fee2e2; }
        .cd-progress-terminal { margin: 0; padding: 14px 16px; border: 1px solid #fecaca; border-radius: 10px; background: #fef2f2; color: #991b1b; }
        .cd-date { color: #64748b; font-size: .8rem; white-space: nowrap; }
        .cd-empty { padding: 38px 20px; text-align: center; color: #64748b; }
        .cd-empty strong { display: block; color: #312e81; font-size: 1rem; margin-bottom: 6px; }
        .cd-empty .button { margin-top: 14px; }

        .cd-feed-item { padding: 16px 20px; border-bottom: 1px solid #edeaf6; }
        .cd-feed-item:last-child { border-bottom: 0; }
        .cd-feed-item.is-action { border-left: 4px solid #f59e0b; background: #fffbeb66; }
        .cd-feed-meta { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; font-size: .78rem; color: #64748b; margin-bottom: 6px; }
        .cd-feed-text { margin: 0 0 8px; color: #1e293b; font-size: .9rem; line-height: 1.5; }
        .cd-feed-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; }

        .cd-account-stack { max-width: 780px; display: grid; gap: 20px; }
        .cd-account-head { display: flex; align-items: center; gap: 18px; padding: 22px; border-bottom: 1px solid #edeaf6; flex-wrap: wrap; }
        .cd-avatar-account { display: grid; flex: 0 0 74px; width: 74px; height: 74px; place-items: center; border-radius: 50%; object-fit: cover; color: #fff; background: linear-gradient(135deg, #4f46e5, #7c3aed); font-size: 1.5rem; font-weight: 800; border: 2px solid #ddd6fe; }
        .cd-account-body { padding: 22px; display: grid; gap: 16px; }
        .cd-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .cd-form-actions { display: flex; justify-content: flex-end; gap: 10px; padding-top: 14px; border-top: 1px solid #edeaf6; flex-wrap: wrap; }
        .cd-readonly { background: #f8fafc; color: #64748b; cursor: not-allowed; }
        .cd-account-body input[type="file"] { padding: 9px; background: #faf9ff; }
        .cd-signout-card { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; padding: 20px 22px; }
        .cd-signout-card h3 { margin: 0 0 3px; color: #312e81; }
        .cd-signout-card p { margin: 0; color: #64748b; font-size: .9rem; }

        /* Modal */
        .cd-modal-backdrop { position: fixed; inset: 0; z-index: 50; display: none; align-items: center; justify-content: center; padding: 20px; background: rgba(15, 23, 42, .52); backdrop-filter: blur(4px); }
        .cd-modal-backdrop.is-open { display: flex; }
        .cd-modal { width: 100%; max-width: 580px; max-height: 92vh; overflow-y: auto; border: 1px solid #ddd6fe; border-radius: 18px; background: #fff; box-shadow: 0 24px 60px rgba(30, 27, 75, .28); }
        .cd-modal-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; padding: 20px 24px; color: #fff; background: linear-gradient(120deg, #312e81, #6d28d9); }
        .cd-modal-head h2 { margin: 0 0 3px; color: #fff; font-size: 1.25rem; }
        .cd-modal-head p { margin: 0; color: #ede9fe; font-size: .86rem; }
        .cd-close-btn { display: grid; place-items: center; width: 34px; height: 34px; border: 0; border-radius: 9px; background: rgba(255, 255, 255, .18); color: #fff; font-size: 1.4rem; line-height: 1; cursor: pointer; }
        .cd-close-btn:hover { background: rgba(255, 255, 255, .3); }
        .cd-modal-body { padding: 22px 24px; display: grid; gap: 15px; }

        /* Detail Drawer */
        .cd-drawer-backdrop { position: fixed; inset: 0; z-index: 55; display: flex; justify-content: flex-end; background: rgba(15, 23, 42, .45); backdrop-filter: blur(3px); }
        .cd-drawer { display: flex; flex-direction: column; width: min(640px, 100%); height: 100%; background: #fff; border-left: 1px solid #ddd6fe; box-shadow: -16px 0 46px rgba(30, 27, 75, .22); }
        .cd-drawer-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; padding: 20px 24px; color: #fff; background: linear-gradient(120deg, #312e81, #6d28d9 75%, #9333ea); }
        .cd-drawer-head h2 { margin: 8px 0 6px; color: #fff; font-size: 1.35rem; }
        .cd-drawer-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; color: #ede9fe; font-size: .8rem; }
        .cd-drawer-body { flex: 1; overflow-y: auto; padding: 22px 24px; display: grid; gap: 22px; align-content: start; }
        .cd-drawer-section h3 { margin: 0 0 10px; color: #312e81; font-size: .98rem; }
        .cd-stepper { list-style: none; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin: 0; padding: 0; }
        .cd-step-bar { height: 6px; border-radius: 999px; background: #e7e5f4; margin-bottom: 6px; }
        .cd-step.is-done .cd-step-bar { background: linear-gradient(90deg, #6d28d9, #a855f7); }
        .cd-step-label { font-size: .78rem; color: #64748b; font-weight: 600; }
        .cd-step.is-current .cd-step-label { color: #4c1d95; font-weight: 800; }
        .cd-action-box { padding: 16px; border: 1px solid #fcd34d; border-left: 5px solid #f59e0b; border-radius: 12px; background: #fffbeb; }
        .cd-action-box.is-done { border-color: #a7f3d0; border-left-color: #059669; background: #ecfdf5; }
        .cd-action-box p { margin: 6px 0 12px; color: #1e293b; font-size: .92rem; }
        .cd-action-inline { display: flex; gap: 8px; flex-wrap: wrap; }
        .cd-action-inline input { flex: 1; min-width: 180px; }
        .cd-summary-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin: 14px 0 0; padding-top: 14px; border-top: 1px solid #edeaf6; }
        .cd-summary-grid dt { color: #64748b; font-size: .76rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
        .cd-summary-grid dd { margin: 4px 0 0; color: #1e293b; font-weight: 700; font-size: .9rem; }
        .cd-desc { margin: 0; color: #334155; font-size: .93rem; line-height: 1.6; white-space: pre-wrap; overflow-wrap: anywhere; }
        .cd-update-list { display: grid; gap: 12px; }
        .cd-update-card { padding: 13px 15px; border: 1px solid #e7e5f4; border-radius: 12px; background: #faf9ff; }
        .cd-update-card.is-customer { background: #fff; border-left: 3px solid #6d28d9; }
        .cd-update-card p { margin: 6px 0 0; font-size: .9rem; color: #1e293b; white-space: pre-wrap; overflow-wrap: anywhere; }
        .cd-reply-bar { display: flex; gap: 10px; padding: 14px 20px; border-top: 1px solid #e7e5f4; background: #f5f3ff; }
        .cd-reply-bar input { flex: 1; background: #fff; }
        .cd-agent-pill { display: inline-flex; align-items: center; gap: 5px; padding: 2px 9px; border-radius: 999px; background: #ede9fe; color: #5b21b6; font-size: .74rem; font-weight: 800; white-space: nowrap; }
        .cd-agent-unassigned { color: #64748b; background: #f1f5f9; }
        .cd-agent-banner { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 14px 16px; border: 1px solid #ddd6fe; border-left: 4px solid #6d28d9; border-radius: 12px; background: #f5f3ff; }
        .cd-agent-banner strong { color: #312e81; display: block; font-size: .95rem; }
        .cd-agent-banner span { color: #64748b; font-size: .8rem; }

        /* Live Agent Chat */
        .cd-chat-shell { display: grid; grid-template-columns: 310px minmax(0, 1fr); height: min(640px, calc(100vh - 220px)); min-height: 440px; border: 1px solid #e7e5f4; border-radius: 16px; background: #fff; overflow: hidden; box-shadow: 0 10px 26px rgba(49, 46, 129, .06); }
        .cd-chat-list { display: flex; flex-direction: column; min-height: 0; border-right: 1px solid #e7e5f4; background: #fcfcff; }
        .cd-chat-list-head { padding: 13px 16px; border-bottom: 1px solid #e7e5f4; color: #312e81; font-weight: 800; font-size: .9rem; }
        .cd-chat-threads { flex: 1; overflow-y: auto; padding: 8px; display: flex; flex-direction: column; gap: 5px; }
        .cd-chat-thread { display: flex; align-items: flex-start; gap: 10px; width: 100%; padding: 11px 12px; border: 1px solid transparent; border-radius: 12px; background: transparent; text-align: left; font: inherit; cursor: pointer; }
        .cd-chat-thread:hover, .cd-chat-thread.is-active { background: #f3efff; border-color: #ddd6fe; }
        .cd-chat-av { display: grid; flex: 0 0 38px; width: 38px; height: 38px; place-items: center; border-radius: 50%; color: #fff; background: linear-gradient(135deg, #4f46e5, #7c3aed); font-size: .8rem; font-weight: 800; }
        .cd-chat-tmeta { flex: 1; min-width: 0; }
        .cd-chat-ttop { display: flex; align-items: center; justify-content: space-between; gap: 6px; }
        .cd-chat-tname { color: #312e81; font-weight: 700; font-size: .92rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cd-chat-ttime { color: #64748b; font-size: .72rem; white-space: nowrap; }
        .cd-chat-tsub { color: #4c1d95; font-size: .78rem; margin-top: 2px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cd-chat-tbot { display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-top: 3px; }
        .cd-chat-tprev { color: #64748b; font-size: .8rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cd-chat-unread { display: inline-grid; flex: 0 0 auto; min-width: 20px; height: 20px; padding: 0 6px; place-items: center; border-radius: 999px; color: #fff; background: #6d28d9; font-size: .72rem; font-weight: 800; }
        .cd-chat-pane { display: flex; flex-direction: column; min-width: 0; min-height: 0; background: #fff; }
        .cd-chat-head { padding: 14px 18px; border-bottom: 1px solid #e7e5f4; }
        .cd-chat-title { color: #312e81; font-weight: 800; font-size: 1rem; }
        .cd-chat-sub { color: #64748b; font-size: .8rem; }
        .cd-chat-messages { flex: 1; min-height: 0; overflow-y: auto; padding: 18px 20px; display: flex; flex-direction: column; gap: 10px; background: linear-gradient(180deg, #faf9ff, #f8fafc); }
        .cd-bubble-row { display: flex; flex-direction: column; max-width: 75%; }
        .cd-bubble-row.is-mine { align-self: flex-end; align-items: flex-end; }
        .cd-bubble-row.is-theirs { align-self: flex-start; align-items: flex-start; }
        .cd-bubble { padding: 10px 14px; border-radius: 15px; font-size: .92rem; line-height: 1.46; white-space: pre-wrap; overflow-wrap: anywhere; box-shadow: 0 2px 8px rgba(49, 46, 129, .06); }
        .cd-bubble-row.is-mine .cd-bubble { color: #fff; background: linear-gradient(125deg, #4f46e5, #7c3aed); border-bottom-right-radius: 4px; }
        .cd-bubble-row.is-theirs .cd-bubble { color: #1e293b; background: #fff; border: 1px solid #e7e5f4; border-bottom-left-radius: 4px; }
        .cd-msg-meta { margin-top: 3px; padding: 0 4px; color: #64748b; font-size: .72rem; }
        .cd-chat-empty { flex: 1; display: grid; place-items: center; padding: 30px; color: #64748b; text-align: center; }
        .cd-chat-error { margin: 10px 16px 0; padding: 9px 12px; border: 1px solid #fecaca; border-radius: 9px; background: #fef2f2; color: #b91c1c; font-size: .85rem; font-weight: 600; }
        .cd-chat-error[hidden] { display: none; }
        .cd-chat-composer { display: flex; align-items: flex-end; gap: 10px; padding: 12px 16px; border-top: 1px solid #e7e5f4; background: #fff; }
        .cd-chat-composer textarea { flex: 1; min-height: 44px; max-height: 120px; padding: 10px 13px; border-radius: 12px; resize: none; }
        @media (max-width: 780px) { .cd-chat-shell { grid-template-columns: 1fr; height: auto; min-height: 520px; } .cd-chat-list { max-height: 210px; border-right: 0; border-bottom: 1px solid #e7e5f4; } }

        @media (max-width: 980px) {
            .cd-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .cd-overview-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 760px) {
            .cd-main { width: calc(100% - 24px); padding-top: 18px; }
            .cd-mobile-nav { display: block; }
            .cd-hero { padding: 20px; }
            .cd-form-grid, .cd-summary-grid { grid-template-columns: 1fr; }
            .cd-search-form, .cd-search-form input[type="search"] { width: 100%; }
            .cd-stepper { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 480px) {
            .cd-kpis { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body class="admin-layout customer-dashboard">

<aside class="admin-sidebar">
    <a class="admin-sidebar-brand" href="customer_dashboard.php">Speed <span>Technolabs</span></a>
    <div class="admin-sidebar-label">CUSTOMER PORTAL</div>
    <nav class="admin-sidebar-links" aria-label="Customer navigation">
        <?php foreach ($sectionTitles as $key => $label):
            $isActive = $tab === $key;
        ?>
            <a href="customer_dashboard.php?tab=<?= cd_h($key) ?>"
               class="<?= $isActive ? "active" : "" ?>"
               <?= $isActive ? 'aria-current="page"' : "" ?>>
                <?= cd_h($label) ?>
                <?php if ($key === "updates" && $actionsNeededCount > 0): ?>
                    <b class="badge badge-amber"><?= $actionsNeededCount ?></b>
                <?php elseif ($key === "messages"): ?>
                    <b class="badge" id="cd-chat-badge"><?= $chatUnreadCount ?></b>
                <?php elseif ($key === "inquiries" && $totalCount > 0): ?>
                    <b class="badge"><?= $totalCount ?></b>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <div style="margin-top:auto;">
        <a class="cd-sidebar-account" href="customer_dashboard.php?tab=account">
            <?php if ($hasProfileImage): ?>
                <img class="cd-sidebar-avatar" src="customer_profile_image.php" alt="<?= cd_h($customerName) ?>">
            <?php else: ?>
                <span class="cd-sidebar-avatar" aria-hidden="true"><?= cd_h(cd_initials($customerName)) ?></span>
            <?php endif; ?>
            <span class="cd-sidebar-meta">
                <strong><?= cd_h($customerName) ?></strong>
                <span><?= cd_h($customerEmail) ?></span>
            </span>
        </a>
        <form class="admin-sidebar-logout-form" method="post">
            <input type="hidden" name="csrf_token" value="<?= cd_h($csrfToken) ?>">
            <input type="hidden" name="action" value="logout">
            <button class="admin-sidebar-logout" type="submit">Log Out</button>
        </form>
    </div>
</aside>

<header class="cd-topbar">
    <div class="cd-crumb">
        <span>Customer Portal</span>
        <span aria-hidden="true">/</span>
        <strong><?= cd_h($sectionTitles[$tab]) ?></strong>
    </div>
    <div class="cd-topbar-right">
        <select class="cd-mobile-nav" id="cd-mobile-nav" aria-label="Switch section">
            <?php foreach ($sectionTitles as $key => $label): ?>
                <option value="customer_dashboard.php?tab=<?= cd_h($key) ?>" <?= $tab === $key ? "selected" : "" ?>><?= cd_h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="button" class="button" id="open-inquiry-btn" <?= $canSubmitQuery ? "" : "disabled aria-disabled=\"true\" title=\"" . cd_h($queryLimitMessage) . "\"" ?>>+ New Inquiry</button>
    </div>
</header>

<main class="cd-main">
    <?php if ($flash): ?>
        <div class="cd-flash <?= $flash["type"] === "error" ? "error" : "success" ?>" role="status">
            <?= cd_h((string) $flash["message"]) ?>
        </div>
    <?php endif; ?>
    <div class="cd-quota-notice" role="status">
        <strong>Active: <?= $queryLimits["active_count"] ?>/<?= CUSTOMER_QUERY_ACTIVE_LIMIT ?></strong>
        <span>Each inquiry marked Completed or Lost frees one slot for a new inquiry.</span>
        <?php if (!$canSubmitQuery): ?>
            <p class="cd-quota-limit"><?= cd_h($queryLimitMessage) ?></p>
        <?php endif; ?>
    </div>

    <?php if ($tab === "overview"): ?>
        <section class="cd-hero">
            <div class="cd-welcome">
                <?php if ($hasProfileImage): ?>
                    <img class="cd-avatar-lg" src="customer_profile_image.php" alt="<?= cd_h($customerName) ?>">
                <?php else: ?>
                    <div class="cd-avatar-lg" aria-hidden="true"><?= cd_h(cd_initials($customerName)) ?></div>
                <?php endif; ?>
                <div>
                    <div class="cd-eyebrow">Customer workspace</div>
                    <h1>Welcome back, <?= cd_h($firstName) ?></h1>
                    <div class="cd-hero-sub">
                        <span><?= cd_h($customerEmail) ?></span>
                        <span class="cd-verified-chip">Email Verified</span>
                        <span>Member since <?= cd_h($memberSince) ?></span>
                    </div>
                </div>
            </div>
            <a class="button" href="customer_dashboard.php?tab=account">Manage Account</a>
        </section>

        <section class="cd-kpis" aria-label="Inquiry summary">
            <a class="cd-kpi kpi-total" href="customer_dashboard.php?tab=inquiries">
                <div class="cd-kpi-label">Total Inquiries</div>
                <div class="cd-kpi-value"><?= $totalCount ?></div>
            </a>
            <a class="cd-kpi kpi-progress" href="customer_dashboard.php?tab=inquiries&amp;status=In%20Review">
                <div class="cd-kpi-label">In Progress</div>
                <div class="cd-kpi-value"><?= $activeCount ?></div>
            </a>
            <a class="cd-kpi kpi-done" href="customer_dashboard.php?tab=inquiries&amp;status=Completed">
                <div class="cd-kpi-label">Completed</div>
                <div class="cd-kpi-value"><?= $completedCount ?></div>
            </a>
            <a class="cd-kpi kpi-action <?= $actionsNeededCount > 0 ? "has-pending" : "" ?>" href="customer_dashboard.php?tab=updates">
                <div class="cd-kpi-label">Action Needed</div>
                <div class="cd-kpi-value"><?= $actionsNeededCount ?></div>
            </a>
        </section>

        <div class="cd-overview-grid">
            <section class="cd-panel">
                <div class="cd-panel-head">
                    <h2>My Inquiries &amp; Projects</h2>
                    <a class="cd-link" href="customer_dashboard.php?tab=inquiries">View all →</a>
                </div>
                <div class="cd-filter-bar">
                    <div class="cd-pill-tabs">
                        <?php foreach (array_merge(["All"], $validStatuses) as $st): ?>
                            <a class="cd-pill-tab <?= $statusFilter === $st ? "active" : "" ?>"
                               href="customer_dashboard.php?tab=overview&amp;status=<?= rawurlencode($st) ?>"><?= cd_h($st) ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php if (!$filteredInquiries): ?>
                    <div class="cd-empty">
                        <strong>No inquiries yet</strong>
                        Submit your first project inquiry to track progress and updates here.
                        <div><button type="button" class="button" data-open-inquiry <?= $canSubmitQuery ? "" : "disabled aria-disabled=\"true\"" ?>>+ New Inquiry</button></div>
                    </div>
                <?php else: ?>
                    <div class="cd-table-wrap">
                        <table class="cd-table">
                            <thead>
                                <tr><th>Project</th><th>Status</th><th>Updated</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach (array_slice($filteredInquiries, 0, 6) as $inq):
                                $needsAction = !empty($inq["action_prompt"]) && (int) $inq["action_completed"] === 0;
                            ?>
                                <tr>
                                    <td>
                                        <a class="cd-row-title" href="customer_dashboard.php?tab=overview&amp;status=<?= rawurlencode($statusFilter) ?>&amp;view=<?= (int) $inq["id"] ?>"><?= cd_h($inq["title"]) ?></a>
                                        <div class="cd-row-sub">
                                            <span class="cd-ref"><?= cd_h($inq["reference"]) ?></span>
                                            <span><?= cd_h($inq["category"]) ?></span>
                                            <?php if (!empty($inq["assigned_employee_name"])): ?>
                                                <span class="cd-agent-pill">Agent: <?= cd_h((string) $inq["assigned_employee_name"]) ?></span>
                                            <?php endif; ?>
                                            <?php if ($needsAction): ?><span class="cd-action-tag">Action needed</span><?php endif; ?>
                                        </div>
                                    </td>
                                    <td><span class="cd-status <?= cd_h(cd_status_class($inq["status"])) ?>"><?= cd_h($inq["status"]) ?></span></td>
                                    <td class="cd-date"><?= cd_h(date("d M Y", strtotime((string) $inq["updated_at"]))) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="cd-panel">
                <div class="cd-panel-head">
                    <h2>Next Step &amp; Updates</h2>
                    <a class="cd-link" href="customer_dashboard.php?tab=updates">All updates</a>
                </div>
                <?php if ($pendingActions): ?>
                    <?php foreach (array_slice($pendingActions, 0, 2) as $act): ?>
                        <div class="cd-feed-item is-action">
                            <div class="cd-feed-meta">
                                <span class="cd-action-tag">Action needed</span>
                                <span class="cd-ref"><?= cd_h($act["reference"]) ?></span>
                            </div>
                            <p class="cd-feed-text"><strong><?= cd_h((string) $act["action_prompt"]) ?></strong></p>
                            <?php if (!empty($act["action_due_date"])): ?>
                                <div class="cd-feed-meta"><span>Due <?= cd_h((string) $act["action_due_date"]) ?> · <?= cd_h($act["title"]) ?></span></div>
                            <?php endif; ?>
                            <a class="cd-link" href="customer_dashboard.php?tab=overview&amp;view=<?= (int) $act["id"] ?>">Review &amp; respond →</a>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="cd-feed-item">
                        <p class="cd-feed-text" style="margin:0;color:#64748b;">You are all caught up. No action is needed from you right now.</p>
                    </div>
                <?php endif; ?>
                <?php if (isset($inquiries[0])): ?>
                    <div class="cd-feed-item">
                        <div class="cd-feed-meta">
                            <strong>Latest update</strong>
                            <span><?= cd_h(date("d M Y", strtotime((string) $inquiries[0]["updated_at"]))) ?></span>
                        </div>
                        <p class="cd-feed-text"><?= cd_h($inquiries[0]["latest_update"]) ?></p>
                        <a class="cd-link" href="customer_dashboard.php?tab=overview&amp;view=<?= (int) $inquiries[0]["id"] ?>"><?= cd_h($inquiries[0]["reference"]) ?> · <?= cd_h($inquiries[0]["title"]) ?></a>
                    </div>
                <?php endif; ?>
            </section>
        </div>

    <?php elseif ($tab === "inquiries"): ?>
        <h1 class="cd-page-title">My Inquiries</h1>
        <p class="cd-page-sub">Track every project request from Received through Completed or Lost.</p>

        <section class="cd-panel">
            <div class="cd-filter-bar">
                <div class="cd-pill-tabs">
                    <?php foreach (array_merge(["All"], $validStatuses) as $st): ?>
                        <a class="cd-pill-tab <?= $statusFilter === $st ? "active" : "" ?>"
                           href="customer_dashboard.php?tab=inquiries&amp;status=<?= rawurlencode($st) ?>&amp;q=<?= rawurlencode($searchQuery) ?>"><?= cd_h($st) ?></a>
                    <?php endforeach; ?>
                </div>
                <form class="cd-search-form" method="get">
                    <input type="hidden" name="tab" value="inquiries">
                    <input type="hidden" name="status" value="<?= cd_h($statusFilter) ?>">
                    <input type="search" name="q" value="<?= cd_h($searchQuery) ?>" placeholder="Search title or ID..." aria-label="Search inquiries">
                    <button type="submit" class="button button-outline">Filter</button>
                </form>
            </div>
            <?php if (!$filteredInquiries): ?>
                <div class="cd-empty">
                    <strong>No matching inquiries found</strong>
                    <?php if ($statusFilter !== "All" || $searchQuery !== ""): ?>
                        Try clearing your filters or search query.
                        <div><a class="button button-outline" href="customer_dashboard.php?tab=inquiries">Reset Filters</a></div>
                    <?php else: ?>
                        Start by submitting a new inquiry.
                        <div><button type="button" class="button" data-open-inquiry <?= $canSubmitQuery ? "" : "disabled aria-disabled=\"true\"" ?>>+ New Inquiry</button></div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="cd-table-wrap">
                    <table class="cd-table">
                        <thead>
                            <tr><th>Reference</th><th>Inquiry / Project</th><th>Assigned Agent</th><th>Status</th><th>Submitted</th><th>Action</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($filteredInquiries as $inq): ?>
                            <tr>
                                <td><span class="cd-ref"><?= cd_h($inq["reference"]) ?></span></td>
                                <td>
                                    <a class="cd-row-title" href="customer_dashboard.php?tab=inquiries&amp;status=<?= rawurlencode($statusFilter) ?>&amp;q=<?= rawurlencode($searchQuery) ?>&amp;view=<?= (int) $inq["id"] ?>"><?= cd_h($inq["title"]) ?></a>
                                    <div class="cd-row-sub"><?= cd_h($inq["category"]) ?> · <?= cd_h(mb_substr($inq["latest_update"], 0, 90, "UTF-8")) ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($inq["assigned_employee_name"])): ?>
                                        <span class="cd-agent-pill"><?= cd_h((string) $inq["assigned_employee_name"]) ?></span>
                                        <div style="margin-top:4px;"><a class="cd-link" style="font-size:.76rem;" href="customer_dashboard.php?tab=messages&amp;inquiry=<?= (int) $inq["id"] ?>">Chat →</a></div>
                                    <?php else: ?>
                                        <span class="cd-agent-pill cd-agent-unassigned">Assigning soon</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="cd-status <?= cd_h(cd_status_class($inq["status"])) ?>"><?= cd_h($inq["status"]) ?></span></td>
                                <td class="cd-date"><?= cd_h(date("d M Y", strtotime((string) $inq["created_at"]))) ?></td>
                                <td><a class="cd-link" href="customer_dashboard.php?tab=inquiries&amp;status=<?= rawurlencode($statusFilter) ?>&amp;q=<?= rawurlencode($searchQuery) ?>&amp;view=<?= (int) $inq["id"] ?>">Open →</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

    <?php elseif ($tab === "messages"): ?>
        <h1 class="cd-page-title">Agent Chat</h1>
        <p class="cd-page-sub">Chat live with the agent assigned to your inquiry or project.</p>

        <section class="cd-chat-shell" id="cd-chat-shell" aria-label="Chat with assigned agent">
            <aside class="cd-chat-list">
                <div class="cd-chat-list-head">Assigned Inquiries</div>
                <div class="cd-chat-threads" id="cd-chat-threads">
                    <div class="cd-chat-empty">Loading conversations...</div>
                </div>
            </aside>
            <div class="cd-chat-pane">
                <div class="cd-chat-head">
                    <div class="cd-chat-title" id="cd-chat-title">Select a conversation</div>
                    <div class="cd-chat-sub" id="cd-chat-sub">Choose an inquiry with an assigned agent to chat directly.</div>
                </div>
                <div class="cd-chat-error" id="cd-chat-error" role="alert" hidden></div>
                <div class="cd-chat-messages" id="cd-chat-messages" aria-live="polite">
                    <div class="cd-chat-empty">When an admin assigns an agent to your inquiry, it will appear here for direct chat.</div>
                </div>
                <form class="cd-chat-composer" id="cd-chat-form">
                    <textarea id="cd-chat-input" rows="1" maxlength="2000" placeholder="Write a message to your assigned agent..." disabled></textarea>
                    <button class="button" id="cd-chat-send" type="submit" disabled>Send</button>
                </form>
            </div>
        </section>

    <?php elseif ($tab === "updates"): ?>
        <h1 class="cd-page-title">Next Steps &amp; Updates</h1>
        <p class="cd-page-sub">Latest team notes and actions waiting for your response.</p>

        <section class="cd-panel" style="margin-bottom:22px;">
            <div class="cd-panel-head">
                <h2>Pending Actions</h2>
                <span class="cd-status <?= $actionsNeededCount > 0 ? "status-review" : "status-completed" ?>"><?= $actionsNeededCount ?> waiting</span>
            </div>
            <?php if (!$pendingActions): ?>
                <div class="cd-feed-item"><p class="cd-feed-text" style="margin:0;color:#64748b;">You are all caught up. No action is needed right now.</p></div>
            <?php else: foreach ($pendingActions as $inq): ?>
                <div class="cd-feed-item is-action cd-feed-row">
                    <div>
                        <div class="cd-feed-meta" style="justify-content:flex-start;">
                            <span class="cd-ref"><?= cd_h($inq["reference"]) ?></span>
                            <span><?= cd_h($inq["title"]) ?></span>
                            <?php if (!empty($inq["action_due_date"])): ?><span class="cd-action-tag">Due <?= cd_h((string) $inq["action_due_date"]) ?></span><?php endif; ?>
                        </div>
                        <p class="cd-feed-text" style="margin:0;"><strong><?= cd_h((string) $inq["action_prompt"]) ?></strong></p>
                    </div>
                    <a class="button" href="customer_dashboard.php?tab=updates&amp;view=<?= (int) $inq["id"] ?>">Respond →</a>
                </div>
            <?php endforeach; endif; ?>
        </section>

        <section class="cd-panel">
            <div class="cd-panel-head"><h2>Recent Updates Feed</h2></div>
            <?php if (!$allUpdatesFeed): ?>
                <div class="cd-empty"><strong>No updates yet</strong>Submit an inquiry to start receiving team updates.</div>
            <?php else: foreach ($allUpdatesFeed as $u): ?>
                <div class="cd-feed-item">
                    <div class="cd-feed-meta">
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <span class="cd-ref"><?= cd_h($u["reference"]) ?></span>
                            <strong><?= cd_h($u["author_name"]) ?></strong>
                            <span>· <?= $u["author_type"] === "team" ? "Team update" : "Your reply" ?></span>
                            <span>· <?= cd_h(date("d M Y, g:i A", strtotime((string) $u["created_at"]))) ?></span>
                        </div>
                        <span class="cd-status <?= cd_h(cd_status_class($u["status"])) ?>"><?= cd_h($u["status"]) ?></span>
                    </div>
                    <p class="cd-feed-text"><?= cd_h($u["message"]) ?></p>
                    <a class="cd-link" href="customer_dashboard.php?tab=updates&amp;view=<?= (int) $u["inquiry_id"] ?>">Open <?= cd_h($u["title"]) ?> →</a>
                </div>
            <?php endforeach; endif; ?>
        </section>

    <?php elseif ($tab === "account"): ?>
        <div class="cd-account-stack">
            <div>
                <h1 class="cd-page-title">Account Settings</h1>
                <p class="cd-page-sub">Manage your profile picture, contact details, account type, password, and session.</p>
            </div>

            <section class="cd-panel">
                <div class="cd-account-head">
                    <?php if ($hasProfileImage): ?>
                        <img class="cd-avatar-account" src="customer_profile_image.php" alt="<?= cd_h($customerName) ?>">
                    <?php else: ?>
                        <div class="cd-avatar-account" aria-hidden="true"><?= cd_h(cd_initials($customerName)) ?></div>
                    <?php endif; ?>
                    <div>
                        <h2 style="margin:0 0 3px;color:#312e81;"><?= cd_h($customerName) ?></h2>
                        <div style="color:#64748b;font-size:.92rem;"><?= cd_h($customerEmail) ?></div>
                        <div style="margin-top:6px;"><span class="cd-status status-completed">Email Verified</span> <span class="cd-date" style="margin-left:8px;">Member since <?= cd_h($memberSince) ?></span></div>
                    </div>
                </div>

                <form class="cd-account-body" method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= cd_h($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_profile_image">
                    <div>
                        <label for="profile_image">Profile picture (JPG, PNG, or WebP · max 5 MB)</label>
                        <input id="profile_image" name="profile_image" type="file" accept="image/jpeg,image/png,image/webp" required>
                    </div>
                    <div class="cd-form-actions">
                        <button type="submit" class="button">Upload Picture</button>
                    </div>
                </form>
            </section>

            <section class="cd-panel">
                <div class="cd-panel-head"><h2>Profile Details</h2></div>
                <form class="cd-account-body" method="post">
                    <input type="hidden" name="csrf_token" value="<?= cd_h($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_profile">
                    <div class="cd-form-grid">
                        <div>
                            <label for="acc-name">Full name</label>
                            <input id="acc-name" name="full_name" type="text" maxlength="120" value="<?= cd_h($customerName) ?>" required>
                        </div>
                        <div>
                            <label for="acc-phone">Phone number</label>
                            <input id="acc-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="30" value="<?= cd_h($customerPhone) ?>" placeholder="+91 98765 43210" required>
                        </div>
                    </div>
                    <div class="cd-form-grid">
                        <div>
                            <label for="acc-email">Email address</label>
                            <input id="acc-email" class="cd-readonly" type="email" value="<?= cd_h($customerEmail) ?>" readonly>
                        </div>
                        <div>
                            <label for="account_type_edit">Account type</label>
                            <select id="account_type_edit" name="account_type" required>
                                <option value="individual" <?= $customerAccountType === "individual" ? "selected" : "" ?>>Individual</option>
                                <option value="company" <?= $customerAccountType === "company" ? "selected" : "" ?>>Company</option>
                            </select>
                        </div>
                    </div>
                    <div id="company_name_edit_group" <?= $customerAccountType === "company" ? "" : "hidden" ?>>
                        <label for="company_name_edit">Company name</label>
                        <input id="company_name_edit" name="company_name" type="text" maxlength="150" value="<?= cd_h($customerCompanyName) ?>" <?= $customerAccountType === "company" ? "required" : "" ?>>
                    </div>
                    <div class="cd-form-actions">
                        <button type="submit" class="button">Save Changes</button>
                    </div>
                </form>
            </section>

            <section class="cd-panel">
                <div class="cd-panel-head"><h2>Change Password</h2></div>
                <form class="cd-account-body" method="post" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= cd_h($csrfToken) ?>">
                    <input type="hidden" name="action" value="change_password">
                    <div>
                        <label for="cur-pw">Current password</label>
                        <input id="cur-pw" name="current_password" type="password" required autocomplete="current-password">
                    </div>
                    <div class="cd-form-grid">
                        <div>
                            <label for="new-pw">New password (8–72 chars)</label>
                            <input id="new-pw" name="new_password" type="password" minlength="8" maxlength="72" required autocomplete="new-password">
                        </div>
                        <div>
                            <label for="cnf-pw">Confirm new password</label>
                            <input id="cnf-pw" name="confirm_password" type="password" minlength="8" maxlength="72" required autocomplete="new-password">
                        </div>
                    </div>
                    <div class="cd-form-actions">
                        <button type="submit" class="button">Update Password</button>
                    </div>
                </form>
            </section>

            <section class="cd-panel cd-signout-card">
                <div>
                    <h3>Sign out</h3>
                    <p>End your active session and return to customer login.</p>
                </div>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= cd_h($csrfToken) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit" class="button button-danger">Log Out</button>
                </form>
            </section>
        </div>
    <?php endif; ?>
</main>

<!-- New Inquiry Modal -->
<div class="cd-modal-backdrop" id="new-inquiry-modal" role="dialog" aria-modal="true" aria-labelledby="new-inquiry-title" aria-hidden="true">
    <div class="cd-modal">
        <div class="cd-modal-head">
            <div>
                <h2 id="new-inquiry-title">Submit a New Inquiry</h2>
                <p>New requests appear immediately with status Received.</p>
            </div>
            <button type="button" class="cd-close-btn" id="close-inquiry-btn" aria-label="Close modal">×</button>
        </div>
        <form class="cd-modal-body" method="post">
            <input type="hidden" name="csrf_token" value="<?= cd_h($csrfToken) ?>">
            <input type="hidden" name="action" value="new_inquiry">
            <div>
                <label for="m-title">Project or request title *</label>
                <input id="m-title" name="title" type="text" required minlength="4" maxlength="255" placeholder="e.g. Booking page update for mobile customers">
            </div>
            <div class="cd-form-grid">
                <div>
                    <label for="m-cat">Category</label>
                    <select id="m-cat" name="category">
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= cd_h($cat) ?>"><?= cd_h($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="m-time">Target timeline</label>
                    <select id="m-time" name="timeline">
                        <?php foreach ($timelines as $tl): ?>
                            <option value="<?= cd_h($tl) ?>"><?= cd_h($tl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div>
                <label for="m-budget">Estimated budget (optional)</label>
                <input id="m-budget" name="budget" type="text" maxlength="100" placeholder="e.g. ₹25,000 – ₹40,000">
            </div>
            <div>
                <label for="m-desc">Details *</label>
                <textarea id="m-desc" name="description" rows="4" required minlength="10" maxlength="5000" placeholder="Share your key goals and requirements..."></textarea>
            </div>
            <div class="cd-form-actions">
                <button type="button" class="button button-outline" id="cancel-inquiry-btn">Cancel</button>
                <button type="submit" class="button">Send Inquiry</button>
            </div>
        </form>
    </div>
</div>

<!-- Inquiry Detail Drawer -->
<?php if ($selectedInquiry):
    $selId = (int) $selectedInquiry["id"];
    $selUpdates = $updatesByInquiry[$selId] ?? [];
    $activeStage = array_search($selectedInquiry["status"], $progressStatuses, true);
    if ($activeStage === false) {
        $activeStage = 0;
    }
?>
    <div class="cd-drawer-backdrop" id="detail-drawer-backdrop" role="dialog" aria-modal="true" aria-label="Inquiry details">
        <aside class="cd-drawer">
            <div class="cd-drawer-head">
                <div>
                    <div class="cd-drawer-meta">
                        <span class="cd-ref" style="background:rgba(255,255,255,.18);color:#fff;"><?= cd_h($selectedInquiry["reference"]) ?></span>
                        <span><?= cd_h($selectedInquiry["category"]) ?></span>
                        <span>· Updated <?= cd_h(date("d M Y", strtotime((string) $selectedInquiry["updated_at"]))) ?></span>
                    </div>
                    <h2><?= cd_h($selectedInquiry["title"]) ?></h2>
                    <span class="cd-status <?= cd_h(cd_status_class($selectedInquiry["status"])) ?>"><?= cd_h($selectedInquiry["status"]) ?></span>
                </div>
                <a class="cd-close-btn" href="<?= cd_h($closeDrawerUrl) ?>" aria-label="Close details">×</a>
            </div>

            <div class="cd-drawer-body">
                <section class="cd-drawer-section">
                    <h3>Progress</h3>
                    <?php if ($selectedInquiry["status"] === "Lost"): ?>
                        <p class="cd-progress-terminal">This inquiry was closed as Lost by our team.</p>
                    <?php else: ?>
                        <ol class="cd-stepper">
                            <?php foreach ($progressStatuses as $idx => $step): ?>
                                <li class="cd-step <?= $idx <= $activeStage ? "is-done" : "" ?> <?= $idx === $activeStage ? "is-current" : "" ?>">
                                    <div class="cd-step-bar"></div>
                                    <span class="cd-step-label"><?= cd_h($step) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                </section>

                <?php if (!empty($selectedInquiry["action_prompt"])): ?>
                    <section class="cd-action-box <?= (int) $selectedInquiry["action_completed"] === 1 ? "is-done" : "" ?>">
                        <?php if ((int) $selectedInquiry["action_completed"] === 1): ?>
                            <strong style="color:#047857;">Action Completed</strong>
                            <p style="margin-bottom:0;"><?= cd_h((string) $selectedInquiry["action_response"]) ?></p>
                        <?php else: ?>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= cd_h($csrfToken) ?>">
                                <input type="hidden" name="action" value="complete_action">
                                <input type="hidden" name="inquiry_id" value="<?= $selId ?>">
                                <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                                    <strong style="color:#92400e;">Action Needed From You</strong>
                                    <?php if (!empty($selectedInquiry["action_due_date"])): ?>
                                        <span class="cd-action-tag">Due <?= cd_h((string) $selectedInquiry["action_due_date"]) ?></span>
                                    <?php endif; ?>
                                </div>
                                <p><?= cd_h((string) $selectedInquiry["action_prompt"]) ?></p>
                                <div class="cd-action-inline">
                                    <input type="text" name="action_note" maxlength="2000" placeholder="Add your confirmation or note (optional)">
                                    <button type="submit" class="button">Mark Complete</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <section class="cd-drawer-section">
                    <h3>Assigned Agent</h3>
                    <?php if (!empty($selectedInquiry["assigned_employee_name"])): ?>
                        <div class="cd-agent-banner">
                            <div>
                                <span>Your dedicated point of contact</span>
                                <strong><?= cd_h((string) $selectedInquiry["assigned_employee_name"]) ?></strong>
                            </div>
                            <a class="button" href="customer_dashboard.php?tab=messages&amp;inquiry=<?= $selId ?>">Chat with <?= cd_h(explode(" ", trim((string) $selectedInquiry["assigned_employee_name"]))[0] ?: "Agent") ?> →</a>
                        </div>
                    <?php else: ?>
                        <div class="cd-agent-banner" style="background:#f8fafc;border-color:#e2e8f0;border-left-color:#94a3b8;">
                            <div>
                                <strong>Not assigned yet</strong>
                                <span>Your inquiry is queued and will be assigned automatically as soon as an employee has capacity. You'll receive an email when an agent is assigned.</span>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="cd-drawer-section">
                    <h3>Request Summary</h3>
                    <p class="cd-desc"><?= cd_h($selectedInquiry["description"]) ?></p>
                    <dl class="cd-summary-grid">
                        <div><dt>Submitted</dt><dd><?= cd_h(date("d M Y", strtotime((string) $selectedInquiry["created_at"]))) ?></dd></div>
                        <div><dt>Timeline</dt><dd><?= cd_h($selectedInquiry["timeline"]) ?></dd></div>
                        <div><dt>Budget</dt><dd><?= cd_h($selectedInquiry["budget"]) ?></dd></div>
                    </dl>
                </section>

                <section class="cd-drawer-section">
                    <h3>Updates &amp; Messages (<?= count($selUpdates) ?>)</h3>
                    <div class="cd-update-list">
                        <?php if (!$selUpdates): ?>
                            <p class="cd-desc" style="color:#64748b;">No updates yet.</p>
                        <?php else: foreach ($selUpdates as $entry): ?>
                            <article class="cd-update-card <?= $entry["author_type"] === "customer" ? "is-customer" : "" ?>">
                                <div class="cd-feed-meta" style="margin-bottom:0;justify-content:flex-start;">
                                    <strong style="color:#312e81;"><?= cd_h($entry["author_name"]) ?></strong>
                                    <span>· <?= $entry["author_type"] === "team" ? "Team" : "You" ?></span>
                                    <span>· <?= cd_h(date("d M Y, g:i A", strtotime((string) $entry["created_at"]))) ?></span>
                                </div>
                                <p><?= cd_h($entry["message"]) ?></p>
                            </article>
                        <?php endforeach; endif; ?>
                    </div>
                </section>
            </div>

            <form class="cd-reply-bar" method="post">
                <input type="hidden" name="csrf_token" value="<?= cd_h($csrfToken) ?>">
                <input type="hidden" name="action" value="send_reply">
                <input type="hidden" name="inquiry_id" value="<?= $selId ?>">
                <input type="text" name="message" maxlength="2000" required placeholder="Write an update or question for the team...">
                <button type="submit" class="button">Send</button>
            </form>
        </aside>
    </div>
<?php endif; ?>

<script>
(() => {
    const accountTypeField = document.getElementById("account_type_edit");
    const companyNameGroup = document.getElementById("company_name_edit_group");
    const companyNameField = document.getElementById("company_name_edit");
    if (accountTypeField && companyNameGroup && companyNameField) {
        const syncCompanyField = () => {
            const isCompany = accountTypeField.value === "company";
            companyNameGroup.hidden = !isCompany;
            companyNameField.required = isCompany;
        };
        accountTypeField.addEventListener("change", syncCompanyField);
        syncCompanyField();
    }

    const mobileNav = document.getElementById("cd-mobile-nav");
    if (mobileNav) {
        mobileNav.addEventListener("change", () => {
            if (mobileNav.value) window.location.href = mobileNav.value;
        });
    }

    const modal = document.getElementById("new-inquiry-modal");
    const openBtn = document.getElementById("open-inquiry-btn");
    const closeBtn = document.getElementById("close-inquiry-btn");
    const cancelBtn = document.getElementById("cancel-inquiry-btn");
    const titleInput = document.getElementById("m-title");

    const openModal = () => {
        if (!modal) return;
        modal.classList.add("is-open");
        modal.setAttribute("aria-hidden", "false");
        if (titleInput) titleInput.focus();
    };
    const closeModal = () => {
        if (!modal) return;
        modal.classList.remove("is-open");
        modal.setAttribute("aria-hidden", "true");
    };

    if (openBtn) openBtn.addEventListener("click", openModal);
    document.querySelectorAll("[data-open-inquiry]").forEach(btn => btn.addEventListener("click", openModal));
    if (closeBtn) closeBtn.addEventListener("click", closeModal);
    if (cancelBtn) cancelBtn.addEventListener("click", closeModal);
    if (modal) {
        modal.addEventListener("click", event => {
            if (event.target === modal) closeModal();
        });
    }

    const drawerBackdrop = document.getElementById("detail-drawer-backdrop");
    const closeDrawerUrl = <?= json_encode($closeDrawerUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (drawerBackdrop) {
        drawerBackdrop.addEventListener("click", event => {
            if (event.target === drawerBackdrop) window.location.href = closeDrawerUrl;
        });
    }

    document.addEventListener("keydown", event => {
        if (event.key !== "Escape") return;
        if (modal && modal.classList.contains("is-open")) {
            closeModal();
        } else if (drawerBackdrop) {
            window.location.href = closeDrawerUrl;
        }
    });

    const chatShell = document.getElementById("cd-chat-shell");
    if (chatShell) {
        const chatCsrf = <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const initialChatId = <?= (!is_array($_GET["inquiry"] ?? null)) ? max(0, (int) ($_GET["inquiry"] ?? 0)) : 0 ?>;
        const threadsBox = document.getElementById("cd-chat-threads");
        const titleEl = document.getElementById("cd-chat-title");
        const subEl = document.getElementById("cd-chat-sub");
        const messagesBox = document.getElementById("cd-chat-messages");
        const errorBox = document.getElementById("cd-chat-error");
        const chatForm = document.getElementById("cd-chat-form");
        const chatInput = document.getElementById("cd-chat-input");
        const chatSend = document.getElementById("cd-chat-send");
        const navBadge = document.getElementById("cd-chat-badge");

        let threads = [];
        let activeId = 0;
        let cursor = 0;
        let rendered = new Set();
        let stopped = false;
        let sending = false;

        const initials = name => (String(name || "A").trim().split(/\s+/).slice(0, 2).map(p => p[0].toUpperCase()).join("") || "A");
        const fmtTime = raw => {
            if (!raw) return "";
            const d = new Date(String(raw).replace(" ", "T"));
            return Number.isNaN(d.getTime()) ? "" : d.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
        };
        const showError = msg => { errorBox.textContent = msg || ""; errorBox.hidden = !msg; };

        const renderThreads = () => {
            threadsBox.innerHTML = "";
            if (threads.length === 0) {
                const empty = document.createElement("div");
                empty.className = "cd-chat-empty";
                empty.textContent = "No agent assigned yet. Once an admin assigns an agent to your inquiry, you can chat here!";
                threadsBox.appendChild(empty);
                return;
            }
            for (const t of threads) {
                const btn = document.createElement("button");
                btn.type = "button";
                btn.className = "cd-chat-thread" + (t.inquiry_id === activeId ? " is-active" : "");
                const av = document.createElement("span");
                av.className = "cd-chat-av";
                av.textContent = initials(t.agent_name);
                const meta = document.createElement("span");
                meta.className = "cd-chat-tmeta";
                const top = document.createElement("span");
                top.className = "cd-chat-ttop";
                const name = document.createElement("span");
                name.className = "cd-chat-tname";
                name.textContent = t.agent_name;
                const time = document.createElement("span");
                time.className = "cd-chat-ttime";
                time.textContent = fmtTime(t.last_time);
                top.append(name, time);
                const sub = document.createElement("span");
                sub.className = "cd-chat-tsub";
                sub.textContent = t.reference + " · " + t.title;
                const bot = document.createElement("span");
                bot.className = "cd-chat-tbot";
                const prev = document.createElement("span");
                prev.className = "cd-chat-tprev";
                prev.textContent = t.last_message || "Start chatting with " + t.agent_name;
                bot.appendChild(prev);
                if (t.unread_count > 0 && t.inquiry_id !== activeId) {
                    const badge = document.createElement("span");
                    badge.className = "cd-chat-unread";
                    badge.textContent = String(t.unread_count);
                    bot.appendChild(badge);
                }
                meta.append(top, sub, bot);
                btn.append(av, meta);
                btn.addEventListener("click", () => selectThread(t.inquiry_id));
                threadsBox.appendChild(btn);
            }
        };

        const appendMsg = (m, force = false) => {
            if (rendered.has(m.id)) return;
            const nearBottom = messagesBox.scrollHeight - messagesBox.scrollTop - messagesBox.clientHeight < 120;
            if (rendered.size === 0) messagesBox.innerHTML = "";
            const row = document.createElement("div");
            row.className = "cd-bubble-row " + (m.is_mine ? "is-mine" : "is-theirs");
            const bubble = document.createElement("div");
            bubble.className = "cd-bubble";
            bubble.textContent = m.body;
            const meta = document.createElement("div");
            meta.className = "cd-msg-meta";
            meta.textContent = (m.is_mine ? "You" : m.sender_name) + " · " + fmtTime(m.created_at);
            row.append(bubble, meta);
            messagesBox.appendChild(row);
            rendered.add(m.id);
            if (force || nearBottom) messagesBox.scrollTop = messagesBox.scrollHeight;
        };

        const loadThreads = async () => {
            const res = await fetch("customer_chat_api.php?action=threads", { headers: { "Accept": "application/json" }, cache: "no-store" });
            if (res.status === 401 || res.status === 403) {
                stopped = true;
                showError("Session expired. Please log in again.");
                chatInput.disabled = true; chatSend.disabled = true;
                return false;
            }
            const data = await res.json();
            threads = Array.isArray(data.threads) ? data.threads : [];
            if (navBadge && Number.isInteger(data.total_unread)) navBadge.textContent = String(data.total_unread);
            renderThreads();
            return true;
        };

        const loadMessages = async (inquiryId, initial = false) => {
            const res = await fetch("customer_chat_api.php?action=messages&inquiry_id=" + encodeURIComponent(inquiryId) + "&after=" + encodeURIComponent(initial ? 0 : cursor), { headers: { "Accept": "application/json" }, cache: "no-store" });
            if (res.status === 401 || res.status === 403) {
                stopped = true;
                showError("This conversation is unavailable.");
                chatInput.disabled = true; chatSend.disabled = true;
                return;
            }
            const data = await res.json();
            if (inquiryId !== activeId) return;
            if (data.thread) {
                titleEl.textContent = "Agent: " + data.thread.agent_name;
                subEl.textContent = data.thread.reference + " · " + data.thread.title + " · Status: " + data.thread.status;
            }
            if (initial && (!Array.isArray(data.messages) || data.messages.length === 0)) {
                messagesBox.innerHTML = "";
                const empty = document.createElement("div");
                empty.className = "cd-chat-empty";
                empty.textContent = "No messages yet. Say hello to your assigned agent!";
                messagesBox.appendChild(empty);
            } else if (Array.isArray(data.messages)) {
                for (const m of data.messages) appendMsg(m, initial);
            }
            if (Number.isInteger(data.cursor)) cursor = Math.max(cursor, data.cursor);
        };

        const selectThread = async id => {
            if (stopped) return;
            activeId = id; cursor = 0; rendered = new Set(); showError("");
            chatInput.disabled = false; chatSend.disabled = false;
            renderThreads();
            await loadMessages(id, true);
            await loadThreads();
            chatInput.focus();
        };

        const sendMsg = async () => {
            if (stopped || sending || !activeId) return;
            const body = chatInput.value.trim();
            if (!body) return;
            sending = true; chatSend.disabled = true; showError("");
            try {
                const fd = new FormData();
                fd.append("action", "send");
                fd.append("inquiry_id", String(activeId));
                fd.append("body", body);
                fd.append("csrf_token", chatCsrf);
                const res = await fetch("customer_chat_api.php", { method: "POST", body: fd, headers: { "Accept": "application/json" } });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) { showError(data.error || "Could not send message."); return; }
                chatInput.value = ""; chatInput.style.height = "auto";
                if (data.message) { appendMsg(data.message, true); cursor = Math.max(cursor, data.message.id); }
                await loadThreads();
            } finally {
                sending = false;
                if (!stopped && activeId) chatSend.disabled = false;
            }
        };

        const poll = async () => {
            if (stopped) return;
            try { if (await loadThreads() && activeId) await loadMessages(activeId, false); } catch (e) {}
            if (!stopped) window.setTimeout(poll, 4000);
        };

        chatInput.addEventListener("input", () => { chatInput.style.height = "auto"; chatInput.style.height = Math.min(120, chatInput.scrollHeight) + "px"; });
        chatInput.addEventListener("keydown", e => { if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); sendMsg(); } });
        chatForm.addEventListener("submit", e => { e.preventDefault(); sendMsg(); });

        (async () => {
            try {
                if (!await loadThreads()) return;
                const pick = initialChatId && threads.some(t => t.inquiry_id === initialChatId) ? initialChatId : (threads[0] ? threads[0].inquiry_id : 0);
                if (pick) await selectThread(pick);
            } catch (e) { showError("Could not load agent chat."); }
            if (!stopped) window.setTimeout(poll, 4000);
        })();
    }
})();
</script>
</body>
</html>
