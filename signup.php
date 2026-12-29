<?php
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/rate_limit.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/vendor/autoload.php";

use PHPMailer\PHPMailer\PHPMailer;

function signup_redirect(string $query): void
{
    header("Location: signUp.html" . $query);
    exit();
}

function signup_env(string $name): string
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
    exit("Please use the sign-up form.");
}
csrf_require_same_origin();

foreach (["name", "username", "email", "password", "confirm_password"] as $field) {
    if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
        signup_redirect("?error=fields");
    }
}

$name = trim($_POST["name"]);
$username = trim($_POST["username"]);
$email = trim($_POST["email"]);
$password = $_POST["password"];
$confirmPassword = $_POST["confirm_password"];

if ($name === "" || mb_strlen($name, "UTF-8") > 255 || $username === "" || mb_strlen($username, "UTF-8") > 255 ||
    !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email, "UTF-8") > 255 ||
    strlen($password) < 8 || strlen($password) > 72) {
    signup_redirect("?error=fields");
}
if ($password !== $confirmPassword) {
    signup_redirect("?error=password_mismatch");
}

$smtpHost = signup_env("SMTP_HOST") ?: "smtp.gmail.com";
$smtpUser = signup_env("SMTP_USERNAME");
$smtpPassword = signup_env("SMTP_PASSWORD");
$smtpFrom = signup_env("SMTP_FROM") ?: $smtpUser;
$smtpFromName = signup_env("SMTP_FROM_NAME") ?: "Account Verification";
if (strtolower($smtpHost) === "smtp.gmail.com") {
    $smtpPassword = str_replace(" ", "", $smtpPassword);
}
if (!$smtpUser || !$smtpPassword || !$smtpFrom) {
    error_log("Signup email is not configured: set SMTP_USERNAME, SMTP_PASSWORD, and SMTP_FROM.");
    signup_redirect("?error=mail_config");
}

$conn = null;
$pendingId = 0;
try {
    $conn = db_connect();
    $retrySeconds = rate_limit_check($conn, "signup", 5, 3600);
    if ($retrySeconds > 0) {
        $conn->close();
        header("Retry-After: " . $retrySeconds);
        signup_redirect("?error=rate_limited");
    }
    rate_limit_record($conn, "signup");

    // Clean up expired unverified temporary signup requests so emails/usernames free up.
    $conn->query("DELETE FROM pending_signups WHERE is_email_verified = 0 AND token_expires_at < NOW()");

    // Reject if username or email is already permanently registered in signup.
    $existsStmt = $conn->prepare("SELECT id FROM signup WHERE username = ? OR email = ? LIMIT 1");
    $existsStmt->bind_param("ss", $username, $email);
    $existsStmt->execute();
    $alreadyPermanent = $existsStmt->get_result()->num_rows > 0;
    $existsStmt->close();
    if ($alreadyPermanent) {
        $conn->close();
        signup_redirect("?error=duplicate");
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $token = bin2hex(random_bytes(32));

    // Store ONLY temporarily in pending_signups until email verified AND admin approved.
    $statement = $conn->prepare(
        "INSERT INTO pending_signups (name, username, email, password, verification_token, token_expires_at, is_email_verified)
         VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), 0)"
    );
    $statement->bind_param("sssss", $name, $username, $email, $passwordHash, $token);
    $statement->execute();
    $pendingId = $conn->insert_id;
    $statement->close();

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $smtpHost;
    $mail->SMTPAuth = true;
    $mail->Username = $smtpUser;
    $mail->Password = $smtpPassword;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = (int) (signup_env("SMTP_PORT") ?: 587);
    $mail->setFrom($smtpFrom, $smtpFromName);
    $mail->addAddress($email, $name);
    $isHttps = !empty($_SERVER["HTTPS"]) && strtolower($_SERVER["HTTPS"]) !== "off";
    $scheme = $isHttps ? "https" : "http";
    $rawHost = $_SERVER["HTTP_HOST"] ?? "localhost";
    $host = (is_string($rawHost) && preg_match('/\A[a-zA-Z0-9.-]+(?::\d{1,5})?\z/', $rawHost))
        ? $rawHost
        : "localhost";
    $baseDir = rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"] ?? "/")), "/");
    $verifyLink = "{$scheme}://{$host}{$baseDir}/verify.php?token=" . rawurlencode($token);
    $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
    $safeLink = htmlspecialchars($verifyLink, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
    $mail->isHTML(true);
    $mail->Subject = "Verify your email address";
    $mail->Body = "Hi {$safeName},<br><br>Please <a href=\"{$safeLink}\">verify your email address</a> within 24 hours. After verification, your request will be sent to the administrator for approval. You will receive an email once your account is approved.";
    $mail->AltBody = "Verify your email address within 24 hours: {$verifyLink}\n\nAfter verification, your request will be sent to the administrator for approval.";
    $mail->send();
    $conn->close();
    header("Location: login.html?verify_sent=1");
    exit();
} catch (mysqli_sql_exception $error) {
    if ($conn && $pendingId > 0) {
        try {
            $cleanup = $conn->prepare("DELETE FROM pending_signups WHERE id = ? AND is_email_verified = 0");
            $cleanup->bind_param("i", $pendingId);
            $cleanup->execute();
            $cleanup->close();
        } catch (mysqli_sql_exception $cleanupError) {
            error_log("Could not remove pending signup after failure: " . $cleanupError->getMessage());
        }
    }
    if ($conn) {
        $conn->close();
    }
    if ($error->getCode() === 1062) {
        signup_redirect("?error=duplicate");
    }
    error_log("Account signup failed: " . $error->getMessage());
    signup_redirect("?error=unavailable");
} catch (Throwable $error) {
    if ($conn && $pendingId > 0) {
        try {
            $cleanup = $conn->prepare("DELETE FROM pending_signups WHERE id = ? AND is_email_verified = 0");
            $cleanup->bind_param("i", $pendingId);
            $cleanup->execute();
            $cleanup->close();
        } catch (Throwable $cleanupError) {
            error_log("Could not remove pending signup after failure: " . $cleanupError->getMessage());
        }
    }
    if ($conn) {
        $conn->close();
    }
    error_log("Signup mail failed: " . $error->getMessage());
    signup_redirect("?error=unavailable");
}
