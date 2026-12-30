<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

$message = 'This verification link is invalid or has expired. Please sign up again or request a new verification email.';
$verified = false;
$conn = null;

try {
    $token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';
    if (preg_match('/\A[a-f0-9]{64}\z/', $token)) {
        $conn = db_connect();
        $tokenHash = hash('sha256', $token);

        $stmt = $conn->prepare(
            'SELECT customer_id FROM customers WHERE email_verification_token_hash = ? AND email_verified_at IS NULL AND email_verification_expires_at > NOW() LIMIT 1'
        );
        $stmt->bind_param('s', $tokenHash);
        $stmt->execute();
        $customer = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($customer) {
            $customerId = (int) $customer['customer_id'];
            $update = $conn->prepare(
                'UPDATE customers SET email_verified_at = NOW(), email_verification_token_hash = NULL, email_verification_expires_at = NULL WHERE customer_id = ? AND email_verified_at IS NULL'
            );
            $update->bind_param('i', $customerId);
            $update->execute();
            if ($update->affected_rows === 1) {
                $verified = true;
                $message = 'Your email is verified. You can now log in to your customer account.';
            }
            $update->close();
        }
        $conn->close();
    }
} catch (Throwable $e) {
    if ($conn) {
        $conn->close();
    }
    error_log('Customer email verification failed: ' . $e->getMessage());
    $message = 'Verification is temporarily unavailable. Please try again later.';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Email verification</title>
  <style>
    * { box-sizing: border-box; }
    body { min-height: 100vh; margin: 0; padding: 20px; display: grid; place-items: center; background: #f3f5f9; color: #20242c; font: 16px/1.6 system-ui, sans-serif; }
    main { width: min(100%, 480px); padding: 30px; background: #fff; border: 1px solid #e2e6ee; border-radius: 14px; box-shadow: 0 12px 38px rgb(28 39 60 / 8%); text-align: center; }
    h1 { margin-top: 0; } p { color: #454d59; }
    a { display: inline-block; margin-top: 10px; padding: 11px 18px; border-radius: 7px; background: #2457c5; color: #fff; text-decoration: none; font-weight: 700; }
  </style>
</head>
<body>
  <main>
    <h1><?= $verified ? 'Email verified' : 'Email verification' ?></h1>
    <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
    <?php if ($verified): ?><a href="customer_login.html">Go to customer login</a><?php endif; ?>
  </main>
</body>
</html>
