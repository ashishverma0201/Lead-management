<?php
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/lead_mailer.php";

$token = $_GET["token"] ?? "";
if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
    http_response_code(400);
    exit("Invalid verification link.");
}

$conn = null;
try {
    $conn = db_connect();

    // Primary flow: verify temporary registration request in pending_signups.
    $pendingStmt = $conn->prepare(
        "SELECT id, name, username, email
         FROM pending_signups
         WHERE verification_token = ? AND token_expires_at > NOW() AND is_email_verified = 0
         LIMIT 1"
    );
    $pendingStmt->bind_param("s", $token);
    $pendingStmt->execute();
    $pending = $pendingStmt->get_result()->fetch_assoc();
    $pendingStmt->close();

    if ($pending) {
        $pendingId = (int) $pending["id"];
        $updatePending = $conn->prepare(
            "UPDATE pending_signups
             SET is_email_verified = 1, verified_at = NOW(), verification_token = NULL, token_expires_at = NULL
             WHERE id = ? AND is_email_verified = 0"
        );
        $updatePending->bind_param("i", $pendingId);
        $updatePending->execute();
        $verifiedPending = $updatePending->affected_rows === 1;
        $updatePending->close();

        if ($verifiedPending) {
            auth_notify_admins_pending_signup($conn, $pending);
            $conn->close();
            header("Location: login.html?pending_approval=1");
            exit();
        }
    }

    // Legacy fallback: verify any pre-existing unverified row in signup.
    $statement = $conn->prepare(
        "UPDATE signup
         SET is_verified = 1, verification_token = NULL, token_expires_at = NULL
         WHERE verification_token = ? AND token_expires_at > NOW() AND is_verified = 0"
    );
    $statement->bind_param("s", $token);
    $statement->execute();
    $verified = $statement->affected_rows === 1;
    $statement->close();
    $conn->close();

    if ($verified) {
        header("Location: login.html?verified=1");
        exit();
    }

    http_response_code(400);
    exit("This verification link is invalid, expired, or has already been used.");
} catch (mysqli_sql_exception $error) {
    if ($conn) {
        $conn->close();
    }
    error_log("Email verification failed: " . $error->getMessage());
    http_response_code(503);
    exit("Verification is temporarily unavailable. Please try again later.");
}
