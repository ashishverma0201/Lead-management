<?php
require_once __DIR__ . "/admin_auth.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/lead_mailer.php";
require_once __DIR__ . "/lead_automation.php";

$conn = db_connect();
$adminId = (int) $_SESSION["user_id"];
$adminNameStatement = $conn->prepare("SELECT name FROM signup WHERE id = ? AND role = 'admin'");
$adminNameStatement->bind_param("i", $adminId);
$adminNameStatement->execute();
$adminName = (string) ($adminNameStatement->get_result()->fetch_assoc()["name"] ?? "Speed Technolabs Team");
$adminNameStatement->close();

function automation_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}

$csrfToken = csrf_get_token("admin_automation_csrf");
$formError = "";
$notice = "";
if (isset($_SESSION["lead_automation_notice"]) && is_string($_SESSION["lead_automation_notice"])) {
    $notice = $_SESSION["lead_automation_notice"];
    unset($_SESSION["lead_automation_notice"]);
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_require_same_origin();
    if (!csrf_verify_token($_POST["csrf_token"] ?? null, "admin_automation_csrf")) {
        $formError = "Your session token expired. Refresh the page and try again.";
    } else {
        $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";
        try {
            if ($action === "run_queue") {
                $result = lead_automation_run_queue($conn, $adminId, $adminName);
                if (!$result["automation_enabled"]) {
                    $notice = "Automation is off. {$result["remaining_count"]} leads remain queued.";
                } else {
                    $notice = "Queue run complete: {$result["assigned_count"]} assigned, " .
                        "{$result["duplicate_count"]} possible duplicates flagged, " .
                        "{$result["remaining_count"]} still waiting.";
                }
                if ($result["assigned_count"] === 0 && $result["remaining_count"] > 0) {
                    $notice .= $result["automation_enabled"]
                        ? " No available employee currently has capacity."
                        : "";
                }
            } elseif ($action === "save_settings") {
                $maxActiveLeads = filter_var(
                    $_POST["max_active_leads"] ?? null,
                    FILTER_VALIDATE_INT,
                    ["options" => ["min_range" => 1, "max_range" => 20]]
                );
                $duplicateCheckEnabled = isset($_POST["duplicate_check_enabled"]) ? 1 : 0;
                if ($maxActiveLeads === false) {
                    throw new InvalidArgumentException("The active-lead limit must be between 1 and 20.");
                }

                $statement = $conn->prepare(
                    "UPDATE lead_automation_settings
                     SET max_active_leads = ?, duplicate_check_enabled = ?
                     WHERE id = 1"
                );
                $statement->bind_param("ii", $maxActiveLeads, $duplicateCheckEnabled);
                $statement->execute();
                $statement->close();
                $notice = "Automation settings saved.";
                $queueResult = lead_automation_process_queue_if_enabled($conn, $adminId, $adminName);
                if ($queueResult !== null && $queueResult["assigned_count"] > 0) {
                    $notice .= " {$queueResult["assigned_count"]} waiting lead(s) assigned.";
                }
            } elseif ($action === "toggle_agent") {
                $employeeId = filter_var(
                    $_POST["employee_id"] ?? null,
                    FILTER_VALIDATE_INT,
                    ["options" => ["min_range" => 1]]
                );
                if ($employeeId === false) {
                    throw new InvalidArgumentException("Select a valid employee.");
                }

                $statement = $conn->prepare(
                    "SELECT COALESCE(a.is_available, 1) AS is_available
                     FROM signup s
                     LEFT JOIN lead_automation_agent_status a ON a.employee_id = s.id
                     WHERE s.id = ? AND s.role = 'user' AND s.is_verified = 1"
                );
                $statement->bind_param("i", $employeeId);
                $statement->execute();
                $employee = $statement->get_result()->fetch_assoc();
                $statement->close();
                if (!$employee) {
                    throw new InvalidArgumentException("That employee is not active and verified.");
                }

                $newAvailability = (int) $employee["is_available"] === 1 ? 0 : 1;
                $statement = $conn->prepare(
                    "INSERT INTO lead_automation_agent_status (employee_id, is_available)
                     VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE is_available = VALUES(is_available)"
                );
                $statement->bind_param("ii", $employeeId, $newAvailability);
                $statement->execute();
                $statement->close();
                $notice = $newAvailability === 1
                    ? "Employee marked available."
                    : "Employee marked unavailable.";
                if ($newAvailability === 1) {
                    $queueResult = lead_automation_process_queue_if_enabled($conn, $adminId, $adminName);
                    if ($queueResult !== null && $queueResult["assigned_count"] > 0) {
                        $notice .= " {$queueResult["assigned_count"]} waiting lead(s) assigned.";
                    }
                }
            } elseif ($action === "toggle_automation") {
                $conn->begin_transaction();
                try {
                    $controlResult = $conn->query(
                        "SELECT is_enabled FROM lead_automation_control WHERE id = 1 FOR UPDATE"
                    );
                    $control = $controlResult->fetch_assoc();
                    $controlResult->free();
                    if (!$control) {
                        throw new RuntimeException("Lead automation control is missing.");
                    }

                    $newEnabled = (int) $control["is_enabled"] === 1 ? 0 : 1;
                    $statement = $conn->prepare(
                        "UPDATE lead_automation_control SET is_enabled = ? WHERE id = 1"
                    );
                    $statement->bind_param("i", $newEnabled);
                    $statement->execute();
                    $statement->close();
                    $conn->commit();
                } catch (Throwable $error) {
                    $conn->rollback();
                    throw $error;
                }

                if ($newEnabled === 1) {
                    $queueResult = lead_automation_run_queue($conn, $adminId, $adminName);
                    $notice = "Automation enabled. {$queueResult["assigned_count"]} waiting lead(s) assigned; " .
                        "{$queueResult["remaining_count"]} remain queued.";
                } else {
                    $notice = "Automation turned off. New leads will remain queued until it is enabled again.";
                }
            } else {
                throw new InvalidArgumentException("Choose a valid automation action.");
            }

            $_SESSION["lead_automation_notice"] = $notice;
            header("Location: admin_automation.php");
            exit();
        } catch (InvalidArgumentException $error) {
            $formError = $error->getMessage();
        } catch (Throwable $error) {
            error_log("Lead automation admin action failed: " . $error->getMessage());
            $formError = "The automation action could not be completed. Check the server log and migration setup.";
        }
    }
}

try {
    $settings = lead_automation_settings($conn);
    $automationEnabled = lead_automation_is_enabled($conn);
    $agents = lead_automation_agents($conn);
    $loads = lead_automation_active_loads($conn);

    $queueCount = (int) $conn->query(
        "SELECT COUNT(*)
         FROM leads
         WHERE assigned_to IS NULL
           AND source IN ('Website', 'Ads')
           AND status NOT IN ('Converted', 'Lost')"
    )->fetch_row()[0];

    $queueResult = $conn->query(
        "SELECT id, name, interest, source, status, created_at
         FROM leads
         WHERE assigned_to IS NULL
           AND source IN ('Website', 'Ads')
           AND status NOT IN ('Converted', 'Lost')
         ORDER BY created_at ASC, id ASC
         LIMIT 100"
    );
    $queuedLeads = $queueResult->fetch_all(MYSQLI_ASSOC);
    $queueResult->free();

    $activityResult = $conn->query(
        "SELECT a.id, a.lead_id, a.event_type, a.detail, a.created_at,
                a.actor_id, s.name AS actor_name, l.interest
         FROM lead_automation_logs a
         LEFT JOIN signup s ON s.id = a.actor_id
         LEFT JOIN leads l ON l.id = a.lead_id
         ORDER BY a.id DESC
         LIMIT 20"
    );
    $recentActivity = $activityResult->fetch_all(MYSQLI_ASSOC);
    $activityResult->free();
} catch (Throwable $error) {
    error_log("Lead automation page data load failed: " . $error->getMessage());
    http_response_code(500);
    $formError = "Lead automation is unavailable. Confirm that lead_automation_migration.sql and its prerequisite migrations have been applied.";
    $settings = ["max_active_leads" => 4, "duplicate_check_enabled" => true];
    $automationEnabled = false;
    $agents = [];
    $loads = [];
    $queueCount = 0;
    $queuedLeads = [];
    $recentActivity = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lead Automation | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261230">
    <style>
        .admin-dashboard { background: #f5f3ff; }
        .automation-main { width: calc(100% - 36px); max-width: 1480px; padding: 28px 0 56px; }
        .admin-page-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 20px; margin-bottom: 22px; padding: 24px 28px; border: 1px solid #ddd6fe; border-radius: 18px; background: linear-gradient(120deg, #312e81, #6d28d9 62%, #a855f7); box-shadow: 0 16px 34px rgba(76, 29, 149, .16); }
        .admin-page-heading h1 { margin: 5px 0 7px; color: #fff; font-size: clamp(2rem, 4vw, 2.7rem); }
        .admin-page-heading p { margin: 0; color: #ede9fe; }
        .admin-eyebrow { color: #c4b5fd; font-size: .74rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        .automation-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; margin: 20px 0; }
        .automation-card { min-width: 0; padding: 22px; border: 1px solid #e2e8f0; border-radius: 16px; background: #fff; box-shadow: 0 8px 24px rgba(15, 23, 42, .05); }
        .automation-card h2 { margin: 0 0 8px; color: #0f172a; font-size: 19px; }
        .automation-muted { margin: 0; color: #64748b; font-size: 14px; line-height: 1.55; }
        .automation-settings-form { display: flex; flex-wrap: wrap; align-items: end; gap: 14px; margin-top: 20px; }
        .automation-field { display: grid; gap: 7px; color: #334155; font-size: 13px; font-weight: 700; }
        .automation-field input[type="number"] { width: 110px; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 9px; font: inherit; }
        .automation-check { display: flex; align-items: center; gap: 8px; min-height: 40px; color: #334155; font-size: 13px; font-weight: 600; }
        .automation-check input[type="checkbox"] { width: auto; margin: 0; accent-color: #6d28d9; }
        .automation-button { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 9px 15px; border: 0; border-radius: 9px; background: #0f766e; color: #fff; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
        .automation-button:hover { background: #115e59; }
        .automation-button.secondary { background: #e2e8f0; color: #1e293b; }
        .automation-button.secondary:hover { background: #cbd5e1; }
        .automation-run { display: flex; align-items: center; justify-content: space-between; gap: 18px; margin: 20px 0; padding: 22px; border-radius: 16px; background: #ecfeff; border: 1px solid #a5f3fc; }
        .automation-run h2 { margin: 0 0 5px; font-size: 19px; color: #164e63; }
        .automation-toggle { display: flex; align-items: center; justify-content: space-between; gap: 18px; margin: 20px 0; padding: 22px; border: 1px solid #ddd6fe; border-radius: 16px; background: linear-gradient(120deg, #fff, #f5f3ff); }
        .automation-toggle h2 { margin: 0 0 5px; color: #312e81; font-size: 19px; }
        .automation-toggle-state { display: inline-flex; align-items: center; gap: 7px; margin-bottom: 8px; padding: 4px 9px; border-radius: 999px; font-size: 11px; font-weight: 800; text-transform: uppercase; }
        .automation-toggle-state.is-on { color: #166534; background: #dcfce7; }
        .automation-toggle-state.is-off { color: #991b1b; background: #fee2e2; }
        .automation-button.danger { background: #b91c1c; }
        .automation-button.danger:hover { background: #991b1b; }
        .automation-button:disabled { opacity: .55; cursor: not-allowed; }
        .automation-table-wrap { overflow-x: auto; margin-top: 16px; }
        .automation-table { width: 100%; border-collapse: collapse; text-align: left; }
        .automation-table th, .automation-table td { padding: 12px 10px; border-bottom: 1px solid #e2e8f0; vertical-align: middle; }
        .automation-table th { color: #64748b; font-size: 11px; letter-spacing: .06em; text-transform: uppercase; }
        .automation-table td { color: #334155; font-size: 13px; }
        .automation-table td strong { color: #0f172a; }
        .automation-badge { display: inline-block; padding: 4px 8px; border-radius: 999px; background: #f1f5f9; color: #475569; font-size: 11px; font-weight: 800; }
        .automation-badge.available { background: #dcfce7; color: #166534; }
        .automation-badge.unavailable { background: #fee2e2; color: #991b1b; }
        .automation-empty { padding: 22px 10px !important; color: #64748b !important; text-align: center; }
        .automation-notice { margin: 16px 0; padding: 12px 15px; border-radius: 10px; background: #ecfdf5; color: #166534; }
        .automation-error { margin: 16px 0; padding: 12px 15px; border-radius: 10px; background: #fef2f2; color: #991b1b; }
        .automation-form-inline { display: inline; }
        @media (max-width: 820px) { .automation-grid { grid-template-columns: 1fr; } .automation-run, .automation-toggle { align-items: flex-start; flex-direction: column; } }
        @media (max-width: 600px) { .automation-main { width: calc(100% - 24px); } .admin-page-heading { align-items: flex-start; flex-direction: column; padding: 22px; } .automation-card { padding: 17px; } }
    </style>
</head>
<body class="admin-layout admin-dashboard">
<?php require __DIR__ . "/admin_nav.php"; ?>
<main class="wrap admin-main automation-main">
    <div class="admin-page-heading">
        <div>
            <div class="admin-eyebrow">Admin tools</div>
            <h1>Lead Automation</h1>
            <p>Manage employee capacity and assign eligible website inquiries from a controlled queue.</p>
        </div>
    </div>

    <?php if ($notice !== ""): ?><p class="automation-notice" role="status"><?= automation_h($notice) ?></p><?php endif; ?>
    <?php if ($formError !== ""): ?><p class="automation-error" role="alert"><?= automation_h($formError) ?></p><?php endif; ?>

    <section class="automation-toggle">
        <div>
            <span class="automation-toggle-state <?= $automationEnabled ? "is-on" : "is-off" ?>"><?= $automationEnabled ? "Automation On" : "Automation Off" ?></span>
            <h2><?= $automationEnabled ? "Automatic assignment is active" : "Automatic assignment is paused" ?></h2>
            <p class="automation-muted">New Website/Ads leads go to the available employee with the fewest active leads. When everyone is at capacity, inquiries wait in order and the oldest is assigned as soon as a slot opens.</p>
        </div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= automation_h($csrfToken) ?>">
            <input type="hidden" name="action" value="toggle_automation">
            <button class="automation-button <?= $automationEnabled ? "danger" : "" ?>" type="submit"><?= $automationEnabled ? "Turn Automation Off" : "Turn Automation On" ?></button>
        </form>
    </section>

    <div class="automation-grid">
        <section class="automation-card">
            <h2>Assignment settings</h2>
            <p class="automation-muted">Each employee can hold up to this many active leads. Converted and Lost leads do not count toward capacity.</p>
            <form class="automation-settings-form" method="post">
                <input type="hidden" name="csrf_token" value="<?= automation_h($csrfToken) ?>">
                <input type="hidden" name="action" value="save_settings">
                <label class="automation-field" for="max-active-leads">
                    Max active leads per employee
                    <input id="max-active-leads" name="max_active_leads" type="number" min="1" max="20" required value="<?= (int) $settings["max_active_leads"] ?>">
                </label>
                <label class="automation-check">
                    <input type="checkbox" name="duplicate_check_enabled" value="1" <?= $settings["duplicate_check_enabled"] ? "checked" : "" ?>>
                    Flag similar inquiry interests
                </label>
                <button class="automation-button" type="submit">Save Settings</button>
            </form>
        </section>

        <section class="automation-card">
            <h2>Employee availability</h2>
            <p class="automation-muted">Only verified employees marked available can receive leads from this queue.</p>
            <div class="automation-table-wrap">
                <table class="automation-table">
                    <thead><tr><th>Employee</th><th>Active / Limit</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$agents): ?>
                        <tr><td class="automation-empty" colspan="4">No verified employees are available.</td></tr>
                    <?php else: foreach ($agents as $agent): ?>
                        <?php $load = $loads[$agent["id"]] ?? 0; ?>
                        <tr>
                            <td><strong><?= automation_h((string) $agent["name"]) ?></strong></td>
                            <td><?= (int) $load ?> / <?= (int) $settings["max_active_leads"] ?></td>
                            <td><span class="automation-badge <?= $agent["is_available"] ? "available" : "unavailable" ?>"><?= $agent["is_available"] ? "Available" : "Unavailable" ?></span></td>
                            <td>
                                <form class="automation-form-inline" method="post">
                                    <input type="hidden" name="csrf_token" value="<?= automation_h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="toggle_agent">
                                    <input type="hidden" name="employee_id" value="<?= (int) $agent["id"] ?>">
                                    <button class="automation-button secondary" type="submit"><?= $agent["is_available"] ? "Set unavailable" : "Set available" ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="automation-run">
        <div>
            <h2>Waiting queue</h2>
            <p class="automation-muted"><?= (int) $queueCount ?> unassigned active Website/Ads lead<?= $queueCount === 1 ? "" : "s" ?> waiting for capacity. Automatic assignment resumes when an employee has room.</p>
        </div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= automation_h($csrfToken) ?>">
            <input type="hidden" name="action" value="run_queue">
            <button class="automation-button" type="submit" <?= $automationEnabled ? "" : "disabled" ?>>Run Assignment Queue</button>
        </form>
    </section>

    <div class="automation-grid">
        <section class="automation-card">
            <h2>Queued leads</h2>
            <p class="automation-muted">The queue includes active Website and Ads leads that are not currently assigned.</p>
            <div class="automation-table-wrap">
                <table class="automation-table">
                    <thead><tr><th>Inquiry</th><th>Source</th><th>Status</th><th>Received</th></tr></thead>
                    <tbody>
                    <?php if (!$queuedLeads): ?>
                        <tr><td class="automation-empty" colspan="4">No leads are waiting for assignment.</td></tr>
                    <?php else: foreach ($queuedLeads as $lead): ?>
                        <tr>
                            <td><strong><?= automation_h((string) $lead["interest"]) ?></strong><br><?= automation_h((string) $lead["name"]) ?> · #<?= (int) $lead["id"] ?></td>
                            <td><?= automation_h((string) $lead["source"]) ?></td>
                            <td><span class="automation-badge"><?= automation_h((string) $lead["status"]) ?></span></td>
                            <td><?= automation_h((string) $lead["created_at"]) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="automation-card">
            <h2>Recent automation activity</h2>
            <p class="automation-muted">Assignment actions and possible duplicate flags from the latest queue runs.</p>
            <div class="automation-table-wrap">
                <table class="automation-table">
                    <thead><tr><th>Event</th><th>Lead</th><th>Details</th><th>When</th></tr></thead>
                    <tbody>
                    <?php if (!$recentActivity): ?>
                        <tr><td class="automation-empty" colspan="4">No automation activity yet.</td></tr>
                    <?php else: foreach ($recentActivity as $activity): ?>
                        <tr>
                            <td><span class="automation-badge"><?= automation_h(ucwords(str_replace("_", " ", (string) $activity["event_type"]))) ?></span><br><span class="automation-muted">by <?= automation_h((string) ($activity["actor_name"] ?? "System")) ?></span></td>
                            <td><?= $activity["lead_id"] !== null ? "#" . (int) $activity["lead_id"] . " · " . automation_h((string) ($activity["interest"] ?? "Deleted lead")) : "Deleted lead" ?></td>
                            <td><?= automation_h((string) $activity["detail"]) ?></td>
                            <td><?= automation_h((string) $activity["created_at"]) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</main>
</body>
</html>
