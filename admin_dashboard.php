<?php
require_once __DIR__ . "/admin_auth.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/lead_mailer.php";
require_once __DIR__ . "/lead_automation.php";
require_once __DIR__ . "/audit_log.php";

$conn = db_connect();
$adminNameStatement = $conn->prepare("SELECT name FROM signup WHERE id = ? AND role = 'admin'");
$adminId = (int) $_SESSION["user_id"];
$adminNameStatement->bind_param("i", $adminId);
$adminNameStatement->execute();
$adminName = $adminNameStatement->get_result()->fetch_assoc()["name"] ?? "Speed Technolabs Team";
$adminNameStatement->close();
$statuses = ["New", "Contacted", "Qualified", "Converted", "Lost"];
$temperatures = ["Hot", "Warm", "Cold"];
$csrfToken = $_SESSION["csrf_token"] ?? bin2hex(random_bytes(32));
$_SESSION["csrf_token"] = $csrfToken;
$formError = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postedToken = $_POST["csrf_token"] ?? "";
    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $formError = "Your session token expired. Refresh the page and try again.";
    } else {
        $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";
        $leadId = filter_var($_POST["lead_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);

        if ($leadId === false || $leadId === null) {
            $formError = "Select a valid lead.";
        } elseif ($action === "update_status") {
            $status = isset($_POST["status"]) && is_string($_POST["status"]) ? $_POST["status"] : "";
            if (!in_array($status, $statuses, true)) {
                $formError = "Select a valid lead status.";
            } else {
                $prevStmt = $conn->prepare(
                    "SELECT l.name, l.email, l.interest, l.status, s.name AS employee_name
                     FROM leads l
                     LEFT JOIN signup s ON s.id = l.assigned_to
                     WHERE l.id = ?"
                );
                $prevStmt->bind_param("i", $leadId);
                $prevStmt->execute();
                $prevLead = $prevStmt->get_result()->fetch_assoc();
                $prevStmt->close();

                $statement = $conn->prepare("UPDATE leads SET status = ? WHERE id = ?");
                $statement->bind_param("si", $status, $leadId);
                $statement->execute();
                $statement->close();
                if ($prevLead && $prevLead["status"] !== $status) {
                    audit_log($conn, "lead_status_changed", "lead", $leadId, $prevLead["name"], $prevLead["status"], $status);
                    $statusMsg = match ($status) {
                        "Contacted" => "Our team has contacted you regarding this inquiry.",
                        "Qualified" => "Your inquiry has been qualified and is now under review.",
                        "Converted" => "Great news! Your inquiry has been converted and marked completed.",
                        "Lost" => "Your inquiry has been marked closed.",
                        default => "Your inquiry status was updated to {$status}.",
                    };
                    customer_sync_lead_update($conn, $leadId, $statusMsg);
                    customer_notify_status_changed($prevLead, $status, (string) ($prevLead["employee_name"] ?? ""));
                    if (
                        in_array($status, ["Converted", "Lost"], true) ||
                        in_array((string) $prevLead["status"], ["Converted", "Lost"], true)
                    ) {
                        lead_automation_process_queue_if_enabled($conn, $adminId, $adminName);
                    }
                }
                header("Location: admin_dashboard.php?notice=status");
                exit();
            }
        } elseif ($action === "update_temperature") {
            $temperature = isset($_POST["temperature"]) && is_string($_POST["temperature"]) ? $_POST["temperature"] : "";
            if (!in_array($temperature, $temperatures, true)) {
                $formError = "Select a valid lead temperature.";
            } else {
                $prevStmt = $conn->prepare("SELECT name, temperature FROM leads WHERE id = ?");
                $prevStmt->bind_param("i", $leadId);
                $prevStmt->execute();
                $prevLead = $prevStmt->get_result()->fetch_assoc();
                $prevStmt->close();

                $statement = $conn->prepare("UPDATE leads SET temperature = ? WHERE id = ?");
                $statement->bind_param("si", $temperature, $leadId);
                $statement->execute();
                $statement->close();
                if ($prevLead && $prevLead["temperature"] !== $temperature) {
                    audit_log($conn, "lead_temperature_changed", "lead", $leadId, $prevLead["name"], $prevLead["temperature"], $temperature);
                }
                header("Location: admin_dashboard.php?notice=temperature");
                exit();
            }
        } elseif ($action === "reassign") {
            $assignedTo = isset($_POST["assigned_to"]) && is_string($_POST["assigned_to"]) ? trim($_POST["assigned_to"]) : "";
            $assignedEmployeeId = null;
            if ($assignedTo === "") {
                $statement = $conn->prepare("UPDATE leads SET assigned_to = NULL WHERE id = ?");
                $statement->bind_param("i", $leadId);
            } else {
                $employeeId = filter_var($assignedTo, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
                $employeeCheck = $employeeId === false
                    ? false
                    : $conn->prepare("SELECT id FROM signup WHERE id = ? AND role = 'user' AND is_verified = 1");
                if ($employeeCheck === false) {
                    $formError = "Select a valid employee.";
                } else {
                    $employeeCheck->bind_param("i", $employeeId);
                    $employeeCheck->execute();
                    $employeeExists = $employeeCheck->get_result()->num_rows === 1;
                    $employeeCheck->close();
                    if (!$employeeExists) {
                        $formError = "Select a valid employee.";
                    } else {
                        $assignedEmployeeId = (int) $employeeId;
                        $statement = $conn->prepare("UPDATE leads SET assigned_to = ? WHERE id = ?");
                        $statement->bind_param("ii", $employeeId, $leadId);
                    }
                }
            }

            if ($formError === "") {
                try {
                    $conn->begin_transaction();
                    $currentStmt = $conn->prepare(
                        "SELECT id, name, email, phone, company, interest, details, source, temperature, assigned_to
                         FROM leads
                         WHERE id = ?
                         FOR UPDATE"
                    );
                    $currentStmt->bind_param("i", $leadId);
                    $currentStmt->execute();
                    $currentLead = $currentStmt->get_result()->fetch_assoc();
                    $currentStmt->close();
                    if (!$currentLead) {
                        $statement->close();
                        $conn->rollback();
                        $formError = "Select a valid lead.";
                    } else {
                        $previousAssigneeId = $currentLead["assigned_to"] === null ? null : (int) $currentLead["assigned_to"];
                        $shouldNotifyEmployee = $assignedEmployeeId !== null && $assignedEmployeeId !== $previousAssigneeId;
                        $statement->execute();
                        $statement->close();
                        if ($shouldNotifyEmployee) {
                            $eventStatement = $conn->prepare("INSERT INTO lead_assignment_events (lead_id, employee_id) VALUES (?, ?)");
                            $eventStatement->bind_param("ii", $leadId, $assignedEmployeeId);
                            $eventStatement->execute();
                            $eventStatement->close();
                        }
                        $conn->commit();
                        $newEmpName = "Unassigned";
                        if ($previousAssigneeId !== $assignedEmployeeId) {
                            $oldEmpName = "Unassigned";
                            if ($previousAssigneeId !== null) {
                                $nStmt = $conn->prepare("SELECT name FROM signup WHERE id = ?");
                                $nStmt->bind_param("i", $previousAssigneeId);
                                $nStmt->execute();
                                $oldEmpRow = $nStmt->get_result()->fetch_assoc();
                                $nStmt->close();
                                $oldEmpName = $oldEmpRow["name"] ?? ("User #" . $previousAssigneeId);
                            }
                            if ($assignedEmployeeId !== null) {
                                $nStmt = $conn->prepare("SELECT name FROM signup WHERE id = ?");
                                $nStmt->bind_param("i", $assignedEmployeeId);
                                $nStmt->execute();
                                $newEmpRow = $nStmt->get_result()->fetch_assoc();
                                $nStmt->close();
                                $newEmpName = $newEmpRow["name"] ?? ("User #" . $assignedEmployeeId);
                            }
                            audit_log($conn, "lead_assigned", "lead", $leadId, $currentLead["name"], $oldEmpName, $newEmpName);
                            $assignMsg = $assignedEmployeeId !== null
                                ? "Agent {$newEmpName} has been assigned to your inquiry. You can now chat directly from your dashboard."
                                : "Your inquiry is temporarily unassigned while our team reallocates it.";
                            customer_sync_lead_update($conn, $leadId, $assignMsg);
                        }
                        if ($shouldNotifyEmployee) {
                            lead_notify_employee_assigned($conn, $assignedEmployeeId, $currentLead, $adminName);
                            customer_notify_agent_assigned($currentLead, $newEmpName);
                        }
                        if ($previousAssigneeId !== $assignedEmployeeId) {
                            lead_automation_process_queue_if_enabled($conn, $adminId, $adminName);
                        }
                        header("Location: admin_dashboard.php?notice=reassigned");
                        exit();
                    }
                } catch (mysqli_sql_exception $error) {
                    $conn->rollback();
                    error_log("Lead reassignment failed: " . $error->getMessage());
                    $formError = "The lead assignment could not be saved.";
                }
            }
        } elseif ($action === "delete") {
            $snapStmt = $conn->prepare("SELECT name, email, interest, status FROM leads WHERE id = ?");
            $snapStmt->bind_param("i", $leadId);
            $snapStmt->execute();
            $snap = $snapStmt->get_result()->fetch_assoc();
            $snapStmt->close();

            $statement = $conn->prepare("DELETE FROM leads WHERE id = ?");
            $statement->bind_param("i", $leadId);
            $statement->execute();
            $deleted = $statement->affected_rows === 1;
            $statement->close();
            if ($deleted && $snap) {
                audit_log(
                    $conn,
                    "lead_deleted",
                    "lead",
                    $leadId,
                    $snap["name"],
                    $snap["status"],
                    "Deleted",
                    "Interest: " . $snap["interest"] . ($snap["email"] !== "" ? " · Email: " . $snap["email"] : "")
                );
            }
            if ($deleted) {
                lead_automation_process_queue_if_enabled($conn, $adminId, $adminName);
            }
            header("Location: admin_dashboard.php?notice=deleted");
            exit();
        } else {
            $formError = "Unknown action.";
        }
    }
}

$employeeFilter = (!is_array($_GET["employee"] ?? null)) ? max(0, (int) ($_GET["employee"] ?? 0)) : 0;
$statusFilter = isset($_GET["status"]) && is_string($_GET["status"]) ? $_GET["status"] : "";
if (!in_array($statusFilter, $statuses, true)) {
    $statusFilter = "";
}
$temperatureFilter = isset($_GET["temperature"]) && is_string($_GET["temperature"]) ? $_GET["temperature"] : "";
if (!in_array($temperatureFilter, $temperatures, true)) {
    $temperatureFilter = "";
}
$followUpFilter = isset($_GET["followup"]) && is_string($_GET["followup"]) ? $_GET["followup"] : "";
if (!in_array($followUpFilter, ["overdue", "today", "upcoming", "none"], true)) {
    $followUpFilter = "";
}
$employeeStatement = $conn->prepare("SELECT id, name FROM signup WHERE role = 'user' AND is_verified = 1 ORDER BY name");
$employeeStatement->execute();
$employees = $employeeStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$employeeStatement->close();

$leadStatement = $conn->prepare(
    "SELECT l.id, l.name, l.email, l.phone, l.company, l.interest, l.details,
            l.status, l.temperature, l.follow_up_at, l.assigned_to, l.created_at, s.name AS employee_name,
            (SELECT COUNT(*) FROM lead_notes n WHERE n.lead_id = l.id) AS note_count,
            CASE
                WHEN l.follow_up_at IS NULL THEN 'none'
                WHEN l.status IN ('Converted', 'Lost') THEN 'closed'
                WHEN l.follow_up_at < NOW() THEN 'overdue'
                WHEN DATE(l.follow_up_at) = CURDATE() THEN 'today'
                ELSE 'upcoming'
            END AS follow_up_state,
            DATE_FORMAT(l.follow_up_at, '%d %b, %h:%i %p') AS follow_up_label
     FROM leads l
     LEFT JOIN signup s ON s.id = l.assigned_to
     WHERE (? = 0 OR l.assigned_to = ?)
       AND (? = '' OR l.status = ?)
       AND (? = '' OR l.temperature = ?)
       AND (
           ? = ''
           OR (? = 'overdue' AND l.follow_up_at IS NOT NULL AND l.status NOT IN ('Converted', 'Lost') AND l.follow_up_at < NOW())
           OR (? = 'today' AND l.follow_up_at IS NOT NULL AND l.status NOT IN ('Converted', 'Lost') AND l.follow_up_at >= NOW() AND DATE(l.follow_up_at) = CURDATE())
           OR (? = 'upcoming' AND l.follow_up_at IS NOT NULL AND l.status NOT IN ('Converted', 'Lost') AND DATE(l.follow_up_at) > CURDATE())
           OR (? = 'none' AND l.follow_up_at IS NULL)
       )
     ORDER BY
         CASE
             WHEN l.status NOT IN ('Converted', 'Lost') AND l.follow_up_at IS NOT NULL AND l.follow_up_at < NOW() THEN 0
             WHEN l.status NOT IN ('Converted', 'Lost') AND l.follow_up_at IS NOT NULL AND DATE(l.follow_up_at) = CURDATE() THEN 1
             ELSE 2
         END,
         l.created_at DESC, l.id DESC"
);
$leadStatement->bind_param(
    "iisssssssss",
    $employeeFilter,
    $employeeFilter,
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
$leads = $leadStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$leadStatement->close();

$reminderSummary = $conn->query(
    "SELECT
        COALESCE(SUM(status NOT IN ('Converted', 'Lost') AND follow_up_at IS NOT NULL AND follow_up_at < NOW()), 0) AS overdue_count,
        COALESCE(SUM(status NOT IN ('Converted', 'Lost') AND follow_up_at IS NOT NULL AND follow_up_at >= NOW() AND DATE(follow_up_at) = CURDATE()), 0) AS today_count
     FROM leads"
)->fetch_assoc();
$overdueCount = (int) ($reminderSummary["overdue_count"] ?? 0);
$dueTodayCount = (int) ($reminderSummary["today_count"] ?? 0);

$newLeadCountStatement = $conn->prepare("SELECT COUNT(*) AS new_count FROM leads WHERE status = 'New'");
$newLeadCountStatement->execute();
$newLeadCount = (int) $newLeadCountStatement->get_result()->fetch_assoc()["new_count"];
$newLeadCountStatement->close();
$notificationCursorStatement = $conn->prepare("SELECT COALESCE(MAX(id), 0) AS cursor_id FROM leads");
$notificationCursorStatement->execute();
$notificationCursor = (int) $notificationCursorStatement->get_result()->fetch_assoc()["cursor_id"];
$notificationCursorStatement->close();

$notices = [
    "created" => "Lead added successfully.",
    "status" => "Lead status updated.",
    "temperature" => "Lead temperature updated.",
    "reassigned" => "Lead assignment updated.",
    "deleted" => "Lead deleted.",
];
$notice = $notices[$_GET["notice"] ?? ""] ?? "";
function admin_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261230">
    <style>
        .admin-dashboard { background: #f5f3ff; }
        .admin-main { width: calc(100% - 36px); max-width: 1480px; padding: 28px 0 56px; }
        .admin-page-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 20px; margin-bottom: 22px; padding: 24px 28px; border: 1px solid #ddd6fe; border-radius: 18px; background: linear-gradient(120deg, #312e81, #6d28d9 62%, #a855f7); box-shadow: 0 16px 34px rgba(76, 29, 149, .16); }
        .admin-page-heading h1 { margin: 5px 0 7px; color: #fff; font-size: clamp(2rem, 4vw, 2.7rem); }
        .admin-page-heading p { margin: 0; color: #ede9fe; }
        .admin-eyebrow { color: #c4b5fd; font-size: .74rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        .admin-dashboard .admin-page-heading .button { flex: 0 0 auto; color: #4c1d95; background: #fff; }
        .admin-dashboard .admin-page-heading .button:hover { background: #ede9fe; }
        .admin-section { margin-top: 26px; }
        .admin-section > h2 { margin-bottom: 5px; color: #312e81; font-size: 1.55rem; }
        .admin-section > .muted { margin-top: 0; }
        .panel { padding: 21px; border: 1px solid #e7e5f4; border-radius: 14px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .055); }
        .table-wrap { overflow-x: auto; padding: 0; }
        .leads-table { width: 100%; border-collapse: collapse; table-layout: fixed; background: #fff; font-size: .87rem; line-height: 1.45; }
        .leads-table th, .leads-table td { padding: 12px 10px; border-bottom: 1px solid #edeaf6; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
        .leads-table th { color: #4c1d95; background: #f5f3ff; font-size: .73rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; }
        .leads-table th:nth-child(1) { width: 18%; }
        .leads-table th:nth-child(2) { width: 20%; }
        .leads-table th:nth-child(3) { width: 13%; }
        .leads-table th:nth-child(4) { width: 13%; }
        .leads-table th:nth-child(5) { width: 11%; }
        .leads-table th:nth-child(6) { width: 11%; }
        .leads-table th:nth-child(7) { width: 14%; }
        .leads-table tbody tr:last-child td { border-bottom: 0; }
        .leads-table tbody tr:hover { background: #faf9ff; }
        td strong { color: #312e81; }
        td a { color: #6d28d9; }
        td a:hover { text-decoration: underline; }
        .filters { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: 14px 0 16px; padding: 14px 16px; border: 1px solid #e7e5f4; border-radius: 12px; background: #fff; }
        .filters label { margin: 0; color: #4c1d95; font-size: .84rem; font-weight: 700; }
        .filters select { width: auto; min-width: 135px; padding: 8px 10px; font-size: .86rem; }
        .row-actions { display: flex; flex-direction: column; align-items: stretch; gap: 6px; min-width: 0; margin: 6px 0 0; }
        .row-actions select { width: 100%; min-width: 0; padding: 6px 8px; font-size: .82rem; border-radius: 8px; }
        .row-actions .button { width: 100%; padding: 6px 8px; font-size: .8rem; text-align: center; }
        .admin-dashboard input:focus,.admin-dashboard select:focus,.admin-dashboard textarea:focus { outline: 3px solid #ddd6fe; border-color: #8b5cf6; }
        .admin-dashboard .button { background: #6d28d9; }
        .admin-dashboard .button:hover { background: #5b21b6; }
        .admin-dashboard .button-danger { background: #dc2626; }
        .admin-dashboard .button-danger:hover { background: #b91c1c; }
        .badge { display: inline-block; min-width: 20px; padding: 1px 6px; border-radius: 999px; background: #ede9fe; color: #6d28d9; text-align: center; font-size: .8rem; }
        .notice, .error { margin: 16px 0; padding: 12px 16px; border-radius: 10px; font-weight: 600; }
        .notice { border: 1px solid #a7f3d0; background: #ecfdf5; color: #047857; }
        .error { border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; }
        .admin-new-lead-summary { display: flex; align-items: center; gap: 12px; margin: 18px 0; padding: 15px 18px; border: 1px solid #fbbf24; border-left: 5px solid #f59e0b; border-radius: 12px; color: #78350f; background: #fffbeb; box-shadow: 0 6px 18px rgba(217, 119, 6, .08); }
        .admin-new-lead-mark { display: grid; flex: 0 0 34px; width: 34px; height: 34px; place-items: center; border-radius: 50%; color: #fff; background: #f59e0b; font-weight: 800; }
        .admin-lead-live { display: grid; gap: 8px; margin: 18px 0; }
        .admin-lead-live[hidden] { display: none; }
        .admin-lead-live-item { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 14px 18px; border: 1px solid #5eead4; border-left: 5px solid #0d9488; border-radius: 11px; color: #134e4a; background: #ccfbf1; box-shadow: 0 6px 18px rgba(13, 148, 136, .1); }
        .admin-lead-live-item strong { color: #115e59; }
        .admin-lead-live-item a { flex: 0 0 auto; color: #115e59; font-weight: 800; text-decoration: underline; }
        .admin-dashboard .lead-row-new { background: #fffbeb; box-shadow: inset 4px 0 #f59e0b; }
        .admin-dashboard .lead-row-new:hover { background: #fef3c7; }
        .admin-new-badge { display: inline-block; margin-left: 7px; padding: 3px 8px; border-radius: 999px; color: #92400e; background: #fde68a; font-size: .69rem; font-weight: 900; letter-spacing: .06em; vertical-align: middle; }
        .lead-details { margin-top: 4px; color: #475569; font-size: .83rem; line-height: 1.45; overflow-wrap: anywhere; }
        .admin-contact-actions { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin: 4px 0; }
        .admin-contact-actions a { font-size: .8rem; font-weight: 700; }
        .admin-whatsapp-link { color: #15803d !important; }
        .admin-whatsapp-link:hover { color: #166534 !important; }
        .admin-call-link { padding: 1px 7px; border-radius: 999px; color: #1d4ed8 !important; background: #dbeafe; }
        .admin-email-link { font-size: .82rem; color: #0369a1 !important; overflow-wrap: anywhere; }
        .admin-email-link:hover { color: #075985 !important; }
        .temperature-badge { display: inline-block; margin-bottom: 2px; padding: 3px 9px; border-radius: 999px; font-size: .74rem; font-weight: 800; }
        .temperature-hot { color: #b91c1c; background: #fee2e2; }
        .temperature-warm { color: #92400e; background: #fef3c7; }
        .temperature-cold { color: #1d4ed8; background: #dbeafe; }
        .temperature-form { min-width: 0; }
        .temperature-form select { min-width: 0; padding: 6px 8px; }
        .temperature-form .button { padding: 6px 8px; font-size: .8rem; }
        .status-pill { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: .78rem; font-weight: 800; white-space: nowrap; }
        .status-new { color: #0369a1; background: #e0f2fe; }
        .status-contacted { color: #0f766e; background: #ccfbf1; }
        .status-qualified { color: #a16207; background: #fef3c7; }
        .status-converted { color: #047857; background: #d1fae5; }
        .status-lost { color: #b91c1c; background: #fee2e2; }
        .status-select { border-radius: 999px; font-weight: 700; }
        .status-select.status-new { color: #0369a1; background: #e0f2fe; }
        .status-select.status-contacted { color: #0f766e; background: #ccfbf1; }
        .status-select.status-qualified { color: #a16207; background: #fef3c7; }
        .status-select.status-converted { color: #047857; background: #d1fae5; }
        .status-select.status-lost { color: #b91c1c; background: #fee2e2; }
        .fu-summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin: 14px 0; padding: 13px 18px; border: 1px solid #fecaca; border-left: 5px solid #dc2626; border-radius: 12px; color: #7f1d1d; background: #fef2f2; }
        .fu-summary.is-today { border-color: #fcd34d; border-left-color: #d97706; color: #78350f; background: #fffbeb; }
        .fu-summary a { color: inherit; font-weight: 800; text-decoration: underline; }
        .fu-pill { display: inline-block; margin-bottom: 5px; padding: 3px 8px; border-radius: 999px; font-size: .72rem; font-weight: 800; line-height: 1.3; }
        .fu-overdue { color: #b91c1c; background: #fee2e2; }
        .fu-today { color: #92400e; background: #fef3c7; }
        .fu-upcoming, .fu-closed { color: #0369a1; background: #e0f2fe; }
        .fu-none { color: #64748b; background: #f1f5f9; }
        .actions-stack { display: flex; flex-direction: column; gap: 7px; }
        .lead-timeline-link { display: flex; align-items: center; justify-content: center; width: 100%; padding: 7px 8px; border: 1px solid #ddd6fe; border-radius: 8px; color: #5b21b6 !important; background: #f5f3ff; font-size: .77rem; font-weight: 700; line-height: 1.25; text-align: center; }
        .lead-timeline-link:hover { background: #ede9fe; text-decoration: none !important; }
        .actions-stack .button-danger { width: 100%; padding: 7px 10px; font-size: .8rem; }
        .assignee-name { display: block; font-size: .82rem; font-weight: 700; color: #312e81; }
        .created-meta { display: block; color: #64748b; font-size: .74rem; line-height: 1.35; }
        @media (max-width: 1120px) { .leads-table { table-layout: auto; min-width: 980px; } }
        @media (max-width: 600px) { .admin-main { width: calc(100% - 24px); } .admin-page-heading { align-items: flex-start; flex-direction: column; padding: 22px; } }
    </style>
</head>
<body class="admin-layout admin-dashboard">
<?php require __DIR__ . "/admin_nav.php"; ?>
<main class="wrap admin-main">
    <div class="admin-page-heading">
        <div>
            <div class="admin-eyebrow">Sales overview</div>
            <h1>Admin Dashboard</h1>
            <p>Review, assign, and update company leads.</p>
        </div>
        <a class="button" href="add_lead.php">+ Add Lead</a>
    </div>
    <?php if ($notice !== ""): ?><p class="notice"><?= admin_h($notice) ?></p><?php endif; ?>
    <?php if ($formError !== ""): ?><p class="error"><?= admin_h($formError) ?></p><?php endif; ?>
    <?php if ($newLeadCount > 0): ?>
        <div class="admin-new-lead-summary" role="status">
            <span class="admin-new-lead-mark">!</span>
            <div><strong>You have <?= $newLeadCount ?> new lead<?= $newLeadCount === 1 ? "" : "s" ?>.</strong> New leads are highlighted below.</div>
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
                <?php if ($overdueCount > 0): ?><a href="admin_dashboard.php?followup=overdue">View overdue</a><?php endif; ?>
                <?php if ($overdueCount > 0 && $dueTodayCount > 0): ?> · <?php endif; ?>
                <?php if ($dueTodayCount > 0): ?><a href="admin_dashboard.php?followup=today">View today</a><?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <div id="admin-lead-live" class="admin-lead-live" aria-live="polite" aria-relevant="additions" hidden></div>

    <section class="admin-section">
        <h2>All Leads</h2>
        <form class="filters" method="get">
            <label for="employee-filter">Employee</label>
            <select id="employee-filter" name="employee">
                <option value="0">All employees</option>
                <?php foreach ($employees as $employee): ?>
                    <option value="<?= (int) $employee["id"] ?>" <?= $employeeFilter === (int) $employee["id"] ? "selected" : "" ?>>
                        <?= admin_h($employee["name"]) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <label for="status-filter">Status</label>
            <select id="status-filter" name="status">
                <option value="">All statuses</option>
                <?php foreach ($statuses as $status): ?>
                    <option value="<?= admin_h($status) ?>" <?= $statusFilter === $status ? "selected" : "" ?>><?= admin_h($status) ?></option>
                <?php endforeach; ?>
            </select>
            <label for="temperature-filter">Temperature</label>
            <select id="temperature-filter" name="temperature">
                <option value="">All temperatures</option>
                <?php foreach ($temperatures as $temperature): ?>
                    <option value="<?= admin_h($temperature) ?>" <?= $temperatureFilter === $temperature ? "selected" : "" ?>><?= admin_h($temperature) ?></option>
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
            <a href="admin_dashboard.php">Clear</a>
        </form>
        <div class="panel table-wrap">
            <table class="leads-table">
                <thead><tr><th>Lead</th><th>Interest / Details</th><th>Follow-up / Created</th><th>Assignment</th><th>Temperature</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php if (!$leads): ?>
                    <tr><td colspan="7">No leads match these filters.</td></tr>
                <?php else: foreach ($leads as $lead): ?>
                    <?php
                    $phoneDigits = preg_replace('/\D+/', '', $lead["phone"]);
                    $whatsappDigits = $phoneDigits;
                    if (strlen($whatsappDigits) === 10) {
                        $whatsappDigits = "91" . $whatsappDigits;
                    } elseif (strlen($whatsappDigits) === 11 && str_starts_with($whatsappDigits, "0")) {
                        $whatsappDigits = "91" . substr($whatsappDigits, 1);
                    }
                    $whatsappMessage = "Hello " . $lead["name"] . ", this is " . $adminName . " from Speed Technolabs. I am following up on your interest in " . $lead["interest"] . ". Is now a good time to discuss how we can help?";
                    $emailSubject = "Following up on " . $lead["interest"] . " | Speed Technolabs";
                    $emailBody = "Hello " . $lead["name"] . ",\n\nThis is " . $adminName . " from Speed Technolabs. I am following up on your interest in " . $lead["interest"] . ". I would be happy to learn more about your requirements and discuss how we can help. Please let me know a convenient time for a quick conversation.\n\nRegards,\n" . $adminName . "\nSpeed Technolabs";
                    ?>
                    <tr class="<?= $lead["status"] === "New" ? "lead-row-new" : "" ?>">
                        <td>
                            <strong><?= admin_h($lead["name"]) ?></strong><?php if ($lead["status"] === "New"): ?> <span class="admin-new-badge">NEW</span><?php endif; ?><br>
                            <?php if ($lead["email"] !== ""): ?>
                                <a class="admin-email-link" href="https://mail.google.com/mail/u/0/?view=cm&amp;fs=1&amp;to=<?= rawurlencode($lead["email"]) ?>&amp;su=<?= rawurlencode($emailSubject) ?>&amp;body=<?= rawurlencode($emailBody) ?>" target="_blank" rel="noopener noreferrer" aria-label="Open a prefilled Gmail message to <?= admin_h($lead["name"]) ?>"><?= admin_h($lead["email"]) ?></a><br>
                            <?php endif; ?>
                            <?php if ($lead["phone"] !== "" && $phoneDigits !== ""): ?>
                                <div class="admin-contact-actions">
                                    <a class="admin-whatsapp-link" href="https://wa.me/<?= admin_h($whatsappDigits) ?>?text=<?= rawurlencode($whatsappMessage) ?>" target="_blank" rel="noopener noreferrer" aria-label="Open WhatsApp message for <?= admin_h($lead["name"]) ?>"><?= admin_h($lead["phone"]) ?></a>
                                    <a class="admin-call-link" href="tel:<?= admin_h($phoneDigits) ?>" aria-label="Call <?= admin_h($lead["name"]) ?>">Call</a>
                                </div>
                            <?php elseif ($lead["phone"] !== ""): ?><?= admin_h($lead["phone"]) ?><br><?php endif; ?>
                            <?= admin_h($lead["company"]) ?>
                        </td>
                        <td>
                            <strong><?= admin_h($lead["interest"]) ?></strong>
                            <div class="lead-details"><?= nl2br(admin_h($lead["details"])) ?></div>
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
                            <span class="fu-pill fu-<?= admin_h($fuState) ?>"><?= admin_h($fuText) ?></span>
                            <small class="created-meta">Created: <?= admin_h($lead["created_at"]) ?></small>
                        </td>
                        <td>
                            <span class="assignee-name"><?= $lead["employee_name"] === null ? "Unassigned" : admin_h($lead["employee_name"]) ?></span>
                            <form class="row-actions" method="post">
                                <input type="hidden" name="csrf_token" value="<?= admin_h($csrfToken) ?>">
                                <input type="hidden" name="action" value="reassign">
                                <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                                <select name="assigned_to" aria-label="Assign employee">
                                    <option value="">Unassigned</option>
                                    <?php foreach ($employees as $employee): ?>
                                        <option value="<?= (int) $employee["id"] ?>" <?= (int) $lead["assigned_to"] === (int) $employee["id"] ? "selected" : "" ?>>
                                            <?= admin_h($employee["name"]) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="button" type="submit">Assign</button>
                            </form>
                        </td>
                        <td>
                            <span class="temperature-badge temperature-<?= admin_h(strtolower($lead["temperature"])) ?>"><?= admin_h($lead["temperature"]) ?></span>
                            <form class="row-actions temperature-form" method="post">
                                <input type="hidden" name="csrf_token" value="<?= admin_h($csrfToken) ?>">
                                <input type="hidden" name="action" value="update_temperature">
                                <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                                <select name="temperature" aria-label="Update temperature for <?= admin_h($lead["name"]) ?>">
                                    <?php foreach ($temperatures as $temperature): ?>
                                        <option value="<?= admin_h($temperature) ?>" <?= $lead["temperature"] === $temperature ? "selected" : "" ?>><?= admin_h($temperature) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="button" type="submit">Save</button>
                            </form>
                        </td>
                        <td>
                            <form class="row-actions" method="post">
                                <input type="hidden" name="csrf_token" value="<?= admin_h($csrfToken) ?>">
                                <input type="hidden" name="action" value="update_status">
                                <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                                <select class="status-select status-<?= admin_h(strtolower($lead["status"])) ?>" name="status" aria-label="Update lead status for <?= admin_h($lead["name"]) ?>">
                                    <?php foreach ($statuses as $status): ?>
                                        <option value="<?= admin_h($status) ?>" <?= $lead["status"] === $status ? "selected" : "" ?>><?= admin_h($status) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="button" type="submit">Save</button>
                            </form>
                        </td>
                        <td>
                            <div class="actions-stack">
                                <a class="lead-timeline-link" href="lead_details.php?id=<?= (int) $lead["id"] ?>">Notes &amp; Follow-up (<?= (int) $lead["note_count"] ?>)</a>
                                <form method="post" onsubmit="return confirm('Permanently delete this lead?');">
                                    <input type="hidden" name="csrf_token" value="<?= admin_h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                                    <button class="button button-danger" type="submit">Delete</button>
                                </form>
                            </div>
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
    const liveBox = document.getElementById("admin-lead-live");

    async function checkForNewLeads() {
        try {
            const response = await fetch("admin_lead_notifications.php?after=" + encodeURIComponent(after), {
                headers: { "Accept": "application/json" },
                cache: "no-store"
            });
            if (response.status === 401 || response.status === 403) return;
            if (!response.ok) throw new Error("New lead check failed");
            const payload = await response.json();
            if (Array.isArray(payload.events) && payload.events.length > 0) {
                liveBox.hidden = false;
                for (const lead of payload.events) {
                    const item = document.createElement("div");
                    item.className = "admin-lead-live-item";
                    const message = document.createElement("div");
                    const title = document.createElement("strong");
                    title.textContent = "New lead received: " + lead.name;
                    message.appendChild(title);
                    if (lead.interest) {
                        const detail = document.createElement("span");
                        detail.textContent = " · " + lead.interest;
                        message.appendChild(detail);
                    }
                    const refresh = document.createElement("a");
                    refresh.href = "admin_dashboard.php";
                    refresh.textContent = "View lead";
                    item.append(message, refresh);
                    liveBox.prepend(item);
                }
            }
            if (Number.isInteger(payload.cursor)) after = Math.max(after, payload.cursor);
        } catch (error) {
            // Keep polling so a brief connection issue does not hide a later lead.
        }
        window.setTimeout(checkForNewLeads, 12000);
    }

    checkForNewLeads();
})();
</script>
</body>
</html>
