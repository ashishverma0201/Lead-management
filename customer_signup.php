<?php
require_once __DIR__ . "/security_headers.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/rate_limit.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/lead_mailer.php";
require_once __DIR__ . "/customer_validation.php";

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

$csrfToken = csrf_get_token("customer_signup_csrf");
$errors = [];
$dbError = null;
$sent = false;
$fullName = "";
$email = "";
$phone = "";
$accountType = "individual";
$companyName = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_require_same_origin();

    $fullName = isset($_POST["full_name"]) && is_string($_POST["full_name"]) ? trim($_POST["full_name"]) : "";
    $email = isset($_POST["email"]) && is_string($_POST["email"]) ? strtolower(trim($_POST["email"])) : "";
    $phone = isset($_POST["phone"]) && is_string($_POST["phone"]) ? trim($_POST["phone"]) : "";
    $accountType = isset($_POST["account_type"]) && is_string($_POST["account_type"]) ? $_POST["account_type"] : "";
    $companyName = isset($_POST["company_name"]) && is_string($_POST["company_name"]) ? trim($_POST["company_name"]) : "";
    $password = isset($_POST["password"]) && is_string($_POST["password"]) ? $_POST["password"] : "";
    $confirmPassword = isset($_POST["confirm_password"]) && is_string($_POST["confirm_password"]) ? $_POST["confirm_password"] : "";
    $acceptTerms = isset($_POST["accept_terms"]) && $_POST["accept_terms"] === "1";

    if (!csrf_verify_token($_POST["csrf_token"] ?? null, "customer_signup_csrf")) {
        $errors[] = "Your session token expired. Please refresh the page and try again.";
    }
    if ($fullName === "" || mb_strlen($fullName, "UTF-8") > 120) {
        $errors[] = "Please enter your full name (max 120 characters).";
    }
    if ($email === "" || mb_strlen($email, "UTF-8") > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }
    if (!customer_phone_is_valid($phone)) {
        $errors[] = "Please enter a valid phone number (7–15 digits).";
    }
    if (!in_array($accountType, ["individual", "company"], true)) {
        $errors[] = "Please choose whether this account is for an individual or a company.";
    } elseif ($accountType === "company" && ($companyName === "" || mb_strlen($companyName, "UTF-8") > 150)) {
        $errors[] = "Please enter your company name (max 150 characters).";
    }
    if (strlen($password) < 8 || strlen($password) > 72) {
        $errors[] = "Password must be between 8 and 72 characters.";
    }
    if ($password !== $confirmPassword) {
        $errors[] = "Passwords do not match.";
    }
    if (!$acceptTerms) {
        $errors[] = "You must accept the Terms and Conditions.";
    }

    if (!$errors) {
        $conn = null;
        $insertedId = 0;
        try {
            $conn = db_connect();
            $retrySeconds = rate_limit_check($conn, "customer_signup", 5, 3600);
            if ($retrySeconds > 0) {
                $conn->close();
                header("Retry-After: " . $retrySeconds);
                $errors[] = "Too many sign-up attempts. Please wait a while and try again.";
            } else {
                rate_limit_record($conn, "customer_signup");

                // Check if this email already exists in customers.
                $checkStmt = $conn->prepare(
                    "SELECT customer_id, email_verified_at FROM customers WHERE email = ? LIMIT 1"
                );
                $checkStmt->bind_param("s", $email);
                $checkStmt->execute();
                $existing = $checkStmt->get_result()->fetch_assoc();
                $checkStmt->close();

                if ($existing && $existing["email_verified_at"] !== null) {
                    $conn->close();
                    $errors[] = "An account with this email already exists. Please log in.";
                } else {
                    $mail = lead_mail_create();
                    if ($mail === null) {
                        $conn->close();
                        $dbError = "Email verification is not configured yet. Please contact the administrator.";
                    } else {
                        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                        $token = bin2hex(random_bytes(32));
                        $tokenHash = hash("sha256", $token);

                        if ($existing) {
                            $customerId = (int) $existing["customer_id"];
                            $upd = $conn->prepare(
                                "UPDATE customers
                                 SET full_name = ?,
                                     phone = ?,
                                     account_type = ?,
                                     company_name = ?,
                                     password_hash = ?,
                                     email_verification_token_hash = ?,
                                     email_verification_expires_at = DATE_ADD(NOW(), INTERVAL 24 HOUR),
                                     email_verification_sent_at = NOW()
                                 WHERE customer_id = ? AND email_verified_at IS NULL"
                            );
                            $storedCompanyName = $accountType === "company" ? $companyName : null;
                            $upd->bind_param("ssssssi", $fullName, $phone, $accountType, $storedCompanyName, $passwordHash, $tokenHash, $customerId);
                            $upd->execute();
                            $upd->close();
                        } else {
                            $ins = $conn->prepare(
                                "INSERT INTO customers
                                    (full_name, email, phone, account_type, company_name, password_hash, email_verification_token_hash, email_verification_expires_at, email_verification_sent_at)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), NOW())"
                            );
                            $storedCompanyName = $accountType === "company" ? $companyName : null;
                            $ins->bind_param("sssssss", $fullName, $email, $phone, $accountType, $storedCompanyName, $passwordHash, $tokenHash);
                            $ins->execute();
                            $insertedId = (int) $conn->insert_id;
                            $ins->close();
                        }

                        $verifyLink = lead_mail_base_url() . "/customer_verify.php?token=" . rawurlencode($token);
                        $safeName = lead_mail_h($fullName);
                        $safeLink = lead_mail_h($verifyLink);

                        $mail->addAddress($email, $fullName);
                        $mail->isHTML(true);
                        $mail->Subject = "Verify your customer account email";
                        $mail->Body =
                            "<div style=\"font-family:Arial,sans-serif;color:#1e293b;max-width:560px;\">" .
                            "<h2 style=\"color:#2457c5;margin:0 0 10px;\">Verify Your Email Address</h2>" .
                            "<p>Hi {$safeName},</p>" .
                            "<p>Thanks for signing up! Please verify your email address within 24 hours to activate your customer account:</p>" .
                            "<p style=\"margin:18px 0;\"><a href=\"{$safeLink}\" style=\"display:inline-block;padding:10px 20px;border-radius:7px;background:#2457c5;color:#fff;text-decoration:none;font-weight:700;\">Verify Email</a></p>" .
                            "<p style=\"font-size:12px;color:#64748b;\">If the button doesn't work, open: {$safeLink}</p>" .
                            "</div>";
                        $mail->AltBody = "Hi {$fullName},\n\nVerify your customer account within 24 hours:\n{$verifyLink}";
                        $mail->send();

                        $conn->close();
                        $sent = true;
                        $_POST = [];
                    }
                }
            }
        } catch (mysqli_sql_exception $error) {
            if ($conn && $insertedId > 0) {
                try {
                    $cleanup = $conn->prepare("DELETE FROM customers WHERE customer_id = ? AND email_verified_at IS NULL");
                    $cleanup->bind_param("i", $insertedId);
                    $cleanup->execute();
                    $cleanup->close();
                } catch (Throwable $ignore) {
                }
            }
            if ($conn) {
                $conn->close();
            }
            if ($error->getCode() === 1062) {
                $errors[] = "An account with this email already exists. Please log in.";
            } else {
                error_log("Customer signup DB failed: " . $error->getMessage());
                $dbError = "Could not create your account right now. Please try again later.";
            }
        } catch (Throwable $error) {
            if ($conn && $insertedId > 0) {
                try {
                    $cleanup = $conn->prepare("DELETE FROM customers WHERE customer_id = ? AND email_verified_at IS NULL");
                    $cleanup->bind_param("i", $insertedId);
                    $cleanup->execute();
                    $cleanup->close();
                } catch (Throwable $ignore) {
                }
            }
            if ($conn) {
                $conn->close();
            }
            error_log("Customer signup mail failed: " . $error->getMessage());
            $dbError = "Could not send verification email right now. Please try again later.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Customer Sign Up</title>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; padding: 32px 16px; display: grid; place-items: center; background: #f3f5f9; color: #20242c; font: 16px/1.5 system-ui, sans-serif; }
    .card { width: min(100%, 480px); padding: 30px; background: #fff; border: 1px solid #e2e6ee; border-radius: 14px; box-shadow: 0 12px 38px rgb(28 39 60 / 8%); }
    h1 { margin: 0 0 6px; font-size: 28px; } .muted { margin: 0 0 22px; color: #606875; }
    label { display: block; margin: 14px 0 6px; font-weight: 600; }
    input:not([type=checkbox]), select { width: 100%; min-height: 44px; padding: 10px 12px; border: 1px solid #cbd2df; border-radius: 7px; font: inherit; }
    input:focus, select:focus { outline: 3px solid #dce7ff; border-color: #2457c5; }
    [hidden] { display: none !important; }
    .terms { display: flex; align-items: flex-start; gap: 9px; margin: 18px 0; color: #424b59; font-size: 14px; }
    .terms input { margin-top: 4px; accent-color: #2457c5; } a { color: #2457c5; }
    button { width: 100%; min-height: 46px; border: 0; border-radius: 7px; background: #2457c5; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
    button:hover { background: #1946a8; }
    .message { margin: 14px 0; padding: 12px 14px; border-radius: 7px; }
    .error { color: #8f1d22; background: #fff0f0; border: 1px solid #f1c5c7; }
    .success { color: #14532d; background: #effaf2; border: 1px solid #b9e2c3; }
    .footer-link { margin: 18px 0 0; text-align: center; font-size: 14px; color: #424b59; }
    ul { margin: 0; padding-left: 20px; }
    @media (max-width: 520px) { .card { padding: 22px; } }
  </style>
</head>
<body>
  <main class="card">
    <h1>Create customer account</h1>
    <p class="muted">Register with your details. You must verify your email before logging in.</p>
    <?php if ($dbError !== null): ?><p class="message error" role="alert"><?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <?php if ($sent): ?>
      <p class="message success" role="status">Signup received! Check your email for the verification link. The link expires in 24 hours.</p>
      <p class="footer-link"><a href="customer_login.html">Go to customer login</a></p>
    <?php else: ?>
      <?php if ($errors): ?><div class="message error" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?></ul></div><?php endif; ?>
      <form method="post" action="customer_signup.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <label for="full_name">Full name</label>
        <input id="full_name" name="full_name" autocomplete="name" maxlength="120" required value="<?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?>">
        <label for="email">Email</label>
        <input id="email" type="email" name="email" autocomplete="email" maxlength="254" required value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>">
        <label for="phone">Phone number</label>
        <input id="phone" type="tel" name="phone" autocomplete="tel" maxlength="30" inputmode="tel" required value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>" placeholder="+91 98765 43210">
        <label for="account_type">Account type</label>
        <select id="account_type" name="account_type" required>
          <option value="individual" <?= $accountType === "individual" ? "selected" : "" ?>>Individual</option>
          <option value="company" <?= $accountType === "company" ? "selected" : "" ?>>Company</option>
        </select>
        <div id="company_name_group" <?= $accountType === "company" ? "" : "hidden" ?>>
          <label for="company_name">Company name</label>
          <input id="company_name" name="company_name" maxlength="150" value="<?= htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8') ?>" <?= $accountType === "company" ? "required" : "" ?>>
        </div>
        <label for="password">Password</label>
        <input id="password" type="password" name="password" autocomplete="new-password" minlength="8" maxlength="72" required>
        <label for="confirm_password">Confirm password</label>
        <input id="confirm_password" type="password" name="confirm_password" autocomplete="new-password" minlength="8" maxlength="72" required>
        <label class="terms"><input type="checkbox" name="accept_terms" value="1" required> <span>I agree to the <a href="terms.html" target="_blank" rel="noopener noreferrer">Terms and Conditions</a>.</span></label>
        <button type="submit">Create account</button>
      </form>
      <p class="footer-link">Already have an account? <a href="customer_login.html">Log in</a></p>
    <?php endif; ?>
  </main>
  <script>
    const accountTypeInput = document.getElementById("account_type");
    const companyNameGroup = document.getElementById("company_name_group");
    const companyNameInput = document.getElementById("company_name");
    if (accountTypeInput && companyNameGroup && companyNameInput) {
      function updateCompanyNameField() {
        const isCompany = accountTypeInput.value === "company";
        companyNameGroup.hidden = !isCompany;
        companyNameInput.required = isCompany;
      }
      accountTypeInput.addEventListener("change", updateCompanyNameField);
      updateCompanyNameField();
    }
  </script>
</body>
</html>
