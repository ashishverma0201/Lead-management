<?php
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
$isHttps = !empty($_SERVER["HTTPS"]) && strtolower($_SERVER["HTTPS"]) !== "off";
session_set_cookie_params([
    "lifetime" => 0,
    "path" => "/",
    "secure" => $isHttps,
    "httponly" => true,
    "samesite" => "Lax",
]);
session_start();
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/audit_log.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Please use the login form.");
}
csrf_require_same_origin();

$username = isset($_POST["username"]) && is_string($_POST["username"])
    ? trim($_POST["username"])
    : "";
$password = isset($_POST["password"]) && is_string($_POST["password"])
    ? $_POST["password"]
    : "";

if ($username === "" || $password === "") {
    header("Location: login.html?error=fields");
    exit();
}

const LOGIN_RATE_WINDOW_MINUTES = 15;
const LOGIN_MAX_ATTEMPTS_PER_USER_IP = 5;
const LOGIN_MAX_ATTEMPTS_PER_IP = 20;

$clientIp = isset($_SERVER["REMOTE_ADDR"]) && is_string($_SERVER["REMOTE_ADDR"])
    ? substr($_SERVER["REMOTE_ADDR"], 0, 45)
    : "unknown";
$usernameKey = mb_substr(mb_strtolower($username, "UTF-8"), 0, 255, "UTF-8");

$conn = null;
try {
    $conn = db_connect();

    // Opportunistically prune attempts older than 24 hours.
    $conn->query("DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");

    // Check per-(IP, username) failed attempts within the active window.
    $userLimitStmt = $conn->prepare(
        "SELECT COUNT(*) AS attempt_count,
                TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(attempted_at), INTERVAL 15 MINUTE)) AS retry_seconds
         FROM login_attempts
         WHERE ip_address = ?
           AND username_key = ?
           AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $userLimitStmt->bind_param("ss", $clientIp, $usernameKey);
    $userLimitStmt->execute();
    $userLimit = $userLimitStmt->get_result()->fetch_assoc();
    $userLimitStmt->close();

    // Check per-IP failed attempts across all usernames to deter username spraying.
    $ipLimitStmt = $conn->prepare(
        "SELECT COUNT(*) AS attempt_count,
                TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(attempted_at), INTERVAL 15 MINUTE)) AS retry_seconds
         FROM login_attempts
         WHERE ip_address = ?
           AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $ipLimitStmt->bind_param("s", $clientIp);
    $ipLimitStmt->execute();
    $ipLimit = $ipLimitStmt->get_result()->fetch_assoc();
    $ipLimitStmt->close();

    $retrySeconds = 0;
    if ((int) $userLimit["attempt_count"] >= LOGIN_MAX_ATTEMPTS_PER_USER_IP) {
        $retrySeconds = max($retrySeconds, (int) ($userLimit["retry_seconds"] ?? 60));
    }
    if ((int) $ipLimit["attempt_count"] >= LOGIN_MAX_ATTEMPTS_PER_IP) {
        $retrySeconds = max($retrySeconds, (int) ($ipLimit["retry_seconds"] ?? 60));
    }

    if ($retrySeconds > 0) {
        $conn->close();
        $retryMinutes = max(1, (int) ceil($retrySeconds / 60));
        header("Retry-After: " . $retrySeconds);
        header("Location: login.html?error=rate_limited&retry=" . $retryMinutes);
        exit();
    }

    $statement = $conn->prepare("SELECT id, password, role, is_verified FROM signup WHERE username = ?");
    $statement->bind_param("s", $username);
    $statement->execute();
    $account = $statement->get_result()->fetch_assoc();
    $statement->close();

    if (!$account || !password_verify($password, $account["password"])) {
        // Check if this user has a temporary pending registration (only reveal status if password matches).
        $pendingStmt = $conn->prepare(
            "SELECT password, is_email_verified FROM pending_signups WHERE username = ? LIMIT 1"
        );
        $pendingStmt->bind_param("s", $username);
        $pendingStmt->execute();
        $pending = $pendingStmt->get_result()->fetch_assoc();
        $pendingStmt->close();

        if ($pending && password_verify($password, $pending["password"])) {
            $conn->close();
            if ((int) $pending["is_email_verified"] === 1) {
                header("Location: login.html?error=pending_approval");
            } else {
                header("Location: login.html?error=unverified");
            }
            exit();
        }

        $recordStmt = $conn->prepare(
            "INSERT INTO login_attempts (ip_address, username_key, attempted_at) VALUES (?, ?, NOW())"
        );
        $recordStmt->bind_param("ss", $clientIp, $usernameKey);
        $recordStmt->execute();
        $recordStmt->close();
        $conn->close();
        header("Location: login.html?error=credentials");
        exit();
    }

    // Block login if email is not verified yet (do not penalize valid credentials).
    if ((int) $account["is_verified"] !== 1) {
        $conn->close();
        header("Location: login.html?error=unverified");
        exit();
    }

    // Clear failed attempts for this (IP, username) pair after a successful login.
    $clearStmt = $conn->prepare("DELETE FROM login_attempts WHERE ip_address = ? AND username_key = ?");
    $clearStmt->bind_param("ss", $clientIp, $usernameKey);
    $clearStmt->execute();
    $clearStmt->close();

    audit_log(
        $conn,
        "login_success",
        "auth",
        (int) $account["id"],
        "@" . $username,
        null,
        $account["role"] === "admin" ? "Admin login" : "Employee login",
        "",
        (int) $account["id"],
        $username,
        $account["role"]
    );
    $conn->close();
} catch (mysqli_sql_exception $error) {
    if ($conn) {
        $conn->close();
    }
    error_log("Login lookup failed: " . $error->getMessage());
    header("Location: login.html?error=unavailable");
    exit();
}

session_regenerate_id(true);
$_SESSION["user_id"] = (int) $account["id"];
$_SESSION["username"] = $username;
$_SESSION["role"] = $account["role"];
$_SESSION["last_activity"] = time();

if ($account["role"] === "admin") {
    header("Location: admin_dashboard.php");
} elseif ($account["role"] === "user") {
    header("Location: employee_dashboard.php");
} else {
    session_unset();
    session_destroy();
    header("Location: login.html?error=unavailable");
}
exit();

