<?php
declare(strict_types=1);

require_once __DIR__ . "/security_headers.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

function cc_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit();
}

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

// Idle timeout check (GET polls must NOT extend last_activity).
if (
    isset($_SESSION["last_activity"]) &&
    is_int($_SESSION["last_activity"]) &&
    time() - $_SESSION["last_activity"] > 900
) {
    $_SESSION = [];
    session_destroy();
    cc_json(["error" => "session_expired"], 401);
}

$role = $_SESSION["role"] ?? null;
$isCustomer = $role === "customer" && isset($_SESSION["customer_id"]) && is_int($_SESSION["customer_id"]) && $_SESSION["customer_id"] > 0;
$isEmployee = $role === "user" && isset($_SESSION["user_id"]) && (int) $_SESSION["user_id"] > 0;
$isAdmin = $role === "admin" && isset($_SESSION["user_id"]) && (int) $_SESSION["user_id"] > 0;

if (!$isCustomer && !$isEmployee && !$isAdmin) {
    cc_json(["error" => "unauthenticated"], 401);
}

$isPost = ($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST";
if ($isPost) {
    $_SESSION["last_activity"] = time();
}

$conn = null;
try {
    $conn = db_connect();

    $actorName = "";
    $actorId = 0;
    if ($isCustomer) {
        $actorId = (int) $_SESSION["customer_id"];
        $st = $conn->prepare("SELECT full_name FROM customers WHERE customer_id = ? AND email_verified_at IS NOT NULL LIMIT 1");
        $st->bind_param("i", $actorId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$row) {
            $conn->close();
            cc_json(["error" => "session_expired"], 401);
        }
        $actorName = (string) $row["full_name"];
    } else {
        $actorId = (int) $_SESSION["user_id"];
        $expectedRole = $isAdmin ? "admin" : "user";
        $st = $conn->prepare("SELECT name, role, is_verified FROM signup WHERE id = ? LIMIT 1");
        $st->bind_param("i", $actorId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$row || $row["role"] !== $expectedRole || (int) $row["is_verified"] !== 1) {
            $conn->close();
            cc_json(["error" => "session_expired"], 401);
        }
        $actorName = (string) $row["name"];
    }

    if ($isPost) {
        csrf_require_same_origin();
        if (!csrf_verify_token($_POST["csrf_token"] ?? null)) {
            $conn->close();
            cc_json(["error" => "Your session token expired. Refresh and try again."], 403);
        }

        $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";
        if ($action !== "send") {
            $conn->close();
            cc_json(["error" => "Unknown action."], 400);
        }

        $inquiryId = filter_var($_POST["inquiry_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        $body = isset($_POST["body"]) && is_string($_POST["body"]) ? trim($_POST["body"]) : "";
        if ($inquiryId === false || $inquiryId === null) {
            $conn->close();
            cc_json(["error" => "Select a valid conversation."], 400);
        }
        if ($body === "" || mb_strlen($body, "UTF-8") > 2000) {
            $conn->close();
            cc_json(["error" => "Enter a message between 1 and 2,000 characters."], 400);
        }

        $inqStmt = $conn->prepare(
            "SELECT id, customer_id, assigned_employee_id
             FROM customer_inquiries
             WHERE id = ?
             LIMIT 1"
        );
        $inqStmt->bind_param("i", $inquiryId);
        $inqStmt->execute();
        $inq = $inqStmt->get_result()->fetch_assoc();
        $inqStmt->close();

        if (!$inq || $inq["assigned_employee_id"] === null) {
            $conn->close();
            cc_json(["error" => "No agent is assigned to this inquiry yet."], 403);
        }

        $inqCustomerId = (int) $inq["customer_id"];
        $inqEmployeeId = (int) $inq["assigned_employee_id"];
        if ($isCustomer && $inqCustomerId !== $actorId) {
            $conn->close();
            cc_json(["error" => "forbidden"], 403);
        }
        if ($isEmployee && $inqEmployeeId !== $actorId) {
            $conn->close();
            cc_json(["error" => "forbidden"], 403);
        }

        $senderRole = $isCustomer ? "customer" : ($isAdmin ? "admin" : "employee");
        $readByCust = $isCustomer ? 1 : 0;
        $readByStaff = $isCustomer ? 0 : 1;

        $ins = $conn->prepare(
            "INSERT INTO customer_agent_messages
                (inquiry_id, customer_id, employee_id, sender_role, sender_name, body, read_by_customer, read_by_staff)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->bind_param("iiisssii", $inquiryId, $inqCustomerId, $inqEmployeeId, $senderRole, $actorName, $body, $readByCust, $readByStaff);
        $ins->execute();
        $msgId = (int) $conn->insert_id;
        $ins->close();

        $fetch = $conn->prepare(
            "SELECT id, sender_role, sender_name, body, read_by_customer, read_by_staff, created_at
             FROM customer_agent_messages
             WHERE id = ?"
        );
        $fetch->bind_param("i", $msgId);
        $fetch->execute();
        $saved = $fetch->get_result()->fetch_assoc();
        $fetch->close();
        $conn->close();

        cc_json([
            "message" => [
                "id" => (int) $saved["id"],
                "sender_role" => $saved["sender_role"],
                "sender_name" => $saved["sender_name"],
                "body" => $saved["body"],
                "created_at" => $saved["created_at"],
                "is_mine" => true,
            ],
        ], 201);
    }

    // GET actions: threads | messages
    $action = isset($_GET["action"]) && is_string($_GET["action"]) ? $_GET["action"] : "threads";

    if ($action === "threads") {
        if ($isCustomer) {
            $stmt = $conn->prepare(
                "SELECT i.id AS inquiry_id, i.reference, i.title, i.status,
                        i.assigned_employee_id, i.assigned_employee_name,
                        c.full_name AS customer_name, c.email AS customer_email,
                        (SELECT COUNT(*) FROM customer_agent_messages m
                         WHERE m.inquiry_id = i.id AND m.read_by_customer = 0 AND m.sender_role <> 'customer') AS unread_count,
                        (SELECT m.body FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_message,
                        (SELECT m.created_at FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_time,
                        (SELECT m.id FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_id
                 FROM customer_inquiries i
                 INNER JOIN customers c ON c.customer_id = i.customer_id
                 WHERE i.customer_id = ? AND i.assigned_employee_id IS NOT NULL
                 ORDER BY COALESCE(last_id, 0) DESC, i.updated_at DESC"
            );
            $stmt->bind_param("i", $actorId);
        } elseif ($isEmployee) {
            $stmt = $conn->prepare(
                "SELECT i.id AS inquiry_id, i.reference, i.title, i.status,
                        i.assigned_employee_id, i.assigned_employee_name,
                        c.full_name AS customer_name, c.email AS customer_email,
                        (SELECT COUNT(*) FROM customer_agent_messages m
                         WHERE m.inquiry_id = i.id AND m.read_by_staff = 0 AND m.sender_role = 'customer') AS unread_count,
                        (SELECT m.body FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_message,
                        (SELECT m.created_at FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_time,
                        (SELECT m.id FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_id
                 FROM customer_inquiries i
                 INNER JOIN customers c ON c.customer_id = i.customer_id
                 WHERE i.assigned_employee_id = ?
                 ORDER BY COALESCE(last_id, 0) DESC, i.updated_at DESC"
            );
            $stmt->bind_param("i", $actorId);
        } else {
            $stmt = $conn->prepare(
                "SELECT i.id AS inquiry_id, i.reference, i.title, i.status,
                        i.assigned_employee_id, i.assigned_employee_name,
                        c.full_name AS customer_name, c.email AS customer_email,
                        (SELECT COUNT(*) FROM customer_agent_messages m
                         WHERE m.inquiry_id = i.id AND m.read_by_staff = 0 AND m.sender_role = 'customer') AS unread_count,
                        (SELECT m.body FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_message,
                        (SELECT m.created_at FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_time,
                        (SELECT m.id FROM customer_agent_messages m WHERE m.inquiry_id = i.id ORDER BY m.id DESC LIMIT 1) AS last_id
                 FROM customer_inquiries i
                 INNER JOIN customers c ON c.customer_id = i.customer_id
                 WHERE i.assigned_employee_id IS NOT NULL
                 ORDER BY COALESCE(last_id, 0) DESC, i.updated_at DESC"
            );
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $conn->close();

        $totalUnread = 0;
        $threads = [];
        foreach ($rows as $row) {
            $unread = (int) $row["unread_count"];
            $totalUnread += $unread;
            $threads[] = [
                "inquiry_id" => (int) $row["inquiry_id"],
                "reference" => $row["reference"],
                "title" => $row["title"],
                "status" => $row["status"],
                "agent_name" => (string) ($row["assigned_employee_name"] ?? "Agent"),
                "customer_name" => (string) $row["customer_name"],
                "customer_email" => (string) $row["customer_email"],
                "unread_count" => $unread,
                "last_message" => (string) ($row["last_message"] ?? ""),
                "last_time" => (string) ($row["last_time"] ?? ""),
            ];
        }
        cc_json(["threads" => $threads, "total_unread" => $totalUnread]);
    }

    if ($action === "messages") {
        $inquiryId = filter_var($_GET["inquiry_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        $after = filter_var($_GET["after"] ?? 0, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
        if ($after === false || $after === null) {
            $after = 0;
        }
        if ($inquiryId === false || $inquiryId === null) {
            $conn->close();
            cc_json(["error" => "Select a valid conversation."], 400);
        }

        $inqStmt = $conn->prepare(
            "SELECT i.id, i.reference, i.title, i.status, i.customer_id,
                    i.assigned_employee_id, i.assigned_employee_name,
                    c.full_name AS customer_name
             FROM customer_inquiries i
             INNER JOIN customers c ON c.customer_id = i.customer_id
             WHERE i.id = ?
             LIMIT 1"
        );
        $inqStmt->bind_param("i", $inquiryId);
        $inqStmt->execute();
        $inq = $inqStmt->get_result()->fetch_assoc();
        $inqStmt->close();

        if (!$inq || $inq["assigned_employee_id"] === null) {
            $conn->close();
            cc_json(["error" => "Conversation not available."], 403);
        }
        if ($isCustomer && (int) $inq["customer_id"] !== $actorId) {
            $conn->close();
            cc_json(["error" => "forbidden"], 403);
        }
        if ($isEmployee && (int) $inq["assigned_employee_id"] !== $actorId) {
            $conn->close();
            cc_json(["error" => "forbidden"], 403);
        }

        // Mark incoming unread messages as read for this side.
        if ($isCustomer) {
            $mr = $conn->prepare(
                "UPDATE customer_agent_messages
                 SET read_by_customer = 1
                 WHERE inquiry_id = ? AND read_by_customer = 0 AND sender_role <> 'customer'"
            );
            $mr->bind_param("i", $inquiryId);
            $mr->execute();
            $mr->close();
        } else {
            $mr = $conn->prepare(
                "UPDATE customer_agent_messages
                 SET read_by_staff = 1
                 WHERE inquiry_id = ? AND read_by_staff = 0 AND sender_role = 'customer'"
            );
            $mr->bind_param("i", $inquiryId);
            $mr->execute();
            $mr->close();
        }

        if ($after > 0) {
            $stmt = $conn->prepare(
                "SELECT id, sender_role, sender_name, body, created_at
                 FROM customer_agent_messages
                 WHERE inquiry_id = ? AND id > ?
                 ORDER BY id ASC
                 LIMIT 100"
            );
            $stmt->bind_param("ii", $inquiryId, $after);
        } else {
            $stmt = $conn->prepare(
                "SELECT id, sender_role, sender_name, body, created_at
                 FROM (
                     SELECT id, sender_role, sender_name, body, created_at
                     FROM customer_agent_messages
                     WHERE inquiry_id = ?
                     ORDER BY id DESC
                     LIMIT 100
                 ) recent
                 ORDER BY id ASC"
            );
            $stmt->bind_param("i", $inquiryId);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $conn->close();

        $cursor = $after;
        $messages = [];
        foreach ($rows as $r) {
            $id = (int) $r["id"];
            $cursor = max($cursor, $id);
            $isMine = $isCustomer
                ? $r["sender_role"] === "customer"
                : ($isAdmin ? $r["sender_role"] === "admin" : $r["sender_role"] === "employee");
            $messages[] = [
                "id" => $id,
                "sender_role" => $r["sender_role"],
                "sender_name" => $r["sender_name"],
                "body" => $r["body"],
                "created_at" => $r["created_at"],
                "is_mine" => $isMine,
            ];
        }

        cc_json([
            "thread" => [
                "inquiry_id" => (int) $inq["id"],
                "reference" => $inq["reference"],
                "title" => $inq["title"],
                "status" => $inq["status"],
                "agent_name" => (string) ($inq["assigned_employee_name"] ?? "Agent"),
                "customer_name" => (string) $inq["customer_name"],
            ],
            "messages" => $messages,
            "cursor" => $cursor,
        ]);
    }

    $conn->close();
    cc_json(["error" => "Unknown action."], 400);
} catch (Throwable $error) {
    if ($conn) {
        $conn->close();
    }
    error_log("Customer chat API error: " . $error->getMessage());
    cc_json(["error" => "Chat is temporarily unavailable."], 500);
}
