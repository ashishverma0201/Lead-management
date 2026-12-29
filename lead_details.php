<?php
require_once __DIR__ . "/auth_check.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";
require_once __DIR__ . "/audit_log.php";

$role = $_SESSION["role"] ?? "";
if (!in_array($role, ["admin", "user"], true)) {
    header("Location: login.html");
    exit();
}
if ($role === "admin") {
    require_once __DIR__ . "/admin_auth.php";
}

$leadId = filter_var($_GET["id"] ?? $_POST["lead_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
if ($leadId === false || $leadId === null) {
    header("Location: " . ($role === "admin" ? "admin_dashboard.php" : "employee_dashboard.php"));
    exit();
}

$conn = db_connect();
$userId = (int) $_SESSION["user_id"];
$isAdmin = $role === "admin";
$csrfToken = csrf_get_token();
$noteTypes = ["Note", "Call", "Email", "WhatsApp", "Meeting"];
$formError = "";

// Fetch current user name (for WhatsApp/Gmail links and session sanity).
$meStmt = $conn->prepare("SELECT name FROM signup WHERE id = ? AND role = ? AND is_verified = 1");
$meStmt->bind_param("is", $userId, $role);
$meStmt->execute();
$me = $meStmt->get_result()->fetch_assoc();
$meStmt->close();
if (!$me) {
    $conn->close();
    $_SESSION = [];
    auth_clear_session_cookie();
    session_destroy();
    header("Location: login.html?error=expired");
    exit();
}
$currentUserName = $me["name"];

// Load the lead and enforce employee ownership.
if ($isAdmin) {
    $leadStmt = $conn->prepare(
        "SELECT l.id, l.name, l.email, l.phone, l.company, l.interest, l.details,
                l.source, l.temperature, l.status, l.follow_up_at, l.assigned_to, l.created_at,
                s.name AS employee_name
         FROM leads l
         LEFT JOIN signup s ON s.id = l.assigned_to
         WHERE l.id = ?"
    );
    $leadStmt->bind_param("i", $leadId);
} else {
    $leadStmt = $conn->prepare(
        "SELECT l.id, l.name, l.email, l.phone, l.company, l.interest, l.details,
                l.source, l.temperature, l.status, l.follow_up_at, l.assigned_to, l.created_at,
                s.name AS employee_name
         FROM leads l
         LEFT JOIN signup s ON s.id = l.assigned_to
         WHERE l.id = ? AND l.assigned_to = ?"
    );
    $leadStmt->bind_param("ii", $leadId, $userId);
}
$leadStmt->execute();
$lead = $leadStmt->get_result()->fetch_assoc();
$leadStmt->close();

if (!$lead) {
    $conn->close();
    http_response_code(404);
    exit("Lead not found or not assigned to your account.");
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_require_same_origin();
    $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";
    if (!csrf_verify_token($_POST["csrf_token"] ?? null)) {
        $formError = "Your session token expired. Refresh the page and try again.";
    } elseif ($action === "add_note") {
        $noteType = isset($_POST["note_type"]) && is_string($_POST["note_type"]) ? $_POST["note_type"] : "Note";
        $body = isset($_POST["body"]) && is_string($_POST["body"]) ? trim($_POST["body"]) : "";
        if (!in_array($noteType, $noteTypes, true)) {
            $formError = "Select a valid note type.";
        } elseif ($body === "" || mb_strlen($body, "UTF-8") > 2000) {
            $formError = "Enter a note between 1 and 2,000 characters.";
        } else {
            $ins = $conn->prepare(
                "INSERT INTO lead_notes (lead_id, author_id, note_type, body) VALUES (?, ?, ?, ?)"
            );
            $ins->bind_param("iiss", $leadId, $userId, $noteType, $body);
            $ins->execute();
            $ins->close();
            audit_log($conn, "note_added", "lead", $leadId, $lead["name"], null, $noteType, mb_substr($body, 0, 180, "UTF-8"));
            $conn->close();
            header("Location: lead_details.php?id=" . $leadId . "&notice=note_added");
            exit();
        }
    } elseif ($action === "delete_note") {
        $noteId = filter_var($_POST["note_id"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        if ($noteId === false || $noteId === null) {
            $formError = "Select a valid note.";
        } else {
            if ($isAdmin) {
                $del = $conn->prepare("DELETE FROM lead_notes WHERE id = ? AND lead_id = ?");
                $del->bind_param("ii", $noteId, $leadId);
            } else {
                $del = $conn->prepare("DELETE FROM lead_notes WHERE id = ? AND lead_id = ? AND author_id = ?");
                $del->bind_param("iii", $noteId, $leadId, $userId);
            }
            $del->execute();
            $deleted = $del->affected_rows === 1;
            $del->close();
            if ($deleted) {
                audit_log($conn, "note_deleted", "lead", $leadId, $lead["name"], "Note #" . $noteId, "Deleted");
                $conn->close();
                header("Location: lead_details.php?id=" . $leadId . "&notice=note_deleted");
                exit();
            }
            $formError = "You can only delete your own notes.";
        }
    } elseif ($action === "set_follow_up") {
        $rawFollowUp = isset($_POST["follow_up_at"]) && is_string($_POST["follow_up_at"]) ? trim($_POST["follow_up_at"]) : "";
        if ($rawFollowUp === "") {
            $formError = "Choose a follow-up date and time, or click Clear Reminder.";
        } else {
            $parsed = DateTime::createFromFormat("Y-m-d\TH:i", $rawFollowUp);
            if ($parsed === false || $parsed->format("Y-m-d\TH:i") !== $rawFollowUp) {
                $formError = "Enter a valid follow-up date and time.";
            } else {
                $sqlValue = $parsed->format("Y-m-d H:i:00");
                $logBody = "Scheduled follow-up reminder for " . $parsed->format("d M Y, h:i A") . ".";
                $conn->begin_transaction();
                try {
                    $upd = $conn->prepare("UPDATE leads SET follow_up_at = ? WHERE id = ?");
                    $upd->bind_param("si", $sqlValue, $leadId);
                    $upd->execute();
                    $upd->close();

                    $logType = "Follow-up";
                    $log = $conn->prepare("INSERT INTO lead_notes (lead_id, author_id, note_type, body) VALUES (?, ?, ?, ?)");
                    $log->bind_param("iiss", $leadId, $userId, $logType, $logBody);
                    $log->execute();
                    $log->close();
                    $conn->commit();
                    audit_log(
                        $conn,
                        "follow_up_set",
                        "lead",
                        $leadId,
                        $lead["name"],
                        $lead["follow_up_at"],
                        $parsed->format("d M Y, h:i A")
                    );
                    $conn->close();
                    header("Location: lead_details.php?id=" . $leadId . "&notice=reminder_saved");
                    exit();
                } catch (mysqli_sql_exception $error) {
                    $conn->rollback();
                    error_log("Follow-up save failed: " . $error->getMessage());
                    $formError = "Could not save the follow-up reminder.";
                }
            }
        }
    } elseif ($action === "clear_follow_up") {
        $conn->begin_transaction();
        try {
            $upd = $conn->prepare("UPDATE leads SET follow_up_at = NULL WHERE id = ?");
            $upd->bind_param("i", $leadId);
            $upd->execute();
            $upd->close();

            $logType = "Follow-up";
            $logBody = "Cleared the follow-up reminder.";
            $log = $conn->prepare("INSERT INTO lead_notes (lead_id, author_id, note_type, body) VALUES (?, ?, ?, ?)");
            $log->bind_param("iiss", $leadId, $userId, $logType, $logBody);
            $log->execute();
            $log->close();
            $conn->commit();
            audit_log($conn, "follow_up_cleared", "lead", $leadId, $lead["name"], $lead["follow_up_at"], "Cleared");
            $conn->close();
            header("Location: lead_details.php?id=" . $leadId . "&notice=reminder_cleared");
            exit();
        } catch (mysqli_sql_exception $error) {
            $conn->rollback();
            error_log("Follow-up clear failed: " . $error->getMessage());
            $formError = "Could not clear the follow-up reminder.";
        }
    } else {
        $formError = "Unknown action.";
    }
}

// Evaluate follow-up status using MySQL's clock so timezone stays consistent with DB.
$followUpMeta = ["state" => "none", "label" => "Not scheduled", "formatted" => "", "input" => ""];
if ($lead["follow_up_at"] !== null) {
    $clockStmt = $conn->prepare(
        "SELECT
            CASE
                WHEN follow_up_at < NOW() THEN 'overdue'
                WHEN DATE(follow_up_at) = CURDATE() THEN 'today'
                ELSE 'upcoming'
            END AS state,
            DATE_FORMAT(follow_up_at, '%Y-%m-%dT%H:%i') AS input_val,
            DATE_FORMAT(follow_up_at, '%d %b %Y, %h:%i %p') AS formatted_val
         FROM leads
         WHERE id = ?"
    );
    $clockStmt->bind_param("i", $leadId);
    $clockStmt->execute();
    $clockRow = $clockStmt->get_result()->fetch_assoc();
    $clockStmt->close();
    if ($clockRow) {
        $isClosed = in_array($lead["status"], ["Converted", "Lost"], true);
        $state = $isClosed ? "upcoming" : $clockRow["state"];
        $labels = [
            "overdue" => "Overdue",
            "today" => "Due Today",
            "upcoming" => $isClosed ? "Closed" : "Upcoming",
        ];
        $followUpMeta = [
            "state" => $state,
            "label" => $labels[$state] ?? "Scheduled",
            "formatted" => $clockRow["formatted_val"] ?? "",
            "input" => $clockRow["input_val"] ?? "",
        ];
    }
}

$notesStmt = $conn->prepare(
    "SELECT n.id, n.author_id, n.note_type, n.body, n.created_at, s.name AS author_name, s.role AS author_role
     FROM lead_notes n
     LEFT JOIN signup s ON s.id = n.author_id
     WHERE n.lead_id = ?
     ORDER BY n.created_at DESC, n.id DESC"
);
$notesStmt->bind_param("i", $leadId);
$notesStmt->execute();
$notes = $notesStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$notesStmt->close();

$chatUnreadCount = 0;
if (!$isAdmin) {
    $unreadStmt = $conn->prepare("SELECT COUNT(*) FROM chat_messages WHERE recipient_id = ? AND read_at IS NULL");
    $unreadStmt->bind_param("i", $userId);
    $unreadStmt->execute();
    $chatUnreadCount = (int) $unreadStmt->get_result()->fetch_row()[0];
    $unreadStmt->close();
}

$notices = [
    "note_added" => "Note added to timeline.",
    "note_deleted" => "Note removed.",
    "reminder_saved" => "Follow-up reminder saved.",
    "reminder_cleared" => "Follow-up reminder cleared.",
];
$notice = $notices[$_GET["notice"] ?? ""] ?? "";

$phoneDigits = preg_replace('/\D+/', '', $lead["phone"]);
$whatsappDigits = $phoneDigits;
if (strlen($whatsappDigits) === 10) {
    $whatsappDigits = "91" . $whatsappDigits;
} elseif (strlen($whatsappDigits) === 11 && str_starts_with($whatsappDigits, "0")) {
    $whatsappDigits = "91" . substr($whatsappDigits, 1);
}
$whatsappMessage = "Hello " . $lead["name"] . ", this is " . $currentUserName . " from Speed Technolabs. I am following up on your interest in " . $lead["interest"] . ". Is now a good time to discuss how we can help?";
$emailSubject = "Following up on " . $lead["interest"] . " | Speed Technolabs";
$emailBody = "Hello " . $lead["name"] . ",\n\nThis is " . $currentUserName . " from Speed Technolabs. I am following up on your interest in " . $lead["interest"] . ". I would be happy to learn more about your requirements and discuss how we can help. Please let me know a convenient time for a quick conversation.\n\nRegards,\n" . $currentUserName . "\nSpeed Technolabs";

function ld_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= ld_h($lead["name"]) ?> · Notes &amp; Follow-up | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261229">
    <style>
        body.ld-page {
            --ld-bg: <?= $isAdmin ? "#f5f3ff" : "#f0fdfa" ?>;
            --ld-primary: <?= $isAdmin ? "#6d28d9" : "#0f766e" ?>;
            --ld-primary-dark: <?= $isAdmin ? "#5b21b6" : "#115e59" ?>;
            --ld-grad: <?= $isAdmin ? "linear-gradient(120deg, #312e81, #6d28d9 62%, #a855f7)" : "linear-gradient(115deg, #0f766e, #0e7490 62%, #2563eb)" ?>;
            --ld-ink: <?= $isAdmin ? "#312e81" : "#134e4a" ?>;
            --ld-border: <?= $isAdmin ? "#e4dff5" : "#cfe9ea" ?>;
            --ld-soft: <?= $isAdmin ? "#ede9fe" : "#ccfbf1" ?>;
            --ld-focus: <?= $isAdmin ? "#ddd6fe" : "#99f6e4" ?>;
            background: var(--ld-bg);
            min-height: 100vh;
        }
        .ld-main { padding: 30px 0 64px; }
        .ld-hero {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 18px;
            flex-wrap: wrap;
            margin-bottom: 22px;
            padding: 24px 28px;
            border-radius: 18px;
            color: #fff;
            background: var(--ld-grad);
            box-shadow: 0 14px 32px rgba(15, 23, 42, .14);
        }
        .ld-hero h1 { margin: 4px 0 6px; color: #fff; font-size: clamp(1.75rem, 3.6vw, 2.35rem); }
        .ld-hero p { margin: 0; color: rgba(255, 255, 255, .88); }
        .ld-eyebrow { font-size: .73rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; opacity: .82; }
        .ld-hero .button { background: #fff; color: var(--ld-ink); }
        .ld-hero .button:hover { background: var(--ld-soft); }
        .notice, .error { margin: 0 0 18px; padding: 12px 16px; border-radius: 10px; font-weight: 600; }
        .notice { border: 1px solid #a7f3d0; background: #ecfdf5; color: #047857; }
        .error { border: 1px solid #fecaca; background: #fef2f2; color: #b91c1c; }
        .ld-grid { display: grid; grid-template-columns: minmax(290px, .82fr) minmax(0, 1.18fr); gap: 20px; align-items: start; }
        .ld-stack { display: grid; gap: 20px; }
        .ld-card {
            padding: 22px;
            border: 1px solid var(--ld-border);
            border-radius: 16px;
            background: #fff;
            box-shadow: 0 8px 22px rgba(15, 23, 42, .055);
        }
        .ld-card h2 { margin: 0 0 14px; color: var(--ld-ink); font-size: 1.2rem; }
        .ld-meta-grid { display: grid; gap: 11px; font-size: .93rem; }
        .ld-meta-label { display: block; color: #64748b; font-size: .76rem; font-weight: 800; text-transform: uppercase; letter-spacing: .05em; }
        .ld-meta-value { color: #1e293b; font-weight: 600; overflow-wrap: anywhere; }
        .ld-detail-box { margin-top: 14px; padding: 12px 14px; border-radius: 10px; background: #f8fafc; border: 1px solid #e2e8f0; color: #334155; font-size: .92rem; white-space: pre-wrap; overflow-wrap: anywhere; }
        .ld-contact-links { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
        .ld-chip-link { padding: 6px 12px; border-radius: 999px; font-size: .82rem; font-weight: 700; }
        .ld-chip-gmail { color: #0369a1; background: #e0f2fe; }
        .ld-chip-wa { color: #15803d; background: #dcfce7; }
        .ld-chip-call { color: #1d4ed8; background: #dbeafe; }
        .pill { display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 999px; font-size: .77rem; font-weight: 800; white-space: nowrap; }
        .fu-overdue { color: #b91c1c; background: #fee2e2; }
        .fu-today { color: #92400e; background: #fef3c7; }
        .fu-upcoming { color: #0369a1; background: #e0f2fe; }
        .fu-none { color: #64748b; background: #f1f5f9; }
        .ld-reminder-status { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; padding: 12px 14px; border-radius: 12px; background: #f8fafc; border: 1px solid #e2e8f0; }
        .ld-quick-row { display: flex; flex-wrap: wrap; gap: 7px; margin: 10px 0 14px; }
        .ld-quick-btn { padding: 6px 10px; border: 1px solid var(--ld-border); border-radius: 8px; background: #fff; color: var(--ld-ink); font: inherit; font-size: .8rem; font-weight: 700; cursor: pointer; }
        .ld-quick-btn:hover { background: var(--ld-soft); }
        .ld-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .ld-page .button { padding: 10px 16px; font-size: .9rem; background: var(--ld-primary); }
        .ld-page .button:hover { background: var(--ld-primary-dark); }
        .button-ghost { background: #f1f5f9 !important; color: #334155 !important; border: 1px solid #cbd5e1 !important; }
        .button-ghost:hover { background: #e2e8f0 !important; }
        .ld-page input:focus, .ld-page select:focus, .ld-page textarea:focus { outline: 3px solid var(--ld-focus); border-color: var(--ld-primary); }
        .ld-note-form { display: grid; gap: 12px; margin-bottom: 22px; padding-bottom: 20px; border-bottom: 1px solid var(--ld-border); }
        .ld-note-form textarea { min-height: 98px; }
        .ld-timeline { position: relative; display: grid; gap: 14px; padding-left: 22px; }
        .ld-timeline::before { position: absolute; left: 7px; top: 8px; bottom: 8px; width: 2px; background: var(--ld-border); content: ""; }
        .ld-note-item { position: relative; padding: 14px 16px; border: 1px solid var(--ld-border); border-radius: 12px; background: #fcfcff; }
        .ld-note-item::before { position: absolute; left: -20px; top: 18px; width: 12px; height: 12px; border: 2px solid #fff; border-radius: 50%; background: var(--ld-primary); box-shadow: 0 0 0 2px var(--ld-soft); content: ""; }
        .ld-note-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin-bottom: 7px; }
        .ld-note-meta { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: .82rem; color: #64748b; }
        .ld-note-meta strong { color: var(--ld-ink); }
        .type-badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: .72rem; font-weight: 800; }
        .type-note { color: #475569; background: #e2e8f0; }
        .type-call { color: #1d4ed8; background: #dbeafe; }
        .type-email { color: #0369a1; background: #e0f2fe; }
        .type-whatsapp { color: #15803d; background: #dcfce7; }
        .type-meeting { color: #6d28d9; background: #ede9fe; }
        .type-follow-up { color: #92400e; background: #fef3c7; }
        .ld-note-body { color: #1e293b; font-size: .94rem; white-space: pre-wrap; overflow-wrap: anywhere; }
        .ld-delete-btn { padding: 3px 9px; border: 1px solid #fecaca; border-radius: 6px; background: #fff; color: #b91c1c; font: inherit; font-size: .76rem; font-weight: 700; cursor: pointer; }
        .ld-delete-btn:hover { background: #fee2e2; }
        .ld-empty { padding: 18px; border-radius: 12px; background: #f8fafc; color: #64748b; text-align: center; }
        .badge { display: inline-block; min-width: 20px; padding: 1px 6px; border-radius: 999px; background: var(--ld-soft); color: var(--ld-primary); text-align: center; font-size: .8rem; }
        @media (max-width: 900px) { .ld-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body class="<?= $isAdmin ? "admin-layout " : "" ?>ld-page">
<?php if ($isAdmin): ?>
    <?php require __DIR__ . "/admin_nav.php"; ?>
<?php else: ?>
    <header>
        <nav class="nav wrap" aria-label="Employee navigation">
            <a class="brand" href="employee_dashboard.php">Speed <span>Technolabs</span></a>
            <div class="links">
                <a href="employee_dashboard.php">Employee Dashboard</a>
                <a href="add_lead.php">Add Lead</a>
                <a href="chat.php">Chat <span class="badge"><?= $chatUnreadCount ?></span></a>
                <form class="nav-logout-form" action="logout.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= ld_h($csrfToken) ?>">
                    <button class="nav-logout-button" type="submit">Log Out</button>
                </form>
            </div>
        </nav>
    </header>
<?php endif; ?>
<main class="wrap ld-main">
    <header class="ld-hero">
        <div>
            <div class="ld-eyebrow">Lead workspace · <?= ld_h($lead["status"]) ?> · <?= ld_h($lead["temperature"]) ?></div>
            <h1><?= ld_h($lead["name"]) ?></h1>
            <p><?= ld_h($lead["interest"]) ?><?= $lead["company"] !== "" ? " · " . ld_h($lead["company"]) : "" ?></p>
        </div>
        <a class="button" href="<?= $isAdmin ? "admin_dashboard.php" : "employee_dashboard.php" ?>">← Back to Leads</a>
    </header>

    <?php if ($notice !== ""): ?><p class="notice"><?= ld_h($notice) ?></p><?php endif; ?>
    <?php if ($formError !== ""): ?><p class="error" role="alert"><?= ld_h($formError) ?></p><?php endif; ?>

    <div class="ld-grid">
        <div class="ld-stack">
            <section class="ld-card">
                <h2>Follow-up Reminder</h2>
                <div class="ld-reminder-status">
                    <span class="pill fu-<?= ld_h($followUpMeta["state"]) ?>"><?= ld_h($followUpMeta["label"]) ?></span>
                    <span class="ld-meta-value"><?= $followUpMeta["formatted"] !== "" ? ld_h($followUpMeta["formatted"]) : "No reminder set" ?></span>
                </div>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= ld_h($csrfToken) ?>">
                    <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                    <label for="follow_up_at">Next follow-up date &amp; time</label>
                    <input id="follow_up_at" name="follow_up_at" type="datetime-local" value="<?= ld_h($followUpMeta["input"]) ?>">
                    <div class="ld-quick-row">
                        <button class="ld-quick-btn" type="button" data-quick-days="1" data-quick-hour="10">Tomorrow 10:00</button>
                        <button class="ld-quick-btn" type="button" data-quick-days="3" data-quick-hour="11">In 3 days</button>
                        <button class="ld-quick-btn" type="button" data-quick-days="7" data-quick-hour="10">Next week</button>
                    </div>
                    <div class="ld-actions">
                        <button class="button" type="submit" name="action" value="set_follow_up">Save Reminder</button>
                        <?php if ($lead["follow_up_at"] !== null): ?>
                            <button class="button button-ghost" type="submit" name="action" value="clear_follow_up" onclick="return confirm('Clear this follow-up reminder?');">Clear Reminder</button>
                        <?php endif; ?>
                    </div>
                </form>
            </section>

            <section class="ld-card">
                <h2>Lead Details</h2>
                <div class="ld-meta-grid">
                    <div><span class="ld-meta-label">Email</span><span class="ld-meta-value"><?= $lead["email"] !== "" ? ld_h($lead["email"]) : "—" ?></span></div>
                    <div><span class="ld-meta-label">Phone</span><span class="ld-meta-value"><?= $lead["phone"] !== "" ? ld_h($lead["phone"]) : "—" ?></span></div>
                    <div><span class="ld-meta-label">Company</span><span class="ld-meta-value"><?= $lead["company"] !== "" ? ld_h($lead["company"]) : "—" ?></span></div>
                    <div><span class="ld-meta-label">Source</span><span class="ld-meta-value"><?= ld_h($lead["source"]) ?></span></div>
                    <div><span class="ld-meta-label">Assigned to</span><span class="ld-meta-value"><?= $lead["employee_name"] !== null ? ld_h($lead["employee_name"]) : "Unassigned" ?></span></div>
                    <div><span class="ld-meta-label">Created</span><span class="ld-meta-value"><?= ld_h($lead["created_at"]) ?></span></div>
                </div>
                <?php if ($lead["details"] !== ""): ?>
                    <div class="ld-detail-box"><?= ld_h($lead["details"]) ?></div>
                <?php endif; ?>
                <div class="ld-contact-links">
                    <?php if ($lead["email"] !== ""): ?>
                        <a class="ld-chip-link ld-chip-gmail" href="https://mail.google.com/mail/u/0/?view=cm&amp;fs=1&amp;to=<?= rawurlencode($lead["email"]) ?>&amp;su=<?= rawurlencode($emailSubject) ?>&amp;body=<?= rawurlencode($emailBody) ?>" target="_blank" rel="noopener noreferrer">Email via Gmail ↗</a>
                    <?php endif; ?>
                    <?php if ($phoneDigits !== ""): ?>
                        <a class="ld-chip-link ld-chip-wa" href="https://wa.me/<?= ld_h($whatsappDigits) ?>?text=<?= rawurlencode($whatsappMessage) ?>" target="_blank" rel="noopener noreferrer">WhatsApp ↗</a>
                        <a class="ld-chip-link ld-chip-call" href="tel:<?= ld_h($phoneDigits) ?>">Call</a>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <section class="ld-card">
            <h2>Notes &amp; Activity Timeline (<?= count($notes) ?>)</h2>
            <form class="ld-note-form" method="post">
                <input type="hidden" name="csrf_token" value="<?= ld_h($csrfToken) ?>">
                <input type="hidden" name="action" value="add_note">
                <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                <div>
                    <label for="note_type">Activity type</label>
                    <select id="note_type" name="note_type">
                        <?php foreach ($noteTypes as $type): ?>
                            <option value="<?= ld_h($type) ?>"><?= ld_h($type) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="note_body">Log a call, email summary, or note</label>
                    <textarea id="note_body" name="body" maxlength="2000" required placeholder="What happened? Capture key points, objections, pricing discussed, or next steps..."></textarea>
                </div>
                <div><button class="button" type="submit">Add to Timeline</button></div>
            </form>

            <?php if (!$notes): ?>
                <div class="ld-empty">No notes logged yet. Add your first call or follow-up note above.</div>
            <?php else: ?>
                <div class="ld-timeline">
                    <?php foreach ($notes as $note): ?>
                        <?php
                        $typeSlug = strtolower(str_replace(" ", "-", $note["note_type"]));
                        $canDelete = $isAdmin || ($note["author_id"] !== null && (int) $note["author_id"] === $userId);
                        ?>
                        <article class="ld-note-item">
                            <div class="ld-note-head">
                                <div class="ld-note-meta">
                                    <span class="type-badge type-<?= ld_h($typeSlug) ?>"><?= ld_h($note["note_type"]) ?></span>
                                    <strong><?= $note["author_name"] !== null ? ld_h($note["author_name"]) : "System / Removed user" ?></strong>
                                    <span>· <?= ld_h($note["created_at"]) ?></span>
                                </div>
                                <?php if ($canDelete): ?>
                                    <form method="post" onsubmit="return confirm('Delete this note?');">
                                        <input type="hidden" name="csrf_token" value="<?= ld_h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="delete_note">
                                        <input type="hidden" name="lead_id" value="<?= (int) $lead["id"] ?>">
                                        <input type="hidden" name="note_id" value="<?= (int) $note["id"] ?>">
                                        <button class="ld-delete-btn" type="submit">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <div class="ld-note-body"><?= ld_h($note["body"]) ?></div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</main>
<script>
(() => {
    const input = document.getElementById("follow_up_at");
    const pad = n => String(n).padStart(2, "0");
    document.querySelectorAll("[data-quick-days]").forEach(btn => {
        btn.addEventListener("click", () => {
            const days = Number.parseInt(btn.dataset.quickDays || "1", 10);
            const hour = Number.parseInt(btn.dataset.quickHour || "10", 10);
            const d = new Date();
            d.setDate(d.getDate() + days);
            d.setHours(hour, 0, 0, 0);
            input.value = d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()) + "T" + pad(d.getHours()) + ":" + pad(d.getMinutes());
            input.focus();
        });
    });
})();
</script>
</body>
</html>
<?php
$conn->close();
