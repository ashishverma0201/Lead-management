<?php
const AUTH_JSON_RESPONSE = true;
if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "GET") {
    define("AUTH_SKIP_ACTIVITY_UPDATE", true);
}

require_once __DIR__ . "/auth_check.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

function chat_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit();
}

$role = $_SESSION["role"] ?? "";
$userId = (int) ($_SESSION["user_id"] ?? 0);
if ($userId < 1 || !in_array($role, ["admin", "user"], true)) {
    chat_json(["error" => "forbidden"], 403);
}

$peerRole = $role === "admin" ? "user" : "admin";

$conn = null;
try {
    $conn = db_connect();

    // Verify current user still exists with their expected role.
    $meStmt = $conn->prepare("SELECT id, name, role, is_verified FROM signup WHERE id = ?");
    $meStmt->bind_param("i", $userId);
    $meStmt->execute();
    $me = $meStmt->get_result()->fetch_assoc();
    $meStmt->close();
    if (!$me || $me["role"] !== $role || (int) $me["is_verified"] !== 1) {
        $conn->close();
        chat_json(["error" => "session_expired"], 401);
    }

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        csrf_require_same_origin();
        if (!csrf_verify_token($_POST["csrf_token"] ?? null)) {
            $conn->close();
            chat_json(["error" => "Your session token expired. Refresh the page and try again."], 403);
        }

        $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";
        if ($action !== "send") {
            $conn->close();
            chat_json(["error" => "Unknown action."], 400);
        }

        $peerId = filter_var($_POST["peer_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        $body = isset($_POST["body"]) && is_string($_POST["body"]) ? trim($_POST["body"]) : "";
        if ($peerId === false || $peerId === null || $peerId === $userId) {
            $conn->close();
            chat_json(["error" => "Select a valid recipient."], 400);
        }
        if ($body === "" || mb_strlen($body, "UTF-8") > 2000) {
            $conn->close();
            chat_json(["error" => "Enter a message between 1 and 2,000 characters."], 400);
        }

        $peerStmt = $conn->prepare("SELECT id FROM signup WHERE id = ? AND role = ? AND is_verified = 1");
        $peerStmt->bind_param("is", $peerId, $peerRole);
        $peerStmt->execute();
        $peerExists = $peerStmt->get_result()->num_rows === 1;
        $peerStmt->close();
        if (!$peerExists) {
            $conn->close();
            chat_json(["error" => "Recipient is not available for chat."], 403);
        }

        $insert = $conn->prepare(
            "INSERT INTO chat_messages (sender_id, recipient_id, body) VALUES (?, ?, ?)"
        );
        $insert->bind_param("iis", $userId, $peerId, $body);
        $insert->execute();
        $messageId = (int) $conn->insert_id;
        $insert->close();

        $fetch = $conn->prepare(
            "SELECT id, sender_id, recipient_id, body, read_at, created_at
             FROM chat_messages
             WHERE id = ?"
        );
        $fetch->bind_param("i", $messageId);
        $fetch->execute();
        $saved = $fetch->get_result()->fetch_assoc();
        $fetch->close();
        $conn->close();

        chat_json([
            "message" => [
                "id" => (int) $saved["id"],
                "sender_id" => (int) $saved["sender_id"],
                "recipient_id" => (int) $saved["recipient_id"],
                "body" => $saved["body"],
                "read_at" => $saved["read_at"],
                "created_at" => $saved["created_at"],
                "is_mine" => true,
            ],
        ], 201);
    }

    $action = isset($_GET["action"]) && is_string($_GET["action"]) ? $_GET["action"] : "contacts";

    if ($action === "unread") {
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS total FROM chat_messages WHERE recipient_id = ? AND read_at IS NULL"
        );
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $total = (int) $stmt->get_result()->fetch_assoc()["total"];
        $stmt->close();
        $conn->close();
        chat_json(["total_unread" => $total]);
    }

    if ($action === "contacts") {
        $stmt = $conn->prepare(
            "SELECT s.id, s.name, s.username, s.role,
                    (SELECT COUNT(*)
                     FROM chat_messages u
                     WHERE u.sender_id = s.id
                       AND u.recipient_id = ?
                       AND u.read_at IS NULL) AS unread_count,
                    (SELECT m.body
                     FROM chat_messages m
                     WHERE (m.sender_id = s.id AND m.recipient_id = ?)
                        OR (m.sender_id = ? AND m.recipient_id = s.id)
                     ORDER BY m.id DESC
                     LIMIT 1) AS last_message,
                    (SELECT m.created_at
                     FROM chat_messages m
                     WHERE (m.sender_id = s.id AND m.recipient_id = ?)
                        OR (m.sender_id = ? AND m.recipient_id = s.id)
                     ORDER BY m.id DESC
                     LIMIT 1) AS last_time,
                    (SELECT m.id
                     FROM chat_messages m
                     WHERE (m.sender_id = s.id AND m.recipient_id = ?)
                        OR (m.sender_id = ? AND m.recipient_id = s.id)
                     ORDER BY m.id DESC
                     LIMIT 1) AS last_id
             FROM signup s
             WHERE s.role = ? AND s.is_verified = 1 AND s.id <> ?
             ORDER BY COALESCE(last_id, 0) DESC, s.name ASC"
        );
        $stmt->bind_param("iiiiiiisi", $userId, $userId, $userId, $userId, $userId, $userId, $userId, $peerRole, $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $conn->close();

        $totalUnread = 0;
        $contacts = [];
        foreach ($rows as $row) {
            $unread = (int) $row["unread_count"];
            $totalUnread += $unread;
            $contacts[] = [
                "id" => (int) $row["id"],
                "name" => $row["name"],
                "username" => $row["username"],
                "role" => $row["role"],
                "unread_count" => $unread,
                "last_message" => $row["last_message"] ?? "",
                "last_time" => $row["last_time"] ?? "",
            ];
        }
        chat_json(["contacts" => $contacts, "total_unread" => $totalUnread]);
    }

    if ($action === "messages") {
        $peerId = filter_var($_GET["peer_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        $after = filter_var($_GET["after"] ?? 0, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
        if ($after === false || $after === null) {
            $after = 0;
        }
        if ($peerId === false || $peerId === null || $peerId === $userId) {
            $conn->close();
            chat_json(["error" => "Select a valid conversation."], 400);
        }

        $peerStmt = $conn->prepare("SELECT id, name, username, role FROM signup WHERE id = ? AND role = ? AND is_verified = 1");
        $peerStmt->bind_param("is", $peerId, $peerRole);
        $peerStmt->execute();
        $peer = $peerStmt->get_result()->fetch_assoc();
        $peerStmt->close();
        if (!$peer) {
            $conn->close();
            chat_json(["error" => "Conversation not available."], 403);
        }

        // Mark incoming unread messages as read.
        $markRead = $conn->prepare(
            "UPDATE chat_messages
             SET read_at = NOW()
             WHERE sender_id = ? AND recipient_id = ? AND read_at IS NULL"
        );
        $markRead->bind_param("ii", $peerId, $userId);
        $markRead->execute();
        $markRead->close();

        if ($after > 0) {
            $stmt = $conn->prepare(
                "SELECT id, sender_id, recipient_id, body, read_at, created_at
                 FROM chat_messages
                 WHERE ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
                   AND id > ?
                 ORDER BY id ASC
                 LIMIT 100"
            );
            $stmt->bind_param("iiiii", $userId, $peerId, $peerId, $userId, $after);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        } else {
            $stmt = $conn->prepare(
                "SELECT id, sender_id, recipient_id, body, read_at, created_at
                 FROM (
                     SELECT id, sender_id, recipient_id, body, read_at, created_at
                     FROM chat_messages
                     WHERE (sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?)
                     ORDER BY id DESC
                     LIMIT 100
                 ) recent
                 ORDER BY id ASC"
            );
            $stmt->bind_param("iiii", $userId, $peerId, $peerId, $userId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }

        // Return ids of our recent messages that the peer has read (so ticks update live).
        $readStmt = $conn->prepare(
            "SELECT id
             FROM chat_messages
             WHERE sender_id = ? AND recipient_id = ? AND read_at IS NOT NULL
             ORDER BY id DESC
             LIMIT 100"
        );
        $readStmt->bind_param("ii", $userId, $peerId);
        $readStmt->execute();
        $readIds = array_map(static fn(array $r): int => (int) $r["id"], $readStmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $readStmt->close();
        $conn->close();

        $messages = [];
        $cursor = $after;
        foreach ($rows as $row) {
            $id = (int) $row["id"];
            $cursor = max($cursor, $id);
            $messages[] = [
                "id" => $id,
                "sender_id" => (int) $row["sender_id"],
                "recipient_id" => (int) $row["recipient_id"],
                "body" => $row["body"],
                "read_at" => $row["read_at"],
                "created_at" => $row["created_at"],
                "is_mine" => (int) $row["sender_id"] === $userId,
            ];
        }

        chat_json([
            "peer" => [
                "id" => (int) $peer["id"],
                "name" => $peer["name"],
                "username" => $peer["username"],
                "role" => $peer["role"],
            ],
            "messages" => $messages,
            "read_ids" => $readIds,
            "cursor" => $cursor,
        ]);
    }

    $conn->close();
    chat_json(["error" => "Unknown action."], 400);
} catch (mysqli_sql_exception $error) {
    if ($conn) {
        $conn->close();
    }
    error_log("Chat API error: " . $error->getMessage());
    chat_json(["error" => "Chat is temporarily unavailable."], 500);
}
