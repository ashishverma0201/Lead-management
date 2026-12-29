<?php
function rate_limit_client_ip(): string
{
    $ip = $_SERVER["REMOTE_ADDR"] ?? "";
    return is_string($ip) && $ip !== "" ? substr($ip, 0, 45) : "unknown";
}

/**
 * Checks whether the current client IP has reached its limit for an action.
 * Returns remaining wait seconds (> 0) when blocked, or 0 when allowed.
 */
function rate_limit_check(mysqli $conn, string $bucket, int $maxHits, int $windowSeconds): int
{
    $bucket = substr($bucket, 0, 64);
    $ip = rate_limit_client_ip();

    // Opportunistically prune old rows beyond 24 hours.
    $conn->query("DELETE FROM rate_limits WHERE hit_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");

    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS hit_count,
                TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(hit_at), INTERVAL ? SECOND)) AS retry_seconds
         FROM rate_limits
         WHERE bucket = ?
           AND ip_address = ?
           AND hit_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)"
    );
    $stmt->bind_param("issi", $windowSeconds, $bucket, $ip, $windowSeconds);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ((int) ($row["hit_count"] ?? 0) >= $maxHits) {
        return max(1, (int) ($row["retry_seconds"] ?? $windowSeconds));
    }
    return 0;
}

function rate_limit_record(mysqli $conn, string $bucket): void
{
    $bucket = substr($bucket, 0, 64);
    $ip = rate_limit_client_ip();
    $stmt = $conn->prepare("INSERT INTO rate_limits (bucket, ip_address, hit_at) VALUES (?, ?, NOW())");
    $stmt->bind_param("ss", $bucket, $ip);
    $stmt->execute();
    $stmt->close();
}
