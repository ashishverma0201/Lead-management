<?php
require_once __DIR__ . "/security_headers.php";
require_once __DIR__ . "/csrf.php";

$isHttps = !empty($_SERVER["HTTPS"]) && strtolower($_SERVER["HTTPS"]) !== "off";
session_set_cookie_params([
    "lifetime" => 0,
    "path" => "/",
    "secure" => $isHttps,
    "httponly" => true,
    "samesite" => "Lax",
]);
session_start();

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    header("Allow: POST");
    exit("Please use the Log Out button.");
}

csrf_require_same_origin();

if (!csrf_verify_token($_POST["csrf_token"] ?? null)) {
    http_response_code(403);
    exit("Invalid session token. Refresh the page and try again.");
}

$redirectTo = (($_SESSION["role"] ?? null) === "customer")
    ? "customer_login.html"
    : "login.html";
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
header("Location: " . $redirectTo);
exit();
