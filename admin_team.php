<?php
require_once __DIR__ . "/admin_auth.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/lead_automation.php";
require_once __DIR__ . "/audit_log.php";

$conn = db_connect();
$csrfToken = $_SESSION["csrf_token"] ?? bin2hex(random_bytes(32));
$_SESSION["csrf_token"] = $csrfToken;
$formError = "";
$currentUserId = (int) $_SESSION["user_id"];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $targetId = filter_var($_POST["user_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
    $postedToken = $_POST["csrf_token"] ?? "";
    $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";
    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $formError = "Your session token expired. Refresh the page and try again.";
    } elseif ($targetId === false || $targetId === null) {
        $formError = "Select a valid team member.";
    } elseif ($targetId === $currentUserId) {
        $formError = "You cannot change or remove your own account.";
    } else {
        $statement = $conn->prepare("SELECT name, username, email, role FROM signup WHERE id = ?");
        $statement->bind_param("i", $targetId);
        $statement->execute();
        $target = $statement->get_result()->fetch_assoc();
        $statement->close();

        if (!$target) {
            $formError = "That team member no longer exists.";
        } elseif ($action === "update_role") {
            $newRole = isset($_POST["role"]) && is_string($_POST["role"]) ? $_POST["role"] : "";
            if (!in_array($newRole, ["user", "admin"], true)) {
                $formError = "Select a valid role.";
            } elseif ($target["role"] === "admin" && $newRole === "user") {
                $adminCount = (int) $conn->query("SELECT COUNT(*) FROM signup WHERE role = 'admin'")->fetch_row()[0];
                if ($adminCount <= 1) {
                    $formError = "The last administrator cannot be demoted.";
                }
            }

            if ($formError === "") {
                $statement = $conn->prepare("UPDATE signup SET role = ? WHERE id = ?");
                $statement->bind_param("si", $newRole, $targetId);
                $statement->execute();
                $statement->close();
                if ($target["role"] !== $newRole) {
                    audit_log(
                        $conn,
                        "user_role_changed",
                        "user",
                        $targetId,
                        $target["name"] . " (@" . $target["username"] . ")",
                        $target["role"] === "admin" ? "Admin" : "Employee",
                        $newRole === "admin" ? "Admin" : "Employee",
                        "Email: " . $target["email"]
                    );
                }
                header("Location: admin_team.php?notice=role");
                exit();
            }
        } elseif ($action === "delete_user") {
            if ($target["role"] === "admin") {
                $adminCount = (int) $conn->query("SELECT COUNT(*) FROM signup WHERE role = 'admin'")->fetch_row()[0];
                if ($adminCount <= 1) {
                    $formError = "The last administrator cannot be removed.";
                }
            }

            if ($formError === "") {
                $statement = $conn->prepare("DELETE FROM signup WHERE id = ?");
                $statement->bind_param("i", $targetId);
                $statement->execute();
                $statement->close();
                audit_log(
                    $conn,
                    "user_deleted",
                    "user",
                    $targetId,
                    $target["name"] . " (@" . $target["username"] . ")",
                    $target["role"] === "admin" ? "Admin" : "Employee",
                    "Deleted",
                    "Email: " . $target["email"]
                );
                lead_automation_process_queue_if_enabled($conn, $currentUserId, "Admin");
                header("Location: admin_team.php?notice=deleted");
                exit();
            }
        } else {
            $formError = "Unknown action.";
        }
    }
}

$members = $conn->query("SELECT id, name, username, email, role, is_verified FROM signup ORDER BY role DESC, name ASC");
$memberRows = $members->fetch_all(MYSQLI_ASSOC);
$members->free();
$totalMembers = count($memberRows);
$adminTotal = 0;
$employeeTotal = 0;
$pendingVerifyTotal = 0;
foreach ($memberRows as $row) {
    if ($row["role"] === "admin") {
        $adminTotal++;
    } else {
        $employeeTotal++;
    }
    if ((int) $row["is_verified"] !== 1) {
        $pendingVerifyTotal++;
    }
}
$notices = ["role" => "Team member role updated.", "deleted" => "Team member removed."];
$notice = $notices[$_GET["notice"] ?? ""] ?? "";

function team_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}

function team_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $initials = "";
    foreach (array_slice($parts, 0, 2) as $part) {
        if ($part !== "") {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1, "UTF-8"), "UTF-8");
        }
    }
    return $initials !== "" ? $initials : "U";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Team | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261230">
    <style>
        body.admin-team { background: #f5f3ff; }
        .team-main { padding: 34px 0 64px; }
        .team-hero { display: flex; align-items: flex-end; justify-content: space-between; gap: 20px; margin-bottom: 24px; padding: 26px 30px; border: 1px solid #ddd6fe; border-radius: 18px; color: #fff; background: linear-gradient(120deg, #312e81, #6d28d9 62%, #a855f7); box-shadow: 0 16px 34px rgba(76, 29, 149, .16); }
        .team-hero h1 { margin: 5px 0 7px; color: #fff; font-size: clamp(2rem, 4vw, 2.7rem); }
        .team-hero p { margin: 0; color: #ede9fe; }
        .team-eyebrow { color: #c4b5fd; font-size: .74rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        .team-hero .button { flex: 0 0 auto; color: #4c1d95; background: #fff; }
        .team-hero .button:hover { background: #ede9fe; }
        .team-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: 24px; }
        .team-kpi { position: relative; overflow: hidden; min-height: 112px; padding: 20px; border: 1px solid #e7e5f4; border-top: 4px solid var(--kpi-color); border-radius: 14px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .055); }
        .team-kpi::after { position: absolute; right: -18px; bottom: -34px; width: 92px; height: 92px; border-radius: 50%; background: var(--kpi-tint); content: ""; }
        .team-kpi-total { --kpi-color: #7c3aed; --kpi-tint: #ede9fe; }
        .team-kpi-admins { --kpi-color: #0891b2; --kpi-tint: #cffafe; }
        .team-kpi-employees { --kpi-color: #2563eb; --kpi-tint: #dbeafe; }
        .team-kpi-pending { --kpi-color: #d97706; --kpi-tint: #fef3c7; }
        .team-kpi-label { color: #64748b; font-size: .88rem; font-weight: 700; }
        .team-kpi-value { position: relative; z-index: 1; margin-top: 8px; color: #1e1b4b; font-size: 2rem; font-weight: 800; line-height: 1.1; }
        .team-section-head { margin-bottom: 14px; }
        .team-section-head h2 { margin: 0 0 4px; color: #312e81; font-size: 1.5rem; }
        .team-section-head p { margin: 0; color: #64748b; }
        .panel { overflow-x: auto; padding: 0; border: 1px solid #e7e5f4; border-radius: 16px; background: #fff; box-shadow: 0 10px 26px rgba(49, 46, 129, .06); }
        table { width: 100%; border-collapse: collapse; background: #fff; }
        th, td { padding: 14px 16px; border-bottom: 1px solid #edeaf6; text-align: left; vertical-align: middle; }
        th { color: #4c1d95; background: #f5f3ff; font-size: .8rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        tbody tr:last-child td { border-bottom: 0; }
        tbody tr:hover { background: #faf9ff; }
        tbody tr.is-current-user { background: #f5f3ff80; }
        .member-cell { display: flex; align-items: center; gap: 12px; min-width: 180px; }
        .member-avatar { display: grid; flex: 0 0 38px; width: 38px; height: 38px; place-items: center; border-radius: 50%; color: #5b21b6; background: #ede9fe; border: 1px solid #ddd6fe; font-size: .82rem; font-weight: 800; }
        .member-avatar.is-admin { color: #fff; border-color: transparent; background: linear-gradient(135deg, #4f46e5, #7c3aed); }
        .member-name { color: #312e81; font-weight: 700; line-height: 1.3; }
        .member-username { color: #64748b; font-size: .88rem; font-weight: 600; }
        .member-email { color: #0369a1; font-size: .92rem; overflow-wrap: anywhere; }
        .pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 11px; border-radius: 999px; font-size: .78rem; font-weight: 800; white-space: nowrap; }
        .pill::before { width: 6px; height: 6px; border-radius: 50%; background: currentColor; content: ""; }
        .role-admin { color: #5b21b6; background: #ede9fe; }
        .role-user { color: #1d4ed8; background: #dbeafe; }
        .verified-yes { color: #047857; background: #d1fae5; }
        .verified-pending { color: #92400e; background: #fef3c7; }
        .current-badge { display: inline-flex; align-items: center; padding: 5px 12px; border: 1px solid #ddd6fe; border-radius: 999px; color: #5b21b6; background: #f5f3ff; font-size: .8rem; font-weight: 700; white-space: nowrap; }
        .row-actions { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; min-width: 270px; }
        .row-actions select { width: auto; min-width: 120px; padding: 8px 10px; border-color: #d8d4ee; border-radius: 8px; color: #312e81; font-size: .88rem; font-weight: 600; }
        .admin-team select:focus { outline: 3px solid #ddd6fe; border-color: #8b5cf6; }
        .admin-team .button { padding: 8px 12px; font-size: .85rem; background: #6d28d9; white-space: nowrap; }
        .admin-team .button:hover { background: #5b21b6; }
        .admin-team .button-danger { background: #dc2626; }
        .admin-team .button-danger:hover { background: #b91c1c; }
        .notice, .error { margin: 16px 0; padding: 12px 16px; border-radius: 10px; font-weight: 600; }
        .notice { border: 1px solid #a7f3d0; background: #ecfdf5; color: #047857; }
        .error { border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; }
        .empty-state { padding: 28px; color: #64748b; text-align: center; }
        @media (max-width: 900px) { .team-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 650px) {
            .team-hero { align-items: flex-start; flex-direction: column; padding: 22px; }
            .team-kpis { grid-template-columns: 1fr; }
            .row-actions { align-items: stretch; flex-direction: column; min-width: 160px; }
            .row-actions select { width: 100%; }
        }
    </style>
</head>
<body class="admin-layout admin-team">
<?php require __DIR__ . "/admin_nav.php"; ?>
<main class="wrap team-main">
    <header class="team-hero">
        <div>
            <div class="team-eyebrow">Team management</div>
            <h1>Manage Team</h1>
            <p>Promote staff to administrator, change roles, or remove accounts.</p>
        </div>
        <a class="button" href="admin_dashboard.php">← Back to Leads</a>
    </header>
    <?php if ($notice !== ""): ?><p class="notice"><?= team_h($notice) ?></p><?php endif; ?>
    <?php if ($formError !== ""): ?><p class="error"><?= team_h($formError) ?></p><?php endif; ?>
    <section class="team-kpis" aria-label="Team summary">
        <article class="team-kpi team-kpi-total"><div class="team-kpi-label">Total Members</div><div class="team-kpi-value"><?= $totalMembers ?></div></article>
        <article class="team-kpi team-kpi-admins"><div class="team-kpi-label">Administrators</div><div class="team-kpi-value"><?= $adminTotal ?></div></article>
        <article class="team-kpi team-kpi-employees"><div class="team-kpi-label">Employees</div><div class="team-kpi-value"><?= $employeeTotal ?></div></article>
        <article class="team-kpi team-kpi-pending"><div class="team-kpi-label">Pending Verification</div><div class="team-kpi-value"><?= $pendingVerifyTotal ?></div></article>
    </section>
    <section>
        <div class="team-section-head">
            <h2>Team Directory</h2>
            <p>All registered accounts and their current access level.</p>
        </div>
        <div class="panel">
            <table>
                <thead><tr><th>Member</th><th>Username</th><th>Email</th><th>Role</th><th>Verified</th><th>Actions</th></tr></thead>
                <tbody>
                <?php if (!$memberRows): ?>
                    <tr><td class="empty-state" colspan="6">No team members found.</td></tr>
                <?php else: foreach ($memberRows as $member): ?>
                    <?php
                    $isCurrentUser = (int) $member["id"] === $currentUserId;
                    $isAdmin = $member["role"] === "admin";
                    $isVerified = (int) $member["is_verified"] === 1;
                    ?>
                    <tr class="<?= $isCurrentUser ? "is-current-user" : "" ?>">
                        <td>
                            <div class="member-cell">
                                <span class="member-avatar <?= $isAdmin ? "is-admin" : "" ?>" aria-hidden="true"><?= team_h(team_initials($member["name"])) ?></span>
                                <span class="member-name"><?= team_h($member["name"]) ?></span>
                            </div>
                        </td>
                        <td><span class="member-username">@<?= team_h($member["username"]) ?></span></td>
                        <td><span class="member-email"><?= team_h($member["email"]) ?></span></td>
                        <td><span class="pill <?= $isAdmin ? "role-admin" : "role-user" ?>"><?= $isAdmin ? "Admin" : "Employee" ?></span></td>
                        <td><span class="pill <?= $isVerified ? "verified-yes" : "verified-pending" ?>"><?= $isVerified ? "Verified" : "Pending" ?></span></td>
                        <td>
                        <?php if ($isCurrentUser): ?>
                            <span class="current-badge">Current account</span>
                        <?php else: ?>
                            <form class="row-actions" method="post">
                                <input type="hidden" name="csrf_token" value="<?= team_h($csrfToken) ?>">
                                <input type="hidden" name="user_id" value="<?= (int) $member["id"] ?>">
                                <select name="role" aria-label="Role for <?= team_h($member["username"]) ?>">
                                    <option value="user" <?= $member["role"] === "user" ? "selected" : "" ?>>Employee</option>
                                    <option value="admin" <?= $member["role"] === "admin" ? "selected" : "" ?>>Admin</option>
                                </select>
                                <button class="button" type="submit" name="action" value="update_role">Save role</button>
                                <button class="button button-danger" type="submit" name="action" value="delete_user"
                                    onclick="return confirm('Remove this account?');">Remove</button>
                            </form>
                        <?php endif; ?>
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
