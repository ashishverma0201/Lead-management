<?php
function csrf_host_from_url(string $url): ?string
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts["host"])) {
        return null;
    }
    $host = strtolower($parts["host"]);
    if (isset($parts["port"])) {
        $host .= ":" . (int) $parts["port"];
    }
    return $host;
}

/**
 * Rejects cross-site POST requests using Sec-Fetch-Site, Origin, and Referer headers.
 */
function csrf_require_same_origin(): void
{
    $fetchSite = strtolower((string) ($_SERVER["HTTP_SEC_FETCH_SITE"] ?? ""));
    if ($fetchSite === "cross-site") {
        http_response_code(403);
        exit("Cross-site request blocked.");
    }

    $serverHost = strtolower((string) ($_SERVER["HTTP_HOST"] ?? ""));
    if ($serverHost === "") {
        return;
    }
    // Strip default :80 / :443 ports for reliable comparison.
    $normalize = static fn(string $h): string => (string) preg_replace('/:(80|443)\z/', "", $h);
    $expected = $normalize($serverHost);

    if (isset($_SERVER["HTTP_ORIGIN"])) {
        $origin = (string) $_SERVER["HTTP_ORIGIN"];
        $originHost = ($origin === "null") ? null : csrf_host_from_url($origin);
        if ($originHost === null || $normalize($originHost) !== $expected) {
            http_response_code(403);
            exit("Cross-site request blocked.");
        }
        return;
    }

    if (isset($_SERVER["HTTP_REFERER"])) {
        $refererHost = csrf_host_from_url((string) $_SERVER["HTTP_REFERER"]);
        if ($refererHost === null || $normalize($refererHost) !== $expected) {
            http_response_code(403);
            exit("Cross-site request blocked.");
        }
    }
}

function csrf_get_token(string $key = "csrf_token"): string
{
    if (!isset($_SESSION[$key]) || !is_string($_SESSION[$key]) || strlen($_SESSION[$key]) < 32) {
        $_SESSION[$key] = bin2hex(random_bytes(32));
    }
    return $_SESSION[$key];
}

function csrf_verify_token(mixed $postedToken, string $key = "csrf_token"): bool
{
    if (!isset($_SESSION[$key]) || !is_string($_SESSION[$key]) || !is_string($postedToken)) {
        return false;
    }
    return hash_equals($_SESSION[$key], $postedToken);
}
