<?php
/**
 * Records an activity entry in audit_logs without ever breaking the primary action.
 */
function audit_log(
    mysqli $conn,
    string $action,
    string $entityType,
    ?int $entityId,
    string $targetLabel = "",
    ?string $oldValue = null,
    ?string $newValue = null,
    string $details = "",
    ?int $actorId = null,
    ?string $actorName = null,
    ?string $actorRole = null
): void {
    try {
        if ($actorId === null && isset($_SESSION["user_id"])) {
            $actorId = (int) $_SESSION["user_id"];
        }
        if ($actorRole === null) {
            $actorRole = isset($_SESSION["role"]) && is_string($_SESSION["role"]) ? $_SESSION["role"] : "system";
        }
        if ($actorName === null) {
            if (isset($_SESSION["username"]) && is_string($_SESSION["username"]) && $_SESSION["username"] !== "") {
                $actorName = $_SESSION["username"];
            } else {
                $actorName = "System";
            }
        }

        $action = mb_substr($action, 0, 64, "UTF-8");
        $entityType = mb_substr($entityType, 0, 32, "UTF-8");
        $actorName = mb_substr($actorName, 0, 255, "UTF-8");
        $actorRole = mb_substr($actorRole, 0, 20, "UTF-8");
        $targetLabel = mb_substr($targetLabel, 0, 255, "UTF-8");
        $oldValue = $oldValue !== null ? mb_substr($oldValue, 0, 255, "UTF-8") : null;
        $newValue = $newValue !== null ? mb_substr($newValue, 0, 255, "UTF-8") : null;
        $details = mb_substr($details, 0, 500, "UTF-8");
        $ip = isset($_SERVER["REMOTE_ADDR"]) && is_string($_SERVER["REMOTE_ADDR"])
            ? substr($_SERVER["REMOTE_ADDR"], 0, 45)
            : "";

        $stmt = $conn->prepare(
            "INSERT INTO audit_logs
                (actor_id, actor_name, actor_role, action, entity_type, entity_id, target_label, old_value, new_value, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param(
            "issssisssss",
            $actorId,
            $actorName,
            $actorRole,
            $action,
            $entityType,
            $entityId,
            $targetLabel,
            $oldValue,
            $newValue,
            $details,
            $ip
        );
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $error) {
        error_log("Audit log write failed: " . $error->getMessage());
    }
}
