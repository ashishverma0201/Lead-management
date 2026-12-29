<?php
const AUTH_JSON_RESPONSE = true;
const AUTH_SKIP_ACTIVITY_UPDATE = true;
require_once __DIR__ . "/auth_check.php";
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

if (($_SESSION["role"] ?? null) !== "user") {
    http_response_code(403);
    echo json_encode(["events" => [], "cursor" => 0]);
    exit();
}

$after = filter_var($_GET["after"] ?? 0, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
if ($after === false) {
    $after = 0;
}

require_once __DIR__ . "/db.php";
$conn = db_connect();
$employeeId = (int) $_SESSION["user_id"];
$statement = $conn->prepare(
    "SELECT e.id, l.id AS lead_id, l.name, l.interest
     FROM lead_assignment_events e
     INNER JOIN leads l ON l.id = e.lead_id
     WHERE e.employee_id = ? AND e.id > ?
     ORDER BY e.id ASC
     LIMIT 30"
);
$statement->bind_param("ii", $employeeId, $after);
$statement->execute();
$events = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();
$conn->close();

$cursor = $after;
foreach ($events as &$event) {
    $event["id"] = (int) $event["id"];
    $event["lead_id"] = (int) $event["lead_id"];
    $cursor = max($cursor, $event["id"]);
}
unset($event);

echo json_encode(["events" => $events, "cursor" => $cursor], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
