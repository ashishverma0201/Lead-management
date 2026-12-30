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

$email = isset($_POST["email"]) && is_string($_POST["email"])
    ? mb_strtolower(trim($_POST["email"]), "UTF-8")
    : "";
$password = isset($_POST["password"]) && is_string($_POST["password"])
    ? $_POST["password"]
    : "";

if (
    $email === "" ||
    mb_strlen($email, "UTF-8") > 254 ||
    !filter_var($email, FILTER_VALIDATE_EMAIL) ||
    $password === ""
) {
    header("Location: customer_login.html?error=fields");
    exit();
}

const LOGIN_RATE_WINDOW_MINUTES = 15;
const LOGIN_MAX_ATTEMPTS_PER_USER_IP = 5;
const LOGIN_MAX_ATTEMPTS_PER_IP = 20;

$clientIp = isset($_SERVER["REMOTE_ADDR"]) && is_string($_SERVER["REMOTE_ADDR"])
    ? substr($_SERVER["REMOTE_ADDR"], 0, 45)
    : "unknown";
$emailKey = mb_substr(mb_strtolower($email, "UTF-8"), 0, 255, "UTF-8");

$conn = null;
try {
    $conn = db_connect();

    // Opportunistically prune attempts older than 24 hours.
    $conn->query("DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");

    // Check per-(IP, email) failed attempts within the active window.
    $userLimitStmt = $conn->prepare(
        "SELECT COUNT(*) AS attempt_count,
                TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(attempted_at), INTERVAL 15 MINUTE)) AS retry_seconds
         FROM login_attempts
         WHERE ip_address = ?
           AND username_key = ?
           AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $userLimitStmt->bind_param("ss", $clientIp, $emailKey);
    $userLimitStmt->execute();
    $userLimit = $userLimitStmt->get_result()->fetch_assoc();
    $userLimitStmt->close();

    // Check per-IP failed attempts across all emails to deter brute-force spraying.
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
        header("Location: customer_login.html?error=rate_limited&retry=" . $retryMinutes);
        exit();
    }

    $statement = $conn->prepare(
        "SELECT customer_id, full_name, email, password_hash, email_verified_at
         FROM customers
         WHERE email = ?
         LIMIT 1"
    );
    $statement->bind_param("s", $email);
    $statement->execute();
    $account = $statement->get_result()->fetch_assoc();
    $statement->close();

    $dummyPasswordHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    $passwordHash = $account ? (string) $account["password_hash"] : $dummyPasswordHash;
    $passwordMatches = password_verify($password, $passwordHash);
    if (!$account || !$passwordMatches) {
        $recordStmt = $conn->prepare(
            "INSERT INTO login_attempts (ip_address, username_key, attempted_at) VALUES (?, ?, NOW())"
        );
        $recordStmt->bind_param("ss", $clientIp, $emailKey);
        $recordStmt->execute();
        $recordStmt->close();
        $conn->close();
        header("Location: customer_login.html?error=credentials");
        exit();
    }

    // Block login if email is not verified yet.
    if ($account["email_verified_at"] === null) {
        $conn->close();
        header("Location: customer_login.html?error=unverified");
        exit();
    }

    // Clear failed attempts for this (IP, email) pair after a successful login.
    $clearStmt = $conn->prepare("DELETE FROM login_attempts WHERE ip_address = ? AND username_key = ?");
    $clearStmt->bind_param("ss", $clientIp, $emailKey);
    $clearStmt->execute();
    $clearStmt->close();

    audit_log(
        $conn,
        "login_success",
        "auth",
        (int) $account["customer_id"],
        $account["email"],
        null,
        "Customer login",
        "",
        null,
        $account["email"],
        "customer"
    );
    $conn->close();
} catch (mysqli_sql_exception $error) {
    if ($conn) {
        $conn->close();
    }
    error_log("Login lookup failed: " . $error->getMessage());
    header("Location: customer_login.html?error=unavailable");
    exit();
}

session_regenerate_id(true);
$_SESSION["customer_id"] = (int) $account["customer_id"];
$_SESSION["customer_name"] = $account["full_name"];
$_SESSION["email"] = $account["email"];
$_SESSION["role"] = "customer";
$_SESSION["last_activity"] = time();

header("Location: customer_dashboard.php");
exit();