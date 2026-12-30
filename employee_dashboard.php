<?php
require_once __DIR__ . "/auth_check.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/audit_log.php";
require_once __DIR__ . "/lead_mailer.php";
require_once __DIR__ . "/lead_automation.php";

if (($_SESSION["role"] ?? null) !== "user") {
    header("Location: " . (($_SESSION["role"] ?? null) === "admin" ? "admin_dashboard.php" : "login.html"));
    exit();
}

$conn = db_connect();
$employeeId = (int) $_SESSION["user_id"];
$statement = $conn->prepare("SELECT name FROM signup WHERE id = ? AND role = 'user'");
$statement->bind_param("i", $employeeId);
$statement->execute();
$employee = $statement->get_result()->fetch_assoc();
$statement->close();

if (!$employee) {
    $_SESSION = [];
    auth_clear_session_cookie();
    session_destroy();
    header("Location: login.html");
    exit();
}

$statuses = ["New", "Contacted", "Qualified", "Converted", "Lost"];
$temperatures = ["Hot", "Warm", "Cold"];
$csrfToken = $_SESSION["csrf_token"] ?? bin2hex(random_bytes(32));
$_SESSION["csrf_token"] = $csrfToken;
$formError = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";
    $postedToken = $_POST["csrf_token"] ?? "";
    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $formError = "Your session token expired. Refresh the page and try again.";
    } elseif ($action === "update_status") {
        $leadId = filter_var($_POST["lead_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        $status = isset($_POST["status"]) && is_string($_POST["status"]) ? $_POST["status"] : "";
        if ($leadId === false || $leadId === null || !in_array($status, $statuses, true)) {
            $formError = "Select a valid lead and status.";
        } else {
            $prevStmt = $conn->prepare("SELECT name, email, interest, status FROM leads WHERE id = ? AND assigned_to = ?");
            $prevStmt->bind_param("ii", $leadId, $employeeId);
            $prevStmt->execute();
            $prevLead = $prevStmt->get_result()->fetch_assoc();
            $prevStmt->close();

            $statement = $conn->prepare("UPDATE leads SET status = ? WHERE id = ? AND assigned_to = ?");
            $statement->bind_param("sii", $status, $leadId, $employeeId);
            $statement->execute();
            $updated = $statement->affected_rows === 1;
            $statement->close();

            if ($updated) {
                if ($prevLead && $prevLead["status"] !== $status) {
                    audit_log($conn, "lead_status_changed", "lead", $leadId, $prevLead["name"], $prevLead["status"], $status);
                    $statusMsg = match ($status) {
                        "Contacted" => $employee["name"] . " has contacted you regarding this inquiry.",
                        "Qualified" => "Your inquiry has been qualified and is now under review by " . $employee["name"] . ".",
                        "Converted" => "Great news! Your inquiry has been converted and marked completed by " . $employee["name"] . ".",
                        "Lost" => "Your inquiry has been marked closed.",
                        default => "Your inquiry status was updated to {$status}.",
                    };
                    customer_sync_lead_update($conn, $leadId, $statusMsg);
                    customer_notify_status_changed($prevLead, $status, (string) $employee["name"]);
                    if (
                        in_array($status, ["Converted", "Lost"], true) ||
                        in_array((string) $prevLead["status"], ["Converted", "Lost"], true)
                    ) {
                        lead_automation_process_queue_if_enabled($conn, $employeeId, (string) $employee["name"]);
                    }
                }
                header("Location: employee_dashboard.php?notice=status");
                exit();
            }

            if ($prevLead) {
                header("Location: employee_dashboard.php?notice=status");
                exit();
            }
            $formError = "That lead is not assigned to your account.";
        }
    } elseif ($action === "update_temperature") {
        $leadId = filter_var($_POST["lead_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        $temperature = isset($_POST["temperature"]) && is_string($_POST["temperature"]) ? $_POST["temperature"] : "";
        if ($leadId === false || $leadId === null || !in_array($temperature, $temperatures, true)) {
            $formError = "Select a valid lead and temperature.";
        } else {
            $prevStmt = $conn->prepare("SELECT name, temperature FROM leads WHERE id = ? AND assigned_to = ?");
            $prevStmt->bind_param("ii", $leadId, $employeeId);
            $prevStmt->execute();
            $prevLead = $prevStmt->get_result()->fetch_assoc();
            $prevStmt->close();

            $statement = $conn->prepare("UPDATE leads SET temperature = ? WHERE id = ? AND assigned_to = ?");
            $statement->bind_param("sii", $temperature, $leadId, $employeeId);
            $statement->execute();
            $updated = $statement->affected_rows === 1;
            $statement->close();

            if ($updated) {
                if ($prevLead && $prevLead["temperature"] !== $temperature) {
                    audit_log($conn, "lead_temperature_changed", "lead", $leadId, $prevLead["name"], $prevLead["temperature"], $temperature);
                }
                header("Location: employee_dashboard.php?notice=temperature");
                exit();
            }

            if ($prevLead) {
                header("Location: employee_dashboard.php?notice=temperature");
                exit();
            }
            $formError = "That lead is not assigned to your account.";
        }
    } else {
        $formError = "Unknown action.";
    }
}

$summaryStatement = $conn->prepare(
    "SELECT COUNT(*) AS assigned,
            COALESCE(SUM(status = 'New'), 0) AS new_count,
            COALESCE(SUM(status IN ('Contacted', 'Qualified')), 0) AS active_count,
            COALESCE(SUM(status = 'Converted'), 0) AS converted_count,
            COALESCE(SUM(status = 'Lost'), 0) AS lost_count
     FROM leads
     WHERE assigned_to = ?"
);
$summaryStatement->bind_param("i", $employeeId);
$summaryStatement->execute();
$summary = $summaryStatement->get_result()->fetch_assoc();
$summaryStatement->close();

$chatUnreadStmt = $conn->prepare("SELECT COUNT(*) AS total FROM chat_messages WHERE recipient_id = ? AND read_at IS NULL");
$chatUnreadStmt->bind_param("i", $employeeId);
$chatUnreadStmt->execute();
$chatUnreadCount = (int) $chatUnreadStmt->get_result()->fetch_assoc()["total"];
$chatUnreadStmt->close();

$statusFilter = $_GET["status"] ?? "";
if (!in_array($statusFilter, $statuses, true)) {
    $statusFilter = "";
}
$temperatureFilter = isset($_GET["temperature"]) && is_string($_GET["temperature"]) ? $_GET["temperature"] : "";
if (!in_array($temperatureFilter, $temperatures, true)) {
    $temperatureFilter = "";
}
$customerChatUnreadStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM customer_agent_messages WHERE employee_id = ? AND read_by_staff = 0 AND sender_role = 'customer'"
);
$customerChatUnreadStmt->bind_param("i", $employeeId);
$customerChatUnreadStmt->execute();
$customerChatUnreadCount = (int) $customerChatUnreadStmt->get_result()->fetch_assoc()["total"];
$customerChatUnreadStmt->close();

$followUpFilter = isset($_GET["followup"]) && is_string($_GET["followup"]) ? $_GET["followup"] : "";
if (!in_array($followUpFilter, ["overdue", "today", "upcoming", "none"], true)) {
    $followUpFilter = "";
}
$eventCursorStatement = $conn->prepare("SELECT COALESCE(MAX(id), 0) AS cursor_id FROM lead_assignment_events WHERE employee_id = ?");
$eventCursorStatement->bind_param("i", $employeeId);
$eventCursorStatement->execute();
$notificationCursor = (int) $eventCursorStatement->get_result()->fetch_assoc()["cursor_id"];
$eventCursorStatement->close();

$leadStatement = $conn->prepare(
    "SELECT id, name, email, phone, company, interest, details, status, temperature, follow_up_at, created_at,
            (SELECT COUNT(*) FROM lead_notes n WHERE n.lead_id = leads.id) AS note_count,
            CASE
                WHEN follow_up_at IS NULL THEN 'none'
                WHEN status IN ('Converted', 'Lost') THEN 'closed'
                WHEN follow_up_at < NOW() THEN 'overdue'
                WHEN DATE(follow_up_at) = CURDATE() THEN 'today'
                ELSE 'upcoming'
            END AS follow_up_state,
            DATE_FORMAT(follow_up_at, '%d %b, %h:%i %p') AS follow_up_label
     FROM leads
     WHERE assigned_to = ?
       AND (? = '' OR status = ?)
       AND (? = '' OR temperature = ?)
       AND (
           ? = ''
           OR (? = 'overdue' AND follow_up_at IS NOT NULL AND status NOT IN ('Converted', 'Lost') AND follow_up_at < NOW())
           OR (? = 'today' AND follow_up_at IS NOT NULL AND status NOT IN ('Converted', 'Lost') AND follow_up_at >= NOW() AND DATE(follow_up_at) = CURDATE())
           OR (? = 'upcoming' AND follow_up_at IS NOT NULL AND status NOT IN ('Converted', 'Lost') AND DATE(follow_up_at) > CURDATE())
           OR (? = 'none' AND follow_up_at IS NULL)
       )
     ORDER BY
         CASE
             WHEN status NOT IN ('Converted', 'Lost') AND follow_up_at IS NOT NULL AND follow_up_at < NOW() THEN 0
             WHEN status NOT IN ('Converted', 'Lost') AND follow_up_at IS NOT NULL AND DATE(follow_up_at) = CURDATE() THEN 1
             ELSE 2
         END,
         created_at DESC, id DESC"
);
$leadStatement->bind_param(
    "isssssssss",
    $employeeId,
    $statusFilter,
    $statusFilter,
    $temperatureFilter,
    $temperatureFilter,
    $followUpFilter,
    $followUpFilter,
    $followUpFilter,
    $followUpFilter,
    $followUpFilter
);
$leadStatement->execute();
$leadRows = $leadStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$leadStatement->close();

$reminderStmt = $conn->prepare(
    "SELECT
        COALESCE(SUM(status NOT IN ('Converted', 'Lost') AND follow_up_at IS NOT NULL AND follow_up_at < NOW()), 0) AS overdue_count,
        COALESCE(SUM(status NOT IN ('Converted', 'Lost') AND follow_up_at IS NOT NULL AND follow_up_at >= NOW() AND DATE(follow_up_at) = CURDATE()), 0) AS today_count
     FROM leads
     WHERE assigned_to = ?"
);
$reminderStmt->bind_param("i", $employeeId);
$reminderStmt->execute();
$reminderSummary = $reminderStmt->get_result()->fetch_assoc();
$reminderStmt->close();
$overdueCount = (int) ($reminderSummary["overdue_count"] ?? 0);
$dueTodayCount = (int) ($reminderSummary["today_count"] ?? 0);

$notices = ["status" => "Lead status updated.", "temperature" => "Lead temperature updated.", "created" => "Lead added to your list."];
$notice = $notices[$_GET["notice"] ?? ""] ?? "";
function employee_dashboard_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Dashboard | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css">
    <style>
        main { padding: 36px 0 64px; }
        .dashboard-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 20px; flex-wrap: wrap; }
        .dashboard-heading h1 { font-size: 2.5rem; }
        .kpis { display: grid; grid-template-columns: repeat(5, 1fr); gap: 14px; margin: 24px 0 36px; }
        .kpi, .panel, .reply-card { padding: 20px; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; }
        .kpi-label { color: #64748b; font-size: .9rem; font-weight: 700; }
        .kpi-value { margin-top: 4px; color: #10213f; font-size: 1.8rem; font-weight: 800; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px; border-bottom: 1px solid #e2e8f0; text-align: left; vertical-align: top; }
        th { color: #10213f; white-space: nowrap; }
        .filters, .status-form { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .filters { margin: 18px 0; }
        .filters select, .status-form select { width: auto; min-width: 130px; padding: 8px; }
        .status-form .button { padding: 8px 10px; font-size: .9rem; }
        .lead-detail { max-width: 300px; white-space: pre-wrap; overflow-wrap: anywhere; }
        .status-pill { display: inline-block; padding: 3px 9px; border-radius: 999px; background: #e2e8f0; font-size: .85rem; font-weight: 700; }
        .status-converted { background: #dcfce7; color: #166534; }
        .status-lost { background: #fee2e2; color: #991b1b; }
        .status-new { background: #dbeafe; color: #1d4ed8; }
        .badge { display: inline-block; min-width: 20px; padding: 1px 6px; border-radius: 999px; background: #dbeafe; color: #1d4ed8; text-align: center; font-size: .8rem; }
        .notice, .error { margin: 16px 0; padding: 12px 16px; border-radius: 8px; }
        .notice { background: #dcfce7; color: #166534; }
        .error { background: #fee2e2; color: #991b1b; }
        .reply-card { margin: 28px 0; }
        .reply-text { white-space: pre-wrap; overflow-wrap: anywhere; }
        .dashboard-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        @media (max-width: 900px) { .kpis { grid-template-columns: repeat(3, 1fr); } }
        @media (max-width: 600px) { .kpis { grid-template-columns: repeat(2, 1fr); } }
        body.employee-dashboard { background: #f0fdfa; }
        .employee-dashboard main.wrap { padding: 34px 0 64px; }
        .employee-dashboard .dashboard-heading { align-items: center; padding: 26px 30px; border: 1px solid #99f6e4; border-radius: 18px; background: linear-gradient(115deg, #0f766e, #0e7490 62%, #2563eb); box-shadow: 0 14px 32px rgba(15, 118, 110, .15); }
        .employee-dashboard .dashboard-heading h1 { margin: 6px 0 8px; color: #fff; }
        .employee-dashboard .dashboard-heading .eyebrow { color: #99f6e4; }
        .employee-dashboard .dashboard-heading .muted { margin: 0; color: #e0f2fe; }
        .employee-dashboard .dashboard-actions .button { background: #fff; color: #0f766e; }
        .employee-dashboard .dashboard-actions .button:hover { background: #ccfbf1; }
        .employee-dashboard .kpis { grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 14px; }
        .employee-dashboard .kpi { position: relative; overflow: hidden; border: 1px solid #dbeafe; border-top: 4px solid var(--employee-kpi); border-radius: 13px; box-shadow: 0 7px 20px rgba(15, 118, 110, .06); }
        .employee-dashboard .kpi:nth-child(1) { --employee-kpi: #0891b2; }
        .employee-dashboard .kpi:nth-child(2) { --employee-kpi: #d97706; }
        .employee-dashboard .kpi:nth-child(3) { --employee-kpi: #2563eb; }
        .employee-dashboard .kpi:nth-child(4) { --employee-kpi: #059669; }
        .employee-dashboard .kpi:nth-child(5) { --employee-kpi: #e11d48; }
        .employee-dashboard .kpi-label { color: #475569; }
        .employee-dashboard .kpi-value { color: #0f172a; }
        .assignment-summary { display: flex; align-items: center; gap: 12px; margin: 18px 0; padding: 15px 18px; border: 1px solid #fbbf24; border-left: 5px solid #f59e0b; border-radius: 12px; color: #78350f; background: #fffbeb; box-shadow: 0 6px 18px rgba(217, 119, 6, .08); }
        .assignment-summary-mark { display: grid; flex: 0 0 34px; width: 34px; height: 34px; place-items: center; border-radius: 50%; color: #fff; background: #f59e0b; font-weight: 800; }
        .assignment-live { display: grid; gap: 8px; margin: 18px 0; }
        .assignment-live[hidden] { display: none; }
        .assignment-live-item { padding: 14px 18px; border: 1px solid #5eead4; border-left: 5px solid #0d9488; border-radius: 11px; color: #134e4a; background: #ccfbf1; box-shadow: 0 6px 18px rgba(13, 148, 136, .1); }
        .assignment-live-item strong { color: #115e59; }
        .employee-dashboard section > h2 { color: #0f4c5c; }
        .employee-dashboard .panel { border-color: #d5e9ee; border-radius: 14px; box-shadow: 0 8px 22px rgba(15, 76, 92, .055); }
        .employee-dashboard table th { color: #164e63; background: #ecfeff; }
        .employee-dashboard table td { border-color: #e2e8f0; }
        .employee-dashboard tbody tr:hover { background: #f0fdfa; }
        .employee-dashboard .lead-row-new { background: #fffbeb; box-shadow: inset 4px 0 #f59e0b; }
        .employee-dashboard .lead-row-new:hover { background: #fef3c7; }
        .new-lead-badge { display: inline-block; margin-left: 7px; padding: 3px 8px; border-radius: 999px; color: #92400e; background: #fde68a; font-size: .69rem; font-weight: 900; letter-spacing: .06em; vertical-align: middle; }
        .temperature-badge { display: inline-block; padding: 4px 9px; border-radius: 999px; font-size: .76rem; font-weight: 800; }
        .temperature-hot { color: #b91c1c; background: #fee2e2; }
        .temperature-warm { color: #92400e; background: #fef3c7; }
        .temperature-cold { color: #1d4ed8; background: #dbeafe; }
        .temperature-form { display: flex; align-items: center; gap: 6px; margin-top: 8px; }
        .temperature-form select { width: auto; min-width: 90px; padding: 7px; }
        .temperature-form .button { padding: 7px 9px; font-size: .82rem; }
        .client-contact-actions { display: flex; align-items: center; gap: 7px; flex-wrap: wrap; margin: 4px 0; }
        .client-contact-actions a { font-size: .86rem; font-weight: 700; }
        .whatsapp-link { color: #15803d !important; }
        .whatsapp-link:hover { color: #166534 !important; }
        .call-link { padding: 2px 8px; border-radius: 999px; color: #1d4ed8 !important; background: #dbeafe; }
        .email-contact-link { color: #0369a1 !important; overflow-wrap: anywhere; }
        .email-contact-link:hover { color: #075985 !important; }
        .employee-dashboard .status-form select { border-radius: 999px; font-weight: 700; }
        .employee-dashboard .status-pill.status-qualified { color: #92400e; background: #fef3c7; }
        .employee-dashboard .status-pill.status-contacted { color: #0f766e; background: #ccfbf1; }
        .employee-dashboard .button { background: #0f766e; }
        .employee-dashboard .button:hover { background: #115e59; }
        .fu-summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin: 14px 0; padding: 13px 18px; border: 1px solid #fecaca; border-left: 5px solid #dc2626; border-radius: 12px; color: #7f1d1d; background: #fef2f2; }
        .fu-summary.is-today { border-color: #fcd34d; border-left-color: #d97706; color: #78350f; background: #fffbeb; }
        .fu-summary a { color: inherit; font-weight: 800; text-decoration: underline; }
        .fu-pill { display: inline-block; margin-bottom: 6px; padding: 3px 9px; border-radius: 999px; font-size: .74rem; font-weight: 800; white-space: nowrap; }
        .fu-overdue { color: #b91c1c; background: #fee2e2; }
        .fu-today { color: #92400e; background: #fef3c7; }
        .fu-upcoming, .fu-closed { color: #0369a1; background: #e0f2fe; }
        .fu-none { color: #64748b; background: #f1f5f9; }
        .lead-timeline-link { display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; padding: 6px 10px; border: 1px solid #99f6e4; border-radius: 8px; color: #0f766e; background: #f0fdfa; font-size: .8rem; font-weight: 700; white-space: nowrap; }
        .lead-timeline-link:hover { background: #ccfbf1; }
        @media (max-width: 900px) { .employee-dashboard .kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        @media (max-width: 600px) { .employee-dashboard .dashboard-heading { align-items: flex-start; padding: 22px; } .employee-dashboard .dashboard-actions { width: 100%; } .employee-dashboard .dashboard-actions .button { flex: 1; text-align: center; } .employee-dashboard .kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    </style>
</head>
<body class="employee-dashboard">
<header>
    <nav class="nav wrap" aria-label="Employee navigation">
        <a class="brand" href="employee_dashboard.php">Speed <span>Technolabs</span></a>
        <div class="links">
            <a class="active" href="employee_dashboard.php">Employee Dashboard</a>
            <a href="add_lead.php">Add Lead</a>
            <a href="chat.php">Team Chat <span class="badge"><?= $chatUnreadCount ?></span></a>
            <a href="customer_chats.php">Customer Chats <span class="badge"><?= $customerChatUnreadCount ?></span></a>
            <form class="nav-logout-form" action="logout.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= employee_dashboard_h($csrfToken) ?>">
                <button class="nav-logout-button" type="submit">Log Out</button>
            </form>
        </div>
    </nav>
</header>
<main class="wrap">
    <div class="dashboard-heading">
        <div>
            <div class="eyebrow">Employee Workspace</div>
            <h1>Welcome, <?= employee_dashboard_h($employee["name"]) ?></h1>
            <p class="muted">Here are the leads assigned to you and your current progress.</p>
        </div>
        <div class="dashboard-actions">
            <a class="button" href="add_lead.php">Add Lead</a>
            <a class="button" href="customer_chats.php">Customer Chats</a>
            <a class="button" href="chat.php">Team Chat</a>
        </div>
    </div>
    <?php if ($notice !== ""): ?><p class="notice"><?= employee_dashboard_h($notice) ?></p><?php endif; ?>
    <?php if ($formError !== ""): ?><p class="error"><?= employee_dashboard_h($formError) ?></p><?php endif; ?>
    <?php if ((int) $summary["new_count"] > 0): ?>
        <div class="assignment-summary" role="status">
            <span class="assignment-summary-mark">!</span>
            <div><strong>You have <?= (int) $summary["new_count"] ?> new assigned lead<?= (int) $summary["new_count"] === 1 ? "" : "s" ?>.</strong> New leads are highlighted below.</div>
        </div>
    <?php endif; ?>
    <?php if ($overdueCount > 0 || $dueTodayCount > 0): ?>
        <div class="fu-summary <?= $overdueCount > 0 ? "" : "is-today" ?>" role="status">
            <div>
                <?php if ($overdueCount > 0): ?>
                    <strong><?= $overdueCount ?> overdue follow-up<?= $overdueCount === 1 ? "" : "s" ?></strong>
                <?php endif; ?>
                <?php if ($overdueCount > 0 && $dueTodayCount > 0): ?> · <?php endif; ?>
                <?php if ($dueTodayCount > 0): ?>
                    <strong><?= $dueTodayCount ?> follow-up<?= $dueTodayCount === 1 ? "" : "s" ?> due today</strong>
                <?php endif; ?>
            </div>
            <div>
                <?php if ($overdueCount > 0): ?><a href="employee_dashboard.php?followup=overdue">View overdue</a><?php endif; ?>
                <?php if ($overdueCount > 0 && $dueTodayCount > 0): ?> · <?php endif; ?>
                <?php if ($dueTodayCount > 0): ?><a href="employee_dashboard.php?followup=today">View today</a><?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <div id="assignment-live" class="assignment-live" aria-live="polite" aria-relevant="additions" hidden></div>

    <section class="kpis" aria-label="My lead metrics">
        <article class="kpi"><div class="kpi-label">Assigned Leads</div><div class="kpi-value"><?= (int) $summary["assigned"] ?></div></article>
        <article class="kpi"><div class="kpi-label">New</div><div class="kpi-value"><?= (int) $summary["new_count"] ?></div></article>
        <article class="kpi"><div class="kpi-label">In Progress</div><div class="kpi-value"><?= (int) $summary["active_count"] ?></div></article>
        <article class="kpi"><div class="kpi-label">Converted</div><div class="kpi-value"><?= (int) $summary["converted_count"] ?></div></article>
        <article class="kpi"><div class="kpi-label">Lost</div><div class="kpi-value"><?= (int) $summary["lost_count"] ?></div></article>
    </section>

    <section>
        <h2>My Leads</h2>
        <form class="filters" method="get">
            <label for="status-filter">Filter by status</label>
            <select id="status-filter" name="status">
                <option value="">All statuses</option>
                <?php foreach ($statuses as $status): ?>
                    <option value="<?= employee_dashboard_h($status) ?>" <?= $statusFilter === $status ? "selected" : "" ?>>
                        <?= employee_dashboard_h($status) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <label for="temperature-filter">Temperature</label>
            <select id="temperature-filter" name="temperature">
                <option value="">All temperatures</option>
                <?php foreach ($temperatures as $temperature): ?>
                    <option value="<?= employee_dashboard_h($temperature) ?>" <?= $temperatureFilter === $temperature ? "selected" : "" ?>><?= employee_dashboard_h($temperature) ?></option>
                <?php endforeach; ?>
            </select>
            <label for="followup-filter">Follow-up</label>
            <select id="followup-filter" name="followup">
                <option value="">All follow-ups</option>
                <option value="overdue" <?= $followUpFilter === "overdue" ? "selected" : "" ?>>Overdue</option>
                <option value="today" <?= $followUpFilter === "today" ? "selected" : "" ?>>Due Today</option>
                <option value="upcoming" <?= $followUpFilter === "upcoming" ? "selected" : "" ?>>Upcoming</option>
                <option value="none" <?= $followUpFilter === "none" ? "selected" : "" ?>>Not Scheduled</option>
            </select>
            <button class="button" type="submit">Filter</button>
            <a href="employee_dashboard.php">Clear</a>
        </form>
        <div class="panel table-wrap">
            <table>
                <thead><tr><th>Lead / Contact</th><th>Interest and Details</th><th>Follow-up / Received</th><th>Temperature</th><th>Status</th><th>Update</th></tr></thead>
                <tbody>
                <?php if (!$leadRows): ?>
                    <tr><td colspan="6"><?= $statusFilter === "" && $temperatureFilter === "" && $followUpFilter === "" ? "No leads are assigned to you yet." : "No assigned leads match these filters." ?></td></tr>
                <?php else: foreach ($leadRows as $lead): ?>
                    <?php $statusClass = strtolower($lead["status"]); ?>
                    <?php $isNewAssignment = $lead["status"] === "New"; ?>
                    <?php
                    $phoneDigits = preg_replace('/\D+/', '', $lead["phone"]);
                    $whatsappDigits = $phoneDigits;
                    if (strlen($whatsappDigits) === 10) {
                        $whatsappDigits = "91" . $whatsappDigits;
                    } elseif (strlen($whatsappDigits) === 11 && str_starts_with($whatsappDigits, "0")) {
                        $whatsappDigits = "91" . substr($whatsappDigits, 1);
                    }
                    $whatsappMessage = "Hello " . $lead["name"] . ", this is " . $employee["name"] . " from Speed Technolabs. I am following up on your interest in " . $lead["interest"] . ". Is now a good time to discuss how we can help?";
                    $emailSubject = "Following up on " . $lead["interest"] . " | Speed Technolabs";
                    $emailBody = "Hello " . $lead["name"] . ",\n\nThis is " . $employee["name"] . " from Speed Technolabs. I am following up on your interest in " . $lead["interest"] . ". I would be happy to learn more about your requirements and discuss how we can help. Please let me know a convenient time for a quick conversation.\n\nRegards,\n" . $employee["name"] . "\nSpeed Technolabs";
                    ?>
                    <tr id="lead-<?= (int) $lead["id"] ?>" class="<?= $isNewAssignment ? "lead-row-new" : "" ?>">
                        <td>
                            <strong><?= employee_dashboard_h($lead["name"]) ?></strong><?php if ($isNewAssignment): ?> <span class="new-lead-badge">NEW</span><?php endif; ?><br>
                            <?php if ($lead["email"] !== ""): ?>
                                <a class="email-contact-link" href="https://mail.google.com/mail/u/0/?view=cm&amp;fs=1&amp;to=<?= rawurlencode($lead["email"]) ?>&amp;su=<?= rawurlencode($emailSubject) ?>&amp;body=<?= rawurlencode($emailBody) ?>" target="_blank" rel="noopener noreferrer" aria-label="Open a prefilled Gmail message to <?= employee_dashboard_h($lead["name"]) ?>"><?= employee_dashboard_h($lead["email"]) ?></a>
                            <?php else: ?><span class="muted">No email provided</span><?php endif; ?>
                            <?php if ($lead["phone"] !== "" && $phoneDigits !== ""): ?>
                                <div class="client-contact-actions">
                                    <a class="whatsapp-link" href="https://wa.me/<?= employee_dashboard_h($whatsappDigits) ?>?text=<?= rawurlencode($whatsappMessage) ?>" target="_blank" rel="noopener noreferrer" aria-label="Open WhatsApp message for <?= employee_dashboard_h($lead["name"]) ?>"><?= employee_dashboard_h($lead["phone"]) ?></a>
                                    <a class="call-link" href="tel:<?= employee_dashboard_h($phoneDigits) ?>" aria-label="Call <?= employee_dashboard_h($lead["name"]) ?>">Call</a>
                                </div>
                            <?php elseif ($lead["phone"] !== ""): ?><div><?= employee_dashboard_h($lead["phone"]) ?></div><?php else: ?><span class="muted">No phone provided</span><?php endif; ?>
                            <?= employee_dashboard_h($lead["company"]) ?>
                        </td>
                        <td>
                            <strong><?= employee_dashboard_h($lead["interest"]) ?></strong>
                            <div class="lead-detail"><?= nl2br(employee_dashboard_h($lead["details"])) ?></div>
                        </td>
                        <td>
                            <?php
                            $fuState = $lead["follow_up_state"];
                            $fuText = match ($fuState) {
                                "overdue" => "Overdue · " . $lead["follow_up_label"],
                                "today" => "Today · " . $lead["follow_up_label"],
                                "upcoming" => $lead["follow_up_label"],
                                "closed" => "Closed",
                                default => "No reminder",
                            };
                            ?>
                            <span class="fu-pill fu-<?= employee_dashboard_h($fuState) ?>"><?= employee_dashboard_h($fuText) ?></span><br>
                            <small class="muted">Received: <?= employee_dashboard_h($lead["created_at"]) ?></small>
                        </td>
                        <td>
                            <span class="temperature-badge temperature-<?= employee_dashboard_h(strtolower($lead["temperature"])) ?>"><?= employee_dashboard_h($lead["temperature"]) ?></span>
                            <form class="temperature-form" method="post">
                                <input type="hidden" name="csrf_token" value="<?= employee_dashboard_h($csrfToken) ?>">
                                <input type="hidden" name="action" value="update_temperature">
                                <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                                <select name="temperature" aria-label="Update temperature for <?= employee_dashboard_h($lead["name"]) ?>">
                                    <?php foreach ($temperatures as $temperature): ?>
                                        <option value="<?= employee_dashboard_h($temperature) ?>" <?= $lead["temperature"] === $temperature ? "selected" : "" ?>><?= employee_dashboard_h($temperature) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="button" type="submit">Save</button>
                            </form>
                            <a class="lead-timeline-link" href="lead_details.php?id=<?= (int) $lead["id"] ?>">Notes &amp; Follow-up (<?= (int) $lead["note_count"] ?>)</a>
                        </td>
                        <td><span class="status-pill status-<?= employee_dashboard_h($statusClass) ?>"><?= employee_dashboard_h($lead["status"]) ?></span></td>
                        <td>
                            <form class="status-form" method="post">
                                <input type="hidden" name="csrf_token" value="<?= employee_dashboard_h($csrfToken) ?>">
                                <input type="hidden" name="action" value="update_status">
                                <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                                <select name="status" aria-label="Update status for <?= employee_dashboard_h($lead["name"]) ?>">
                                    <?php foreach ($statuses as $status): ?>
                                        <option value="<?= employee_dashboard_h($status) ?>" <?= $lead["status"] === $status ? "selected" : "" ?>>
                                            <?= employee_dashboard_h($status) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="button" type="submit">Save</button>
                            </form>
                            <a class="lead-timeline-link" href="lead_details.php?id=<?= (int) $lead["id"] ?>">Notes &amp; Follow-up (<?= (int) $lead["note_count"] ?>)</a>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<script>
(() => {
    let after = <?= $notificationCursor ?>;
    const liveBox = document.getElementById("assignment-live");

    async function checkForAssignments() {
        try {
            const response = await fetch("employee_lead_notifications.php?after=" + encodeURIComponent(after), {
                headers: { "Accept": "application/json" },
                cache: "no-store"
            });
            if (response.status === 401 || response.status === 403) return;
            if (!response.ok) throw new Error("Notification check failed");
            const payload = await response.json();
            if (Array.isArray(payload.events) && payload.events.length > 0) {
                liveBox.hidden = false;
                for (const event of payload.events) {
                    const item = document.createElement("div");
                    item.className = "assignment-live-item";
                    const title = document.createElement("strong");
                    title.textContent = "New lead assigned: " + event.name;
                    item.appendChild(title);
                    if (event.interest) {
                        const interest = document.createElement("span");
                        interest.textContent = " · " + event.interest;
                        item.appendChild(interest);
                    }
                    liveBox.prepend(item);
                }
            }
            if (Number.isInteger(payload.cursor)) after = Math.max(after, payload.cursor);
        } catch (error) {
            // Keep polling so a brief connection issue does not hide a later assignment.
        }
        window.setTimeout(checkForAssignments, 12000);
    }

    checkForAssignments();
})();
</script>
</body>
</html>
