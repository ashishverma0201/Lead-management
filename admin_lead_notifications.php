<?php
const AUTH_JSON_RESPONSE = true;
const AUTH_SKIP_ACTIVITY_UPDATE = true;
require_once __DIR__ . "/admin_auth.php";
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

$after = filter_var($_GET["after"] ?? 0, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
if ($after === false) {
    $after = 0;
}

require_once __DIR__ . "/db.php";
$conn = db_connect();
$statement = $conn->prepare(
    "SELECT id, name, interest
     FROM leads
     WHERE id > ?
     ORDER BY id ASC
     LIMIT 30"
);
$statement->bind_param("i", $after);
$statement->execute();
$events = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$statement->close();
$conn->close();

$cursor = $after;
foreach ($events as &$event) {
    $event["id"] = (int) $event["id"];
    $cursor = max($cursor, $event["id"]);
}
unset($event);

echo json_encode(["events" => $events, "cursor" => $cursor], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
