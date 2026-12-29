<?php
require_once __DIR__ . "/admin_auth.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/lead_mailer.php";
require_once __DIR__ . "/audit_log.php";

$conn = db_connect();
$csrfToken = csrf_get_token();
$formError = "";

// Purge expired unverified temporary signup requests automatically.
$conn->query("DELETE FROM pending_signups WHERE is_email_verified = 0 AND token_expires_at < NOW()");

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_require_same_origin();
    $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";
    $pendingId = filter_var($_POST["pending_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);

    if (!csrf_verify_token($_POST["csrf_token"] ?? null)) {
        $formError = "Your session token expired. Refresh the page and try again.";
    } elseif ($pendingId === false || $pendingId === null) {
        $formError = "Select a valid registration request.";
    } elseif ($action === "approve") {
        try {
            $conn->begin_transaction();
            $stmt = $conn->prepare(
                "SELECT id, name, username, email, password, is_email_verified
                 FROM pending_signups
                 WHERE id = ?
                 FOR UPDATE"
            );
            $stmt->bind_param("i", $pendingId);
            $stmt->execute();
            $pending = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$pending) {
                $conn->rollback();
                $formError = "That registration request was already processed or removed.";
            } elseif ((int) $pending["is_email_verified"] !== 1) {
                $conn->rollback();
                $formError = "This employee has not verified their email address yet.";
            } else {
                $dupStmt = $conn->prepare("SELECT id FROM signup WHERE username = ? OR email = ? LIMIT 1");
                $dupStmt->bind_param("ss", $pending["username"], $pending["email"]);
                $dupStmt->execute();
                $duplicateExists = $dupStmt->get_result()->num_rows > 0;
                $dupStmt->close();

                if ($duplicateExists) {
                    $delDup = $conn->prepare("DELETE FROM pending_signups WHERE id = ?");
                    $delDup->bind_param("i", $pendingId);
                    $delDup->execute();
                    $delDup->close();
                    $conn->commit();
                    $formError = "An account with that username or email already exists in the team directory. The duplicate request was cleared.";
                } else {
                    // Move permanently into signup with role='user' and is_verified=1.
                    $ins = $conn->prepare(
                        "INSERT INTO signup (name, username, email, password, role, verification_token, token_expires_at, is_verified)
                         VALUES (?, ?, ?, ?, 'user', NULL, NULL, 1)"
                    );
                    $ins->bind_param("ssss", $pending["name"], $pending["username"], $pending["email"], $pending["password"]);
                    $ins->execute();
                    $newUserId = (int) $conn->insert_id;
                    $ins->close();

                    $del = $conn->prepare("DELETE FROM pending_signups WHERE id = ?");
                    $del->bind_param("i", $pendingId);
                    $del->execute();
                    $del->close();

                    $conn->commit();

                    audit_log(
                        $conn,
                        "signup_approved",
                        "user",
                        $newUserId,
                        $pending["name"] . " (@" . $pending["username"] . ")",
                        "Pending Approval",
                        "Approved Employee",
                        "Email: " . $pending["email"]
                    );

                    $mailSent = auth_notify_employee_approved($pending["email"], $pending["name"], $pending["username"]);
                    $conn->close();
                    header("Location: admin_approvals.php?notice=" . ($mailSent ? "approved" : "approved_nomail"));
                    exit();
                }
            }
        } catch (mysqli_sql_exception $error) {
            try {
                $conn->rollback();
            } catch (Throwable $ignore) {
            }
            error_log("Signup approval failed: " . $error->getMessage());
            $formError = "Could not approve this request. Please try again.";
        }
    } elseif ($action === "reject") {
        $stmt = $conn->prepare("SELECT name, username, email, is_email_verified FROM pending_signups WHERE id = ?");
        $stmt->bind_param("i", $pendingId);
        $stmt->execute();
        $pending = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$pending) {
            $formError = "That registration request no longer exists.";
        } else {
            $del = $conn->prepare("DELETE FROM pending_signups WHERE id = ?");
            $del->bind_param("i", $pendingId);
            $del->execute();
            $del->close();

            audit_log(
                $conn,
                "signup_rejected",
                "user",
                null,
                $pending["name"] . " (@" . $pending["username"] . ")",
                (int) $pending["is_email_verified"] === 1 ? "Pending Approval" : "Unverified",
                "Rejected & Deleted",
                "Email: " . $pending["email"]
            );

            if ((int) $pending["is_email_verified"] === 1) {
                auth_notify_employee_rejected($pending["email"], $pending["name"]);
            }

            $conn->close();
            header("Location: admin_approvals.php?notice=rejected");
            exit();
        }
    } else {
        $formError = "Unknown action.";
    }
}

$verifiedRequests = $conn->query(
    "SELECT id, name, username, email, verified_at, created_at
     FROM pending_signups
     WHERE is_email_verified = 1
     ORDER BY verified_at ASC, id ASC"
)->fetch_all(MYSQLI_ASSOC);

$unverifiedRequests = $conn->query(
    "SELECT id, name, username, email, token_expires_at, created_at
     FROM pending_signups
     WHERE is_email_verified = 0
     ORDER BY created_at DESC, id DESC"
)->fetch_all(MYSQLI_ASSOC);

$notices = [
    "approved" => "Employee approved and moved to the team directory. Approval email sent!",
    "approved_nomail" => "Employee approved and moved to the team directory (email could not be sent — check SMTP settings).",
    "rejected" => "Registration request rejected and temporary data permanently removed.",
];
$notice = $notices[$_GET["notice"] ?? ""] ?? "";

function ap_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}

function ap_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $out = "";
    foreach (array_slice($parts, 0, 2) as $part) {
        if ($part !== "") {
            $out .= mb_strtoupper(mb_substr($part, 0, 1, "UTF-8"), "UTF-8");
        }
    }
    return $out !== "" ? $out : "U";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pending Approvals | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261229">
    <style>
        body.admin-approvals { background: #f5f3ff; }
        .ap-main { width: calc(100% - 36px); max-width: 1320px; padding: 28px 0 60px; }
        .ap-hero { display: flex; align-items: flex-end; justify-content: space-between; gap: 20px; margin-bottom: 22px; padding: 24px 28px; border: 1px solid #ddd6fe; border-radius: 18px; color: #fff; background: linear-gradient(120deg, #312e81, #6d28d9 62%, #a855f7); box-shadow: 0 16px 34px rgba(76, 29, 149, .16); }
        .ap-hero h1 { margin: 5px 0 7px; color: #fff; font-size: clamp(2rem, 4vw, 2.55rem); }
        .ap-hero p { margin: 0; color: #ede9fe; }
        .ap-eyebrow { color: #c4b5fd; font-size: .74rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        .ap-hero .button { flex: 0 0 auto; color: #4c1d95; background: #fff; }
        .ap-hero .button:hover { background: #ede9fe; }
        .ap-kpis { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; margin-bottom: 24px; }
        .ap-kpi { position: relative; overflow: hidden; padding: 18px 22px; border: 1px solid #e7e5f4; border-top: 4px solid var(--kpi-color); border-radius: 14px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .055); }
        .ap-kpi::after { position: absolute; right: -18px; bottom: -32px; width: 88px; height: 88px; border-radius: 50%; background: var(--kpi-tint); content: ""; }
        .kpi-await { --kpi-color: #d97706; --kpi-tint: #fef3c7; }
        .kpi-unver { --kpi-color: #6366f1; --kpi-tint: #e0e7ff; }
        .ap-kpi-label { color: #64748b; font-size: .88rem; font-weight: 700; }
        .ap-kpi-value { position: relative; z-index: 1; margin-top: 6px; color: #1e1b4b; font-size: 2rem; font-weight: 800; }
        .ap-section { margin-top: 28px; }
        .ap-section h2 { margin: 0 0 4px; color: #312e81; font-size: 1.4rem; }
        .ap-section > p { margin: 0 0 14px; color: #64748b; font-size: .92rem; }
        .panel { overflow-x: auto; padding: 0; border: 1px solid #e7e5f4; border-radius: 16px; background: #fff; box-shadow: 0 10px 26px rgba(49, 46, 129, .06); }
        table { width: 100%; border-collapse: collapse; font-size: .9rem; background: #fff; }
        th, td { padding: 14px 16px; border-bottom: 1px solid #edeaf6; text-align: left; vertical-align: middle; }
        th { color: #4c1d95; background: #f5f3ff; font-size: .76rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        tbody tr:last-child td { border-bottom: 0; }
        tbody tr:hover { background: #faf9ff; }
        .member-cell { display: flex; align-items: center; gap: 12px; }
        .member-avatar { display: grid; flex: 0 0 38px; width: 38px; height: 38px; place-items: center; border-radius: 50%; color: #92400e; background: #fef3c7; border: 1px solid #fcd34d; font-size: .82rem; font-weight: 800; }
        .member-name { color: #312e81; font-weight: 700; }
        .member-email { color: #0369a1; overflow-wrap: anywhere; }
        .pill { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: .76rem; font-weight: 800; white-space: nowrap; }
        .pill-verified { color: #047857; background: #d1fae5; }
        .pill-pending { color: #92400e; background: #fef3c7; }
        .row-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .admin-approvals .button { padding: 8px 14px; font-size: .85rem; }
        .button-approve { background: #059669; }
        .button-approve:hover { background: #047857; }
        .button-danger { background: #dc2626; }
        .button-danger:hover { background: #b91c1c; }
        .notice, .error { margin: 0 0 18px; padding: 12px 16px; border-radius: 10px; font-weight: 600; }
        .notice { border: 1px solid #a7f3d0; background: #ecfdf5; color: #047857; }
        .error { border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; }
        .empty-state { padding: 28px; color: #64748b; text-align: center; }
        @media (max-width: 650px) {
            .ap-main { width: calc(100% - 24px); }
            .ap-hero { align-items: flex-start; flex-direction: column; padding: 22px; }
            .ap-kpis { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body class="admin-layout admin-approvals">
<?php require __DIR__ . "/admin_nav.php"; ?>
<main class="wrap ap-main">
    <header class="ap-hero">
        <div>
            <div class="ap-eyebrow">Access control</div>
            <h1>Pending Approvals</h1>
            <p>Employees stay in temporary storage until you approve their account. Approved users receive an email notification automatically.</p>
        </div>
        <a class="button" href="admin_team.php">Manage Team →</a>
    </header>

    <?php if ($notice !== ""): ?><p class="notice"><?= ap_h($notice) ?></p><?php endif; ?>
    <?php if ($formError !== ""): ?><p class="error" role="alert"><?= ap_h($formError) ?></p><?php endif; ?>

    <section class="ap-kpis" aria-label="Approval summary">
        <article class="ap-kpi kpi-await"><div class="ap-kpi-label">Ready for Admin Approval (Email Verified)</div><div class="ap-kpi-value"><?= count($verifiedRequests) ?></div></article>
        <article class="ap-kpi kpi-unver"><div class="ap-kpi-label">Awaiting Email Verification (Temporary)</div><div class="ap-kpi-value"><?= count($unverifiedRequests) ?></div></article>
    </section>

    <section class="ap-section">
        <h2>Ready for Approval</h2>
        <p>These applicants have verified their email address. Approve to create their permanent employee account and email them login access.</p>
        <div class="panel">
            <table>
                <thead><tr><th>Applicant</th><th>Username</th><th>Email</th><th>Email Verified</th><th>Registered</th><th>Decision</th></tr></thead>
                <tbody>
                <?php if (!$verifiedRequests): ?>
                    <tr><td class="empty-state" colspan="6">No verified registration requests waiting for approval right now.</td></tr>
                <?php else: foreach ($verifiedRequests as $req): ?>
                    <tr>
                        <td>
                            <div class="member-cell">
                                <span class="member-avatar" aria-hidden="true"><?= ap_h(ap_initials($req["name"])) ?></span>
                                <span class="member-name"><?= ap_h($req["name"]) ?></span>
                            </div>
                        </td>
                        <td>@<?= ap_h($req["username"]) ?></td>
                        <td><span class="member-email"><?= ap_h($req["email"]) ?></span></td>
                        <td><span class="pill pill-verified">Verified</span><br><small class="muted"><?= ap_h($req["verified_at"] ?? "") ?></small></td>
                        <td><?= ap_h($req["created_at"]) ?></td>
                        <td>
                            <form class="row-actions" method="post">
                                <input type="hidden" name="csrf_token" value="<?= ap_h($csrfToken) ?>">
                                <input type="hidden" name="pending_id" value="<?= (int) $req["id"] ?>">
                                <button class="button button-approve" type="submit" name="action" value="approve">Approve</button>
                                <button class="button button-danger" type="submit" name="action" value="reject" onclick="return confirm('Reject and permanently delete this temporary signup request?');">Reject</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="ap-section">
        <h2>Awaiting Email Verification</h2>
        <p>Temporary requests where the user hasn't clicked their verification link yet. Expired requests are deleted automatically after 24 hours.</p>
        <div class="panel">
            <table>
                <thead><tr><th>Applicant</th><th>Username</th><th>Email</th><th>Status</th><th>Expires</th><th>Action</th></tr></thead>
                <tbody>
                <?php if (!$unverifiedRequests): ?>
                    <tr><td class="empty-state" colspan="6">No unverified temporary signup requests.</td></tr>
                <?php else: foreach ($unverifiedRequests as $req): ?>
                    <tr>
                        <td><span class="member-name"><?= ap_h($req["name"]) ?></span></td>
                        <td>@<?= ap_h($req["username"]) ?></td>
                        <td><span class="member-email"><?= ap_h($req["email"]) ?></span></td>
                        <td><span class="pill pill-pending">Unverified</span></td>
                        <td><?= ap_h($req["token_expires_at"] ?? "") ?></td>
                        <td>
                            <form method="post" onsubmit="return confirm('Remove this unverified request?');">
                                <input type="hidden" name="csrf_token" value="<?= ap_h($csrfToken) ?>">
                                <input type="hidden" name="pending_id" value="<?= (int) $req["id"] ?>">
                                <button class="button button-danger" type="submit" name="action" value="reject">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
</body>
</html>
<?php
$conn->close();
