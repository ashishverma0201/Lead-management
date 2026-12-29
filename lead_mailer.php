<?php
require_once __DIR__ . "/vendor/autoload.php";

use PHPMailer\PHPMailer\PHPMailer;

function lead_mail_env(string $name): string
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

function lead_mail_base_url(): string
{
    $isHttps = !empty($_SERVER["HTTPS"]) && strtolower($_SERVER["HTTPS"]) !== "off";
    $scheme = $isHttps ? "https" : "http";
    $rawHost = $_SERVER["HTTP_HOST"] ?? "localhost";
    $host = (is_string($rawHost) && preg_match('/\A[a-zA-Z0-9.-]+(?::\d{1,5})?\z/', $rawHost))
        ? $rawHost
        : "localhost";
    $baseDir = rtrim(str_replace("\\", "/", dirname($_SERVER["SCRIPT_NAME"] ?? "/")), "/");
    return "{$scheme}://{$host}{$baseDir}";
}

function lead_mail_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function lead_mail_clean_subject(string $value): string
{
    return trim(str_replace(["\r", "\n"], " ", $value));
}

function lead_mail_create(): ?PHPMailer
{
    $smtpHost = lead_mail_env("SMTP_HOST") ?: "smtp.gmail.com";
    $smtpUser = lead_mail_env("SMTP_USERNAME");
    $smtpPassword = lead_mail_env("SMTP_PASSWORD");
    $smtpFrom = lead_mail_env("SMTP_FROM") ?: $smtpUser;
    $smtpFromName = lead_mail_env("SMTP_FROM_NAME") ?: "Speed Technolabs CRM";

    if (strtolower($smtpHost) === "smtp.gmail.com") {
        $smtpPassword = str_replace(" ", "", $smtpPassword);
    }

    if (!$smtpUser || !$smtpPassword || !$smtpFrom) {
        error_log("Lead alert email skipped: SMTP_USERNAME, SMTP_PASSWORD, or SMTP_FROM not configured.");
        return null;
    }

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $smtpHost;
    $mail->SMTPAuth = true;
    $mail->Username = $smtpUser;
    $mail->Password = $smtpPassword;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = (int) (lead_mail_env("SMTP_PORT") ?: 587);
    $mail->Timeout = 10;
    $mail->CharSet = "UTF-8";
    $mail->setFrom($smtpFrom, $smtpFromName);
    return $mail;
}

/**
 * Formats lead metadata rows for both HTML and plain-text emails.
 *
 * @param array<string, mixed> $lead
 * @return array{html: string, text: string}
 */
function lead_mail_render_details(array $lead): array
{
    $fields = [
        "Name" => (string) ($lead["name"] ?? ""),
        "Interest" => (string) ($lead["interest"] ?? ""),
        "Email" => (string) ($lead["email"] ?? ""),
        "Phone" => (string) ($lead["phone"] ?? ""),
        "Company" => (string) ($lead["company"] ?? ""),
        "Source" => (string) ($lead["source"] ?? ""),
        "Temperature" => (string) ($lead["temperature"] ?? ""),
        "Details" => (string) ($lead["details"] ?? ""),
    ];

    $htmlRows = "";
    $textLines = [];
    foreach ($fields as $label => $value) {
        if ($value === "") {
            continue;
        }
        $safeLabel = lead_mail_h($label);
        $safeValue = nl2br(lead_mail_h($value));
        $htmlRows .= "<tr><td style=\"padding:6px 12px 6px 0;color:#64748b;font-weight:700;vertical-align:top;white-space:nowrap;\">{$safeLabel}</td><td style=\"padding:6px 0;color:#1e293b;\">{$safeValue}</td></tr>";
        $textLines[] = "{$label}: {$value}";
    }

    return [
        "html" => "<table style=\"border-collapse:collapse;margin:14px 0;font-family:Arial,sans-serif;font-size:14px;\">{$htmlRows}</table>",
        "text" => implode("\n", $textLines),
    ];
}

/**
 * Sends a new-lead alert email to all verified administrators.
 *
 * @param array<string, mixed> $lead
 */
function lead_notify_admins_new_lead(mysqli $conn, array $lead, string $originLabel = "Website Inquiry"): bool
{
    try {
        $stmt = $conn->prepare("SELECT email, name FROM signup WHERE role = 'admin' AND is_verified = 1");
        $stmt->execute();
        $admins = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if (!$admins) {
            return false;
        }

        $mail = lead_mail_create();
        if ($mail === null) {
            return false;
        }

        $hasRecipient = false;
        foreach ($admins as $admin) {
            if (!filter_var($admin["email"], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if (!$hasRecipient) {
                $mail->addAddress($admin["email"], $admin["name"]);
                $hasRecipient = true;
            } else {
                $mail->addBCC($admin["email"], $admin["name"]);
            }
        }
        if (!$hasRecipient) {
            return false;
        }

        $leadId = (int) ($lead["id"] ?? 0);
        $baseUrl = lead_mail_base_url();
        $link = $leadId > 0 ? "{$baseUrl}/lead_details.php?id={$leadId}" : "{$baseUrl}/admin_dashboard.php";
        $dashboardLink = "{$baseUrl}/admin_dashboard.php";
        $details = lead_mail_render_details($lead);

        $safeOrigin = lead_mail_h($originLabel);
        $safeLink = lead_mail_h($link);
        $safeDash = lead_mail_h($dashboardLink);
        $leadName = (string) ($lead["name"] ?? "New Lead");

        $mail->isHTML(true);
        $mail->Subject = lead_mail_clean_subject("New lead received: {$leadName}");
        $mail->Body =
            "<div style=\"font-family:Arial,sans-serif;color:#1e293b;max-width:560px;\">" .
            "<h2 style=\"color:#4c1d95;margin:0 0 8px;\">New Lead Received</h2>" .
            "<p style=\"margin:0 0 12px;color:#475569;\">Source channel: <strong>{$safeOrigin}</strong></p>" .
            $details["html"] .
            "<p style=\"margin:18px 0;\"><a href=\"{$safeLink}\" style=\"display:inline-block;padding:10px 18px;border-radius:8px;background:#6d28d9;color:#ffffff;text-decoration:none;font-weight:700;\">View Lead Details</a></p>" .
            "<p style=\"font-size:12px;color:#64748b;\">Or open your <a href=\"{$safeDash}\" style=\"color:#6d28d9;\">Admin Dashboard</a>.</p>" .
            "</div>";
        $mail->AltBody =
            "New Lead Received ({$originLabel})\n\n" .
            $details["text"] . "\n\n" .
            "View Lead: {$link}\nAdmin Dashboard: {$dashboardLink}";

        $mail->send();
        return true;
    } catch (Throwable $error) {
        error_log("Admin new-lead email failed: " . $error->getMessage());
        return false;
    }
}

/**
 * Sends a lead-assignment email to a verified employee.
 *
 * @param array<string, mixed> $lead
 */
function lead_notify_employee_assigned(mysqli $conn, int $employeeId, array $lead, string $assignedByName = "Admin"): bool
{
    try {
        $stmt = $conn->prepare("SELECT email, name FROM signup WHERE id = ? AND role = 'user' AND is_verified = 1");
        $stmt->bind_param("i", $employeeId);
        $stmt->execute();
        $employee = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$employee || !filter_var($employee["email"], FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $mail = lead_mail_create();
        if ($mail === null) {
            return false;
        }

        $mail->addAddress($employee["email"], $employee["name"]);

        $leadId = (int) ($lead["id"] ?? 0);
        $baseUrl = lead_mail_base_url();
        $link = $leadId > 0 ? "{$baseUrl}/lead_details.php?id={$leadId}" : "{$baseUrl}/employee_dashboard.php";
        $dashboardLink = "{$baseUrl}/employee_dashboard.php";
        $details = lead_mail_render_details($lead);

        $safeEmp = lead_mail_h($employee["name"]);
        $safeBy = lead_mail_h($assignedByName);
        $safeLink = lead_mail_h($link);
        $safeDash = lead_mail_h($dashboardLink);
        $leadName = (string) ($lead["name"] ?? "Lead");

        $mail->isHTML(true);
        $mail->Subject = lead_mail_clean_subject("Lead assigned to you: {$leadName}");
        $mail->Body =
            "<div style=\"font-family:Arial,sans-serif;color:#1e293b;max-width:560px;\">" .
            "<h2 style=\"color:#0f766e;margin:0 0 8px;\">New Lead Assigned to You</h2>" .
            "<p style=\"margin:0 0 12px;color:#475569;\">Hi {$safeEmp}, <strong>{$safeBy}</strong> has assigned a lead to you for follow-up.</p>" .
            $details["html"] .
            "<p style=\"margin:18px 0;\"><a href=\"{$safeLink}\" style=\"display:inline-block;padding:10px 18px;border-radius:8px;background:#0f766e;color:#ffffff;text-decoration:none;font-weight:700;\">Open Lead &amp; Follow-up</a></p>" .
            "<p style=\"font-size:12px;color:#64748b;\">Or open your <a href=\"{$safeDash}\" style=\"color:#0f766e;\">Employee Dashboard</a>.</p>" .
            "</div>";
        $mail->AltBody =
            "Hi {$employee["name"]},\n\n" .
            "{$assignedByName} has assigned a lead to you for follow-up.\n\n" .
            $details["text"] . "\n\n" .
            "Open Lead: {$link}\nEmployee Dashboard: {$dashboardLink}";

        $mail->send();
        return true;
    } catch (Throwable $error) {
        error_log("Employee assignment email failed: " . $error->getMessage());
        return false;
    }
}

/**
 * Notifies verified admins when a new employee verifies their email and awaits approval.
 *
 * @param array<string, mixed> $applicant
 */
function auth_notify_admins_pending_signup(mysqli $conn, array $applicant): bool
{
    try {
        $stmt = $conn->prepare("SELECT email, name FROM signup WHERE role = 'admin' AND is_verified = 1");
        $stmt->execute();
        $admins = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if (!$admins) {
            return false;
        }

        $mail = lead_mail_create();
        if ($mail === null) {
            return false;
        }

        $hasRecipient = false;
        foreach ($admins as $admin) {
            if (!filter_var($admin["email"], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if (!$hasRecipient) {
                $mail->addAddress($admin["email"], $admin["name"]);
                $hasRecipient = true;
            } else {
                $mail->addBCC($admin["email"], $admin["name"]);
            }
        }
        if (!$hasRecipient) {
            return false;
        }

        $baseUrl = lead_mail_base_url();
        $approvalsLink = "{$baseUrl}/admin_approvals.php";
        $name = (string) ($applicant["name"] ?? "");
        $username = (string) ($applicant["username"] ?? "");
        $email = (string) ($applicant["email"] ?? "");

        $safeName = lead_mail_h($name);
        $safeUsername = lead_mail_h($username);
        $safeEmail = lead_mail_h($email);
        $safeLink = lead_mail_h($approvalsLink);

        $mail->isHTML(true);
        $mail->Subject = lead_mail_clean_subject("Approval needed: New employee registration ({$name})");
        $mail->Body =
            "<div style=\"font-family:Arial,sans-serif;color:#1e293b;max-width:560px;\">" .
            "<h2 style=\"color:#4c1d95;margin:0 0 8px;\">Employee Registration Awaiting Approval</h2>" .
            "<p style=\"margin:0 0 12px;color:#475569;\">A new employee has verified their email address and is waiting for your approval before they can log in.</p>" .
            "<table style=\"border-collapse:collapse;margin:14px 0;font-size:14px;\">" .
            "<tr><td style=\"padding:6px 12px 6px 0;color:#64748b;font-weight:700;\">Name</td><td style=\"padding:6px 0;\">{$safeName}</td></tr>" .
            "<tr><td style=\"padding:6px 12px 6px 0;color:#64748b;font-weight:700;\">Username</td><td style=\"padding:6px 0;\">@{$safeUsername}</td></tr>" .
            "<tr><td style=\"padding:6px 12px 6px 0;color:#64748b;font-weight:700;\">Email</td><td style=\"padding:6px 0;\">{$safeEmail}</td></tr>" .
            "</table>" .
            "<p style=\"margin:18px 0;\"><a href=\"{$safeLink}\" style=\"display:inline-block;padding:10px 18px;border-radius:8px;background:#6d28d9;color:#ffffff;text-decoration:none;font-weight:700;\">Review &amp; Approve</a></p>" .
            "</div>";
        $mail->AltBody =
            "New employee registration awaiting approval:\n" .
            "Name: {$name}\nUsername: @{$username}\nEmail: {$email}\n\n" .
            "Review here: {$approvalsLink}";

        $mail->send();
        return true;
    } catch (Throwable $error) {
        error_log("Pending signup admin email failed: " . $error->getMessage());
        return false;
    }
}

/**
 * Emails an employee once the admin approves their registration.
 */
function auth_notify_employee_approved(string $email, string $name, string $username): bool
{
    try {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $mail = lead_mail_create();
        if ($mail === null) {
            return false;
        }

        $mail->addAddress($email, $name);
        $loginLink = lead_mail_base_url() . "/login.html";
        $safeName = lead_mail_h($name);
        $safeUsername = lead_mail_h($username);
        $safeLogin = lead_mail_h($loginLink);

        $mail->isHTML(true);
        $mail->Subject = lead_mail_clean_subject("Your account is approved - Speed Technolabs");
        $mail->Body =
            "<div style=\"font-family:Arial,sans-serif;color:#1e293b;max-width:560px;\">" .
            "<h2 style=\"color:#0f766e;margin:0 0 8px;\">Welcome Aboard! You Are Approved</h2>" .
            "<p style=\"margin:0 0 12px;color:#475569;\">Hi {$safeName},</p>" .
            "<p style=\"margin:0 0 14px;color:#1e293b;\">Great news — the administrator has approved your registration request. You can now start using your Speed Technolabs employee account.</p>" .
            "<p style=\"margin:0 0 14px;color:#475569;\">Username: <strong>{$safeUsername}</strong></p>" .
            "<p style=\"margin:18px 0;\"><a href=\"{$safeLogin}\" style=\"display:inline-block;padding:10px 20px;border-radius:8px;background:#0f766e;color:#ffffff;text-decoration:none;font-weight:700;\">Log In Now</a></p>" .
            "</div>";
        $mail->AltBody =
            "Hi {$name},\n\n" .
            "Your registration has been approved by the administrator! You can now start using your Speed Technolabs account.\n\n" .
            "Username: {$username}\nLog in here: {$loginLink}";

        $mail->send();
        return true;
    } catch (Throwable $error) {
        error_log("Employee approval email failed: " . $error->getMessage());
        return false;
    }
}

/**
 * Emails an applicant if their temporary registration request is rejected.
 */
function auth_notify_employee_rejected(string $email, string $name): bool
{
    try {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $mail = lead_mail_create();
        if ($mail === null) {
            return false;
        }

        $mail->addAddress($email, $name);
        $safeName = lead_mail_h($name);

        $mail->isHTML(true);
        $mail->Subject = lead_mail_clean_subject("Update on your registration request - Speed Technolabs");
        $mail->Body =
            "<div style=\"font-family:Arial,sans-serif;color:#1e293b;max-width:560px;\">" .
            "<h2 style=\"color:#334155;margin:0 0 8px;\">Registration Request Update</h2>" .
            "<p style=\"margin:0 0 12px;color:#475569;\">Hi {$safeName},</p>" .
            "<p style=\"margin:0 0 12px;color:#1e293b;\">Your registration request for Speed Technolabs was not approved by the administrator, and your temporary signup details have been removed.</p>" .
            "<p style=\"margin:0;color:#64748b;font-size:13px;\">If you believe this was a mistake, please reach out to your administrator.</p>" .
            "</div>";
        $mail->AltBody =
            "Hi {$name},\n\n" .
            "Your registration request for Speed Technolabs was not approved by the administrator, and your temporary signup details have been removed. Please contact your administrator if you believe this was a mistake.";

        $mail->send();
        return true;
    } catch (Throwable $error) {
        error_log("Employee rejection email failed: " . $error->getMessage());
        return false;
    }
}
