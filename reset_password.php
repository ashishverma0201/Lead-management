<?php
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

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

require_once __DIR__ . "/db.php";

$csrfToken = $_SESSION["reset_csrf_token"] ?? bin2hex(random_bytes(32));
$_SESSION["reset_csrf_token"] = $csrfToken;

$rawToken = $_SERVER["REQUEST_METHOD"] === "POST"
    ? ($_POST["token"] ?? "")
    : ($_GET["token"] ?? "");
$token = is_string($rawToken) ? $rawToken : "";
$tokenValidFormat = (bool) preg_match('/\A[a-f0-9]{64}\z/', $token);
$tokenActive = false;
$formError = "";
$fatalError = "";

function reset_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}

$conn = null;
if (!$tokenValidFormat) {
    http_response_code(400);
    $fatalError = "This password reset link is invalid or expired.";
} else {
    $tokenHash = hash("sha256", $token);
    try {
        $conn = db_connect();
        if ($_SERVER["REQUEST_METHOD"] === "POST") {
            $postedToken = $_POST["csrf_token"] ?? "";
            $password = isset($_POST["password"]) && is_string($_POST["password"]) ? $_POST["password"] : "";
            $confirmPassword = isset($_POST["confirm_password"]) && is_string($_POST["confirm_password"]) ? $_POST["confirm_password"] : "";

            if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
                $tokenActive = true;
                $formError = "Your session token expired. Please try again.";
            } elseif (strlen($password) < 8 || strlen($password) > 72) {
                $tokenActive = true;
                $formError = "Password must be between 8 and 72 characters.";
            } elseif ($password !== $confirmPassword) {
                $tokenActive = true;
                $formError = "Passwords do not match.";
            } else {
                $conn->begin_transaction();
                $lookup = $conn->prepare(
                    "SELECT id, user_id
                     FROM password_resets
                     WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
                     FOR UPDATE"
                );
                $lookup->bind_param("s", $tokenHash);
                $lookup->execute();
                $resetRow = $lookup->get_result()->fetch_assoc();
                $lookup->close();

                if (!$resetRow) {
                    $conn->rollback();
                    $conn->close();
                    http_response_code(400);
                    $fatalError = "This password reset link is invalid, expired, or has already been used.";
                } else {
                    $userId = (int) $resetRow["user_id"];
                    $resetId = (int) $resetRow["id"];
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                    $updateUser = $conn->prepare("UPDATE signup SET password = ? WHERE id = ?");
                    $updateUser->bind_param("si", $passwordHash, $userId);
                    $updateUser->execute();
                    $updateUser->close();

                    $markUsed = $conn->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ?");
                    $markUsed->bind_param("i", $resetId);
                    $markUsed->execute();
                    $markUsed->close();

                    $clearOthers = $conn->prepare("DELETE FROM password_resets WHERE user_id = ? AND id <> ? AND used_at IS NULL");
                    $clearOthers->bind_param("ii", $userId, $resetId);
                    $clearOthers->execute();
                    $clearOthers->close();

                    $conn->commit();
                    $conn->close();
                    unset($_SESSION["reset_csrf_token"]);
                    header("Location: login.html?reset=1");
                    exit();
                }
            }
        }

        if ($fatalError === "") {
            $lookup = $conn->prepare(
                "SELECT id
                 FROM password_resets
                 WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()"
            );
            $lookup->bind_param("s", $tokenHash);
            $lookup->execute();
            $tokenActive = $lookup->get_result()->num_rows === 1;
            $lookup->close();
            if (!$tokenActive) {
                http_response_code(400);
                $fatalError = "This password reset link is invalid, expired, or has already been used.";
            }
        }
        $conn->close();
    } catch (mysqli_sql_exception $error) {
        if ($conn) {
            try {
                $conn->rollback();
            } catch (Throwable $ignore) {
            }
            $conn->close();
        }
        error_log("Password reset failed: " . $error->getMessage());
        http_response_code(503);
        $tokenActive = false;
        $fatalError = "Password reset is temporarily unavailable. Please try again later.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate, max-age=0">
    <meta http-equiv="Pragma" content="no-cache">
    <meta http-equiv="Expires" content="0">
    <title>Reset Password</title>
    <style>
        * { box-sizing: border-box; }
        body { min-height: 100vh; margin: 0; display: grid; place-items: center; padding: 24px; font-family: Arial, sans-serif; color: #1f2937; background: linear-gradient(135deg, #dbeafe, #eef2ff); }
        .card { width: 100%; max-width: 420px; padding: 36px; border-radius: 16px; background: #fff; box-shadow: 0 18px 45px rgba(30, 64, 175, .15); }
        h1 { margin: 0 0 14px; text-align: center; color: #1e3a8a; }
        .message { margin: 0 0 18px; padding: 11px 14px; border: 1px solid #fecaca; border-radius: 8px; background: #fef2f2; color: #b91c1c; text-align: center; font-size: 14px; font-weight: 600; line-height: 1.45; }
        .form-group { margin-bottom: 18px; }
        label { display: block; margin-bottom: 7px; font-weight: 600; }
        input { width: 100%; padding: 12px 14px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 16px; outline: none; }
        input:focus { border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37, 99, 235, .15); }
        input[type="submit"] { margin-top: 6px; border: 0; background: #2563eb; color: #fff; font-weight: 700; cursor: pointer; }
        input[type="submit"]:hover { background: #1d4ed8; }
        .back-link { margin: 18px 0 0; text-align: center; font-size: 14px; }
        .back-link a { color: #2563eb; font-weight: 600; text-decoration: none; }
        .back-link a:hover { text-decoration: underline; }
        @media (max-width: 480px) { .card { padding: 28px 20px; } }
    </style>
</head>
<body>
    <main class="card">
        <h1>Reset password</h1>
        <?php if ($fatalError !== ""): ?>
            <p class="message" role="alert"><?= reset_h($fatalError) ?></p>
            <p class="back-link"><a href="forgot_password.html">Request a new reset link</a></p>
        <?php elseif ($tokenActive): ?>
            <?php if ($formError !== ""): ?>
                <p class="message" role="alert"><?= reset_h($formError) ?></p>
            <?php endif; ?>
            <form action="reset_password.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= reset_h($csrfToken) ?>">
                <input type="hidden" name="token" value="<?= reset_h($token) ?>">
                <div class="form-group">
                    <label for="password">New password:</label>
                    <input type="password" id="password" name="password" minlength="8" maxlength="72" required autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label for="confirm_password">Confirm new password:</label>
                    <input type="password" id="confirm_password" name="confirm_password" minlength="8" maxlength="72" required autocomplete="new-password">
                </div>
                <input type="submit" value="Update Password">
            </form>
        <?php endif; ?>
        <p class="back-link"><a href="login.html">Back to Sign in</a></p>
    </main>
</body>
</html>
