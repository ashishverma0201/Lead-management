<?php
require_once __DIR__ . "/security_headers.php";
require_once __DIR__ . "/db.php";

header("Cache-Control: private, no-store, max-age=0");
header("Pragma: no-cache");
header("X-Content-Type-Options: nosniff");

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

if (
    !isset($_SESSION["customer_id"]) ||
    !is_int($_SESSION["customer_id"]) ||
    $_SESSION["customer_id"] < 1 ||
    ($_SESSION["role"] ?? null) !== "customer" ||
    (
        isset($_SESSION["last_activity"]) &&
        is_int($_SESSION["last_activity"]) &&
        time() - $_SESSION["last_activity"] > 900
    )
) {
    http_response_code(404);
    exit();
}

$conn = null;
try {
    $conn = db_connect();
    $statement = $conn->prepare(
        "SELECT profile_image_path
         FROM customers
         WHERE customer_id = ? AND email_verified_at IS NOT NULL
         LIMIT 1"
    );
    $statement->bind_param("i", $_SESSION["customer_id"]);
    $statement->execute();
    $customer = $statement->get_result()->fetch_assoc();
    $statement->close();
    $conn->close();
} catch (mysqli_sql_exception $error) {
    if ($conn) {
        $conn->close();
    }
    error_log("Customer profile image lookup failed: " . $error->getMessage());
    http_response_code(500);
    exit();
}

$imageName = is_array($customer) && isset($customer["profile_image_path"]) && is_string($customer["profile_image_path"])
    ? $customer["profile_image_path"]
    : "";
$customerId = (string) $_SESSION["customer_id"];
$imagePattern = '/\A' . preg_quote($customerId, '/') . '_[a-f0-9]{64}\.(jpg|png|webp)\z/D';
if (!is_string($imageName) || !preg_match($imagePattern, $imageName, $matches)) {
    http_response_code(404);
    exit();
}

$imagePath = dirname(__DIR__) . DIRECTORY_SEPARATOR . "customer-profile-uploads" . DIRECTORY_SEPARATOR . $imageName;
if (!is_file($imagePath) || !is_readable($imagePath)) {
    http_response_code(404);
    exit();
}

$contentTypes = [
    "jpg" => "image/jpeg",
    "png" => "image/png",
    "webp" => "image/webp",
];
$extension = $matches[1];
header("Content-Type: " . $contentTypes[$extension]);
header("Content-Length: " . (string) filesize($imagePath));
header("Content-Disposition: inline; filename=\"profile." . $extension . "\"");
readfile($imagePath);
