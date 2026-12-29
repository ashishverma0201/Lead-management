<?php
require_once __DIR__ . "/admin_auth.php";
require_once __DIR__ . "/db.php";

$conn = db_connect();

$actionLabels = [
    "login_success" => "Login",
    "lead_created" => "Lead Created",
    "lead_status_changed" => "Status Changed",
    "lead_temperature_changed" => "Temperature Changed",
    "lead_assigned" => "Lead Assigned",
    "lead_deleted" => "Lead Deleted",
    "follow_up_set" => "Follow-up Set",
    "follow_up_cleared" => "Follow-up Cleared",
    "note_added" => "Note Added",
    "note_deleted" => "Note Deleted",
    "user_role_changed" => "Role Changed",
    "user_deleted" => "User Deleted",
    "signup_approved" => "Signup Approved",
    "signup_rejected" => "Signup Rejected",
];
$entityOptions = ["lead" => "Leads", "user" => "Team Users", "auth" => "Authentication"];

$actionFilter = isset($_GET["action"]) && is_string($_GET["action"]) ? $_GET["action"] : "";
if (!array_key_exists($actionFilter, $actionLabels)) {
    $actionFilter = "";
}
$entityFilter = isset($_GET["entity"]) && is_string($_GET["entity"]) ? $_GET["entity"] : "";
if (!array_key_exists($entityFilter, $entityOptions)) {
    $entityFilter = "";
}
$search = isset($_GET["q"]) && is_string($_GET["q"]) ? trim($_GET["q"]) : "";
$searchLike = "%" . $search . "%";

$perPage = 40;
$page = (!is_array($_GET["page"] ?? null)) ? max(1, (int) ($_GET["page"] ?? 1)) : 1;

// Summary KPIs
$kpi = $conn->query(
    "SELECT
        COUNT(*) AS total_events,
        COALESCE(SUM(created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY), 0) AS today_events,
        COALESCE(SUM(entity_type = 'lead'), 0) AS lead_events,
        COALESCE(SUM(entity_type = 'user'), 0) AS user_events
     FROM audit_logs"
)->fetch_assoc();

// Filtered total for pagination
$countStmt = $conn->prepare(
    "SELECT COUNT(*) AS total
     FROM audit_logs
     WHERE (? = '' OR action = ?)
       AND (? = '' OR entity_type = ?)
       AND (? = '' OR actor_name LIKE ? OR target_label LIKE ? OR old_value LIKE ? OR new_value LIKE ? OR details LIKE ?)"
);
$countStmt->bind_param(
    "ssssssssss",
    $actionFilter,
    $actionFilter,
    $entityFilter,
    $entityFilter,
    $search,
    $searchLike,
    $searchLike,
    $searchLike,
    $searchLike,
    $searchLike
);
$countStmt->execute();
$totalMatching = (int) $countStmt->get_result()->fetch_assoc()["total"];
$countStmt->close();

$totalPages = max(1, (int) ceil($totalMatching / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$logsStmt = $conn->prepare(
    "SELECT id, actor_id, actor_name, actor_role, action, entity_type, entity_id,
            target_label, old_value, new_value, details, ip_address, created_at
     FROM audit_logs
     WHERE (? = '' OR action = ?)
       AND (? = '' OR entity_type = ?)
       AND (? = '' OR actor_name LIKE ? OR target_label LIKE ? OR old_value LIKE ? OR new_value LIKE ? OR details LIKE ?)
     ORDER BY created_at DESC, id DESC
     LIMIT ? OFFSET ?"
);
$logsStmt->bind_param(
    "ssssssssssii",
    $actionFilter,
    $actionFilter,
    $entityFilter,
    $entityFilter,
    $search,
    $searchLike,
    $searchLike,
    $searchLike,
    $searchLike,
    $searchLike,
    $perPage,
    $offset
);
$logsStmt->execute();
$logs = $logsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$logsStmt->close();

function audit_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}

function audit_page_url(int $targetPage, string $actionFilter, string $entityFilter, string $search): string
{
    $params = ["page" => $targetPage];
    if ($actionFilter !== "") {
        $params["action"] = $actionFilter;
    }
    if ($entityFilter !== "") {
        $params["entity"] = $entityFilter;
    }
    if ($search !== "") {
        $params["q"] = $search;
    }
    return "admin_audit_log.php?" . http_build_query($params);
}

function audit_badge_class(string $action): string
{
    return match ($action) {
        "lead_created", "signup_approved" => "act-create",
        "lead_deleted", "user_deleted", "note_deleted", "signup_rejected" => "act-delete",
        "lead_assigned", "user_role_changed" => "act-assign",
        "follow_up_set", "follow_up_cleared" => "act-followup",
        "login_success" => "act-auth",
        default => "act-update",
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Log | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261229">
    <style>
        body.admin-audit { background: #f5f3ff; }
        .audit-main { width: calc(100% - 36px); max-width: 1480px; padding: 28px 0 56px; }
        .audit-hero { display: flex; align-items: flex-end; justify-content: space-between; gap: 20px; margin-bottom: 22px; padding: 24px 28px; border: 1px solid #ddd6fe; border-radius: 18px; color: #fff; background: linear-gradient(120deg, #312e81, #6d28d9 62%, #a855f7); box-shadow: 0 16px 34px rgba(76, 29, 149, .16); }
        .audit-hero h1 { margin: 5px 0 7px; color: #fff; font-size: clamp(2rem, 4vw, 2.55rem); }
        .audit-hero p { margin: 0; color: #ede9fe; }
        .audit-eyebrow { color: #c4b5fd; font-size: .74rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        .audit-hero .button { flex: 0 0 auto; color: #4c1d95; background: #fff; }
        .audit-hero .button:hover { background: #ede9fe; }
        .audit-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: 22px; }
        .audit-kpi { position: relative; overflow: hidden; min-height: 108px; padding: 18px 20px; border: 1px solid #e7e5f4; border-top: 4px solid var(--kpi-color); border-radius: 14px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .055); }
        .audit-kpi::after { position: absolute; right: -18px; bottom: -34px; width: 90px; height: 90px; border-radius: 50%; background: var(--kpi-tint); content: ""; }
        .kpi-total { --kpi-color: #7c3aed; --kpi-tint: #ede9fe; }
        .kpi-today { --kpi-color: #0891b2; --kpi-tint: #cffafe; }
        .kpi-leads { --kpi-color: #2563eb; --kpi-tint: #dbeafe; }
        .kpi-users { --kpi-color: #d97706; --kpi-tint: #fef3c7; }
        .audit-kpi-label { color: #64748b; font-size: .86rem; font-weight: 700; }
        .audit-kpi-value { position: relative; z-index: 1; margin-top: 8px; color: #1e1b4b; font-size: 1.95rem; font-weight: 800; line-height: 1.1; }
        .filters { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: 0 0 16px; padding: 14px 16px; border: 1px solid #e7e5f4; border-radius: 12px; background: #fff; }
        .filters label { margin: 0; color: #4c1d95; font-size: .84rem; font-weight: 700; }
        .filters select, .filters input[type="search"] { width: auto; min-width: 155px; padding: 8px 10px; font-size: .86rem; }
        .filters input[type="search"] { min-width: 220px; }
        .admin-audit input:focus, .admin-audit select:focus { outline: 3px solid #ddd6fe; border-color: #8b5cf6; }
        .admin-audit .button { padding: 9px 15px; font-size: .86rem; background: #6d28d9; }
        .admin-audit .button:hover { background: #5b21b6; }
        .panel { overflow-x: auto; padding: 0; border: 1px solid #e7e5f4; border-radius: 16px; background: #fff; box-shadow: 0 10px 26px rgba(49, 46, 129, .06); }
        .audit-table { width: 100%; border-collapse: collapse; font-size: .86rem; line-height: 1.42; background: #fff; }
        .audit-table th, .audit-table td { padding: 12px 12px; border-bottom: 1px solid #edeaf6; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
        .audit-table th { color: #4c1d95; background: #f5f3ff; font-size: .73rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
        .audit-table tbody tr:last-child td { border-bottom: 0; }
        .audit-table tbody tr:hover { background: #faf9ff; }
        .actor-name { color: #312e81; font-weight: 700; }
        .role-chip { display: inline-block; margin-top: 3px; padding: 2px 7px; border-radius: 999px; font-size: .7rem; font-weight: 800; text-transform: uppercase; }
        .role-admin { color: #5b21b6; background: #ede9fe; }
        .role-user { color: #1d4ed8; background: #dbeafe; }
        .role-system { color: #475569; background: #e2e8f0; }
        .act-pill { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: .74rem; font-weight: 800; white-space: nowrap; }
        .act-create { color: #047857; background: #d1fae5; }
        .act-delete { color: #b91c1c; background: #fee2e2; }
        .act-assign { color: #5b21b6; background: #ede9fe; }
        .act-followup { color: #92400e; background: #fef3c7; }
        .act-auth { color: #0369a1; background: #e0f2fe; }
        .act-update { color: #0f766e; background: #ccfbf1; }
        .diff-row { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .diff-old { padding: 2px 7px; border-radius: 6px; background: #fef2f2; color: #991b1b; font-size: .78rem; text-decoration: line-through; }
        .diff-new { padding: 2px 7px; border-radius: 6px; background: #ecfdf5; color: #065f46; font-size: .78rem; font-weight: 700; }
        .audit-details { margin-top: 3px; color: #64748b; font-size: .8rem; }
        .target-link { color: #6d28d9; font-weight: 700; }
        .target-link:hover { text-decoration: underline; }
        .ip-chip { color: #64748b; font-family: monospace; font-size: .8rem; white-space: nowrap; }
        .time-cell { color: #475569; font-size: .81rem; white-space: nowrap; }
        .empty-state { padding: 32px; color: #64748b; text-align: center; }
        .pagination { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-top: 16px; color: #64748b; font-size: .88rem; }
        .page-links { display: flex; gap: 8px; }
        .page-links a, .page-links span { padding: 7px 13px; border: 1px solid #ddd6fe; border-radius: 8px; background: #fff; color: #4c1d95; font-weight: 700; font-size: .84rem; }
        .page-links a:hover { background: #ede9fe; }
        .page-links .disabled { opacity: .5; color: #64748b; }
        @media (max-width: 900px) { .audit-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 650px) {
            .audit-main { width: calc(100% - 24px); }
            .audit-hero { align-items: flex-start; flex-direction: column; padding: 22px; }
            .audit-kpis { grid-template-columns: 1fr; }
            .filters select, .filters input[type="search"] { width: 100%; }
        }
    </style>
</head>
<body class="admin-layout admin-audit">
<?php require __DIR__ . "/admin_nav.php"; ?>
<main class="wrap audit-main">
    <header class="audit-hero">
        <div>
            <div class="audit-eyebrow">Activity history</div>
            <h1>Audit Log</h1>
            <p>Track lead updates, assignments, deletions, team changes, and sign-ins.</p>
        </div>
        <a class="button" href="admin_dashboard.php">← Back to Leads</a>
    </header>

    <section class="audit-kpis" aria-label="Audit summary">
        <article class="audit-kpi kpi-total"><div class="audit-kpi-label">Total Logged Events</div><div class="audit-kpi-value"><?= (int) ($kpi["total_events"] ?? 0) ?></div></article>
        <article class="audit-kpi kpi-today"><div class="audit-kpi-label">Today's Events</div><div class="audit-kpi-value"><?= (int) ($kpi["today_events"] ?? 0) ?></div></article>
        <article class="audit-kpi kpi-leads"><div class="audit-kpi-label">Lead Activity</div><div class="audit-kpi-value"><?= (int) ($kpi["lead_events"] ?? 0) ?></div></article>
        <article class="audit-kpi kpi-users"><div class="audit-kpi-label">Team Changes</div><div class="audit-kpi-value"><?= (int) ($kpi["user_events"] ?? 0) ?></div></article>
    </section>

    <form class="filters" method="get">
        <label for="action-filter">Action</label>
        <select id="action-filter" name="action">
            <option value="">All actions</option>
            <?php foreach ($actionLabels as $key => $label): ?>
                <option value="<?= audit_h($key) ?>" <?= $actionFilter === $key ? "selected" : "" ?>><?= audit_h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="entity-filter">Section</label>
        <select id="entity-filter" name="entity">
            <option value="">All sections</option>
            <?php foreach ($entityOptions as $key => $label): ?>
                <option value="<?= audit_h($key) ?>" <?= $entityFilter === $key ? "selected" : "" ?>><?= audit_h($label) ?></option>
            <?php endforeach; ?>
        </select>

        <label for="audit-search">Search</label>
        <input id="audit-search" type="search" name="q" value="<?= audit_h($search) ?>" placeholder="Actor, lead, role, value...">

        <button class="button" type="submit">Filter</button>
        <a href="admin_audit_log.php">Clear</a>
    </form>

    <div class="panel">
        <table class="audit-table">
            <thead>
                <tr>
                    <th>When</th>
                    <th>Actor</th>
                    <th>Action</th>
                    <th>Target</th>
                    <th>Change / Details</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$logs): ?>
                <tr><td class="empty-state" colspan="6">No audit events match your filters yet. Actions performed in the dashboard will appear here automatically.</td></tr>
            <?php else: foreach ($logs as $row): ?>
                <?php
                $actLabel = $actionLabels[$row["action"]] ?? ucwords(str_replace("_", " ", $row["action"]));
                $roleSlug = in_array($row["actor_role"], ["admin", "user"], true) ? $row["actor_role"] : "system";
                $roleLabel = $roleSlug === "admin" ? "Admin" : ($roleSlug === "user" ? "Employee" : "System");
                $linkToLead = $row["entity_type"] === "lead" && $row["entity_id"] !== null && $row["action"] !== "lead_deleted";
                ?>
                <tr>
                    <td class="time-cell"><?= audit_h($row["created_at"]) ?></td>
                    <td>
                        <div class="actor-name"><?= audit_h($row["actor_name"]) ?></div>
                        <span class="role-chip role-<?= audit_h($roleSlug) ?>"><?= audit_h($roleLabel) ?></span>
                    </td>
                    <td><span class="act-pill <?= audit_h(audit_badge_class($row["action"])) ?>"><?= audit_h($actLabel) ?></span></td>
                    <td>
                        <?php if ($linkToLead): ?>
                            <a class="target-link" href="lead_details.php?id=<?= (int) $row["entity_id"] ?>"><?= audit_h($row["target_label"] !== "" ? $row["target_label"] : "Lead #" . (int) $row["entity_id"]) ?></a>
                        <?php else: ?>
                            <strong><?= audit_h($row["target_label"] !== "" ? $row["target_label"] : ucfirst($row["entity_type"])) ?></strong>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($row["old_value"] !== null || $row["new_value"] !== null): ?>
                            <div class="diff-row">
                                <?php if ($row["old_value"] !== null && $row["old_value"] !== ""): ?>
                                    <span class="diff-old"><?= audit_h($row["old_value"]) ?></span>
                                    <span aria-hidden="true">→</span>
                                <?php endif; ?>
                                <?php if ($row["new_value"] !== null && $row["new_value"] !== ""): ?>
                                    <span class="diff-new"><?= audit_h($row["new_value"]) ?></span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($row["details"] !== ""): ?>
                            <div class="audit-details"><?= audit_h($row["details"]) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="ip-chip"><?= $row["ip_address"] !== "" ? audit_h($row["ip_address"]) : "—" ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalMatching > 0): ?>
        <div class="pagination">
            <span>Showing <?= $offset + 1 ?>–<?= min($offset + $perPage, $totalMatching) ?> of <?= $totalMatching ?> events (Page <?= $page ?> of <?= $totalPages ?>)</span>
            <div class="page-links">
                <?php if ($page > 1): ?>
                    <a href="<?= audit_h(audit_page_url($page - 1, $actionFilter, $entityFilter, $search)) ?>">← Previous</a>
                <?php else: ?>
                    <span class="disabled">← Previous</span>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                    <a href="<?= audit_h(audit_page_url($page + 1, $actionFilter, $entityFilter, $search)) ?>">Next →</a>
                <?php else: ?>
                    <span class="disabled">Next →</span>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
<?php
$conn->close();
