<?php
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/rate_limit.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/vendor/autoload.php";

use PHPMailer\PHPMailer\PHPMailer;

function reset_redirect(string $query): void
{
    header("Location: forgot_password.html" . $query);
    exit();
}

function reset_env(string $name): string
{
    $value = getenv($name);
    if (is_string($value) && $value !== "") {
        return $value;
    }

    if (function_exists("apache_getenv")) {
        $value = apache_getenv($name);
        if (is_string($value) && $value !== "") {
            return $value;
        }
    }

    $value = $_SERVER[$name] ?? "";
    return is_string($value) ? $value : "";
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Please use the forgot password form.");
}
csrf_require_same_origin();

if (!isset($_POST["email"]) || !is_string($_POST["email"])) {
    reset_redirect("?error=fields");
}

$email = trim($_POST["email"]);
if ($email === "" || mb_strlen($email, "UTF-8") > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    reset_redirect("?error=fields");
}

$smtpHost = reset_env("SMTP_HOST") ?: "smtp.gmail.com";
$smtpUser = reset_env("SMTP_USERNAME");
$smtpPassword = reset_env("SMTP_PASSWORD");
$smtpFrom = reset_env("SMTP_FROM") ?: $smtpUser;
$smtpFromName = reset_env("SMTP_FROM_NAME") ?: "Account Verification";
if (strtolower($smtpHost) === "smtp.gmail.com") {
    $smtpPassword = str_replace(" ", "", $smtpPassword);
}
if (!$smtpUser || !$smtpPassword || !$smtpFrom) {
    error_log("Password reset email is not configured: set SMTP_USERNAME, SMTP_PASSWORD, and SMTP_FROM.");
    reset_redirect("?error=mail_config");
}

$conn = null;
$insertedResetId = 0;
try {
    $conn = db_connect();
    $retrySeconds = rate_limit_check($conn, "forgot_password", 5, 900);
    if ($retrySeconds > 0) {
        $conn->close();
        header("Retry-After: " . $retrySeconds);
        reset_redirect("?error=rate_limited");
    }
    rate_limit_record($conn, "forgot_password");

    $statement = $conn->prepare("SELECT id, name, email, is_verified FROM signup WHERE email = ?");
    $statement->bind_param("s", $email);
    $statement->execute();
    $account = $statement->get_result()->fetch_assoc();
    $statement->close();

    // Return the same success message whether or not the email exists.
    if (!$account || (int) $account["is_verified"] !== 1) {
        $conn->close();
        reset_redirect("?sent=1");
    }

    $userId = (int) $account["id"];
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash("sha256", $token);

    $conn->begin_transaction();
    $deleteOld = $conn->prepare("DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL");
    $deleteOld->bind_param("i", $userId);
    $deleteOld->execute();
    $deleteOld->close();

    $insert = $conn->prepare(
        "INSERT INTO password_resets (user_id, token_hash, expires_at)
         VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))"
    );
    $insert->bind_param("is", $userId, $tokenHash);
    $insert->execute();
    $insertedResetId = $conn->insert_id;
    $insert->close();
    $conn->commit();

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $smtpHost;
    $mail->SMTPAuth = true;
    $mail->Username = $smtpUser;
    $mail->Password = $smtpPassword;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = (int) (reset_env("SMTP_PORT") ?: 587);
    $mail->setFrom($smtpFrom, $smtpFromName);
    $mail->addAddress($account["email"], $account["name"]);

    $isHttps = !empty($_SERVER["HTTPS"]) && strtolower($_SERVER["HTTPS"]) !== "off";
    $scheme = $isHttps ? "https" : "http";
    $rawHost = $_SERVER["HTTP_HOST"] ?? "localhost";
    $host = (is_string($rawHost) && preg_match('/\A[a-zA-Z0-9.-]+(?::\d{1,5})?\z/', $rawHost))
        ? $rawHost
        : "localhost";
    $baseDir = rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"] ?? "/")), "/");
    $resetLink = "{$scheme}://{$host}{$baseDir}/reset_password.php?token=" . rawurlencode($token);

    $safeName = htmlspecialchars($account["name"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
    $safeLink = htmlspecialchars($resetLink, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
    $mail->isHTML(true);
    $mail->Subject = "Reset your password";
    $mail->Body = "Hi {$safeName},<br><br>We received a request to reset your password. <a href=\"{$safeLink}\">Click here to set a new password</a>. This link expires in 1 hour.<br><br>If you did not request this, you can safely ignore this email.";
    $mail->AltBody = "Reset your password within 1 hour: {$resetLink}";
    $mail->send();
    $conn->close();

    reset_redirect("?sent=1");
} catch (mysqli_sql_exception $error) {
    if ($conn) {
        try {
            $conn->rollback();
        } catch (Throwable $ignore) {
        }
        $conn->close();
    }
    error_log("Password reset DB failed: " . $error->getMessage());
    reset_redirect("?error=unavailable");
} catch (Throwable $error) {
    if ($conn && $insertedResetId > 0) {
        try {
            $cleanup = $conn->prepare("DELETE FROM password_resets WHERE id = ? AND used_at IS NULL");
            $cleanup->bind_param("i", $insertedResetId);
            $cleanup->execute();
            $cleanup->close();
        } catch (Throwable $cleanupError) {
            error_log("Could not remove password reset token after mail failure: " . $cleanupError->getMessage());
        }
    }
    if ($conn) {
        $conn->close();
    }
    error_log("Password reset mail failed: " . $error->getMessage());
    reset_redirect("?error=unavailable");
}
