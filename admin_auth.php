<?php
require_once __DIR__ . "/auth_check.php";
require_once __DIR__ . "/db.php";

$adminJsonResponse = defined("AUTH_JSON_RESPONSE") && AUTH_JSON_RESPONSE;

if (!isset($_SESSION["user_id"])) {
    auth_reject($adminJsonResponse, false);
}

if (($_SESSION["role"] ?? null) !== "admin") {
    if ($adminJsonResponse) {
        http_response_code(403);
        header("Content-Type: application/json; charset=utf-8");
        echo json_encode(["error" => "forbidden", "events" => [], "cursor" => 0]);
        exit();
    }
    header("Location: employee_dashboard.php");
    exit();
}

// Verify the admin account still exists and has not been demoted.
$adminCheckConn = db_connect();
$adminCheckId = (int) $_SESSION["user_id"];
$adminCheckStmt = $adminCheckConn->prepare("SELECT role FROM signup WHERE id = ?");
$adminCheckStmt->bind_param("i", $adminCheckId);
$adminCheckStmt->execute();
$adminCheckRow = $adminCheckStmt->get_result()->fetch_assoc();
$adminCheckStmt->close();
$adminCheckConn->close();

if (!$adminCheckRow) {
    $_SESSION = [];
    auth_clear_session_cookie();
    session_destroy();
    auth_reject($adminJsonResponse, true);
}

if ($adminCheckRow["role"] !== "admin") {
    $_SESSION["role"] = $adminCheckRow["role"];
    if ($adminJsonResponse) {
        http_response_code(403);
        header("Content-Type: application/json; charset=utf-8");
        echo json_encode(["error" => "forbidden", "events" => [], "cursor" => 0]);
        exit();
    }
    header("Location: " . ($adminCheckRow["role"] === "user" ? "employee_dashboard.php" : "login.html?error=expired"));
    exit();
}
