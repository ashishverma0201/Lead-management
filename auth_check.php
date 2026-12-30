<?php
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

$authJsonResponse = defined("AUTH_JSON_RESPONSE") && AUTH_JSON_RESPONSE;
$authSkipActivityUpdate = defined("AUTH_SKIP_ACTIVITY_UPDATE") && AUTH_SKIP_ACTIVITY_UPDATE;

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

function auth_reject(bool $asJson, bool $expired = false): void
{
    if ($asJson) {
        http_response_code(401);
        header("Content-Type: application/json; charset=utf-8");
        echo json_encode([
            "error" => $expired ? "session_expired" : "unauthenticated",
            "events" => [],
            "cursor" => 0,
        ]);
        exit();
    }
    header("Location: login.html" . ($expired ? "?error=expired" : ""));
    exit();
}

function auth_clear_session_cookie(): void
{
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
}

if (!isset($_SESSION["user_id"]) || !isset($_SESSION["username"])) {
    auth_reject($authJsonResponse, false);
}

// Sign out after 15 minutes without activity.
if (
    isset($_SESSION["last_activity"]) &&
    is_int($_SESSION["last_activity"]) &&
    time() - $_SESSION["last_activity"] > 900
) {
    $_SESSION = [];
    auth_clear_session_cookie();
    session_destroy();
    auth_reject($authJsonResponse, true);
}

require_once __DIR__ . "/db.php";
$authConnection = db_connect();
$authUserId = (int) $_SESSION["user_id"];
$authStatement = $authConnection->prepare("SELECT role, is_verified FROM signup WHERE id = ?");
$authStatement->bind_param("i", $authUserId);
$authStatement->execute();
$authAccount = $authStatement->get_result()->fetch_assoc();
$authStatement->close();
$authConnection->close();

if (
    !$authAccount ||
    (int) $authAccount["is_verified"] !== 1 ||
    !in_array($authAccount["role"], ["admin", "user"], true)
) {
    $_SESSION = [];
    auth_clear_session_cookie();
    session_destroy();
    auth_reject($authJsonResponse, true);
}

$_SESSION["role"] = $authAccount["role"];

if (!$authSkipActivityUpdate) {
    $_SESSION["last_activity"] = time();
}