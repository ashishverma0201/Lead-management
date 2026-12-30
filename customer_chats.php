<?php
declare(strict_types=1);

require_once __DIR__ . "/auth_check.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/csrf.php";

$role = $_SESSION["role"] ?? "";
if (!in_array($role, ["admin", "user"], true)) {
    header("Location: login.html");
    exit();
}
if ($role === "admin") {
    require_once __DIR__ . "/admin_auth.php";
}

$conn = db_connect();
$userId = (int) $_SESSION["user_id"];
$isAdmin = $role === "admin";
$csrfToken = csrf_get_token();
$initialInquiryId = (!is_array($_GET["inquiry"] ?? null)) ? max(0, (int) ($_GET["inquiry"] ?? 0)) : 0;

$chatUnreadCount = 0;
if (!$isAdmin) {
    $uStmt = $conn->prepare("SELECT COUNT(*) FROM chat_messages WHERE recipient_id = ? AND read_at IS NULL");
    $uStmt->bind_param("i", $userId);
    $uStmt->execute();
    $chatUnreadCount = (int) $uStmt->get_result()->fetch_row()[0];
    $uStmt->close();
}

function cchat_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Chats | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261230">
    <style>
        body.cc-page {
            --cc-bg: <?= $isAdmin ? "#f5f3ff" : "#f0fdfa" ?>;
            --cc-primary: <?= $isAdmin ? "#6d28d9" : "#0f766e" ?>;
            --cc-primary-dark: <?= $isAdmin ? "#5b21b6" : "#115e59" ?>;
            --cc-grad: <?= $isAdmin ? "linear-gradient(125deg, #312e81, #6d28d9 65%, #9333ea)" : "linear-gradient(125deg, #0f766e, #0e7490 65%, #2563eb)" ?>;
            --cc-soft: <?= $isAdmin ? "#ede9fe" : "#ccfbf1" ?>;
            --cc-border: <?= $isAdmin ? "#e4dff5" : "#cfe9ea" ?>;
            --cc-ink: <?= $isAdmin ? "#312e81" : "#134e4a" ?>;
            --cc-focus: <?= $isAdmin ? "#ddd6fe" : "#99f6e4" ?>;
            --cc-active-row: <?= $isAdmin ? "#f3efff" : "#e6fffa" ?>;
            background: var(--cc-bg);
            min-height: 100vh;
        }
        .cc-main { width: calc(100% - 36px); max-width: 1360px; margin: 0 auto; padding: 26px 0 36px; }
        .cc-hero { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 18px; padding: 20px 26px; border-radius: 16px; color: #fff; background: var(--cc-grad); box-shadow: 0 12px 28px rgba(15, 23, 42, .12); }
        .cc-hero h1 { margin: 2px 0 4px; color: #fff; font-size: clamp(1.6rem, 3vw, 2.1rem); }
        .cc-hero p { margin: 0; color: rgba(255, 255, 255, .86); font-size: .94rem; }
        .cc-eyebrow { font-size: .72rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; opacity: .82; }
        .cc-hero .button { background: #fff; color: var(--cc-ink); }
        .cc-hero .button:hover { background: var(--cc-soft); }
        .cc-shell { display: grid; grid-template-columns: 330px minmax(0, 1fr); height: min(670px, calc(100vh - 205px)); min-height: 460px; overflow: hidden; border: 1px solid var(--cc-border); border-radius: 18px; background: #fff; box-shadow: 0 12px 30px rgba(15, 23, 42, .07); }
        .cc-list-pane { display: flex; flex-direction: column; min-height: 0; border-right: 1px solid var(--cc-border); background: #fcfcff; }
        .cc-list-head { padding: 12px 14px; border-bottom: 1px solid var(--cc-border); font-weight: 800; font-size: .88rem; color: var(--cc-ink); }
        .cc-threads { flex: 1; overflow-y: auto; padding: 8px; display: flex; flex-direction: column; gap: 5px; }
        .cc-thread-btn { display: flex; align-items: flex-start; gap: 10px; width: 100%; padding: 11px 12px; border: 1px solid transparent; border-radius: 12px; background: transparent; text-align: left; font: inherit; cursor: pointer; }
        .cc-thread-btn:hover, .cc-thread-btn.is-active { background: var(--cc-active-row); border-color: var(--cc-border); }
        .cc-avatar { display: grid; flex: 0 0 38px; width: 38px; height: 38px; place-items: center; border-radius: 50%; color: #fff; background: var(--cc-grad); font-size: .8rem; font-weight: 800; }
        .cc-tmeta { flex: 1; min-width: 0; }
        .cc-ttop { display: flex; align-items: center; justify-content: space-between; gap: 6px; }
        .cc-tname { color: var(--cc-ink); font-weight: 700; font-size: .92rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cc-ttime { color: #64748b; font-size: .72rem; white-space: nowrap; }
        .cc-tsub { color: #475569; font-size: .78rem; margin-top: 2px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cc-tbottom { display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-top: 3px; }
        .cc-tpreview { color: #64748b; font-size: .8rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cc-unread { display: inline-grid; flex: 0 0 auto; min-width: 20px; height: 20px; padding: 0 6px; place-items: center; border-radius: 999px; color: #fff; background: var(--cc-primary); font-size: .72rem; font-weight: 800; }
        .cc-chat-pane { display: flex; flex-direction: column; min-width: 0; min-height: 0; background: #fff; }
        .cc-chat-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--cc-border); }
        .cc-chat-title { color: var(--cc-ink); font-weight: 800; font-size: 1rem; }
        .cc-chat-sub { color: #64748b; font-size: .8rem; }
        .cc-messages { flex: 1; min-height: 0; overflow-y: auto; padding: 18px 20px; display: flex; flex-direction: column; gap: 10px; background: linear-gradient(180deg, #fafaff, #f8fafc); }
        .cc-bubble-row { display: flex; flex-direction: column; max-width: 74%; }
        .cc-bubble-row.is-mine { align-self: flex-end; align-items: flex-end; }
        .cc-bubble-row.is-theirs { align-self: flex-start; align-items: flex-start; }
        .cc-bubble { padding: 10px 14px; border-radius: 15px; font-size: .93rem; line-height: 1.46; white-space: pre-wrap; overflow-wrap: anywhere; box-shadow: 0 2px 8px rgba(15, 23, 42, .05); }
        .cc-bubble-row.is-mine .cc-bubble { color: #fff; background: var(--cc-grad); border-bottom-right-radius: 4px; }
        .cc-bubble-row.is-theirs .cc-bubble { color: #1e293b; background: #fff; border: 1px solid var(--cc-border); border-bottom-left-radius: 4px; }
        .cc-msg-meta { margin-top: 3px; padding: 0 4px; color: #64748b; font-size: .72rem; }
        .cc-placeholder { flex: 1; display: grid; place-items: center; padding: 30px; color: #64748b; text-align: center; }
        .cc-error { margin: 10px 16px 0; padding: 9px 12px; border: 1px solid #fecaca; border-radius: 9px; background: #fef2f2; color: #b91c1c; font-size: .85rem; font-weight: 600; }
        .cc-error[hidden] { display: none; }
        .cc-composer { display: flex; align-items: flex-end; gap: 10px; padding: 12px 16px; border-top: 1px solid var(--cc-border); background: #fff; }
        .cc-input { flex: 1; min-height: 44px; max-height: 120px; padding: 10px 13px; border: 1px solid var(--cc-border); border-radius: 12px; resize: none; font: inherit; font-size: .93rem; }
        .cc-input:focus { outline: 3px solid var(--cc-focus); border-color: var(--cc-primary); }
        .cc-send { height: 44px; padding: 0 20px; border: 0; border-radius: 12px; background: var(--cc-primary); color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        .cc-send:hover:not(:disabled) { background: var(--cc-primary-dark); }
        .cc-send:disabled { opacity: .5; cursor: not-allowed; }
        .badge { display: inline-block; min-width: 20px; padding: 1px 6px; border-radius: 999px; background: var(--cc-soft); color: var(--cc-primary); text-align: center; font-size: .8rem; }
        @media (max-width: 780px) { .cc-shell { grid-template-columns: 1fr; height: auto; min-height: 540px; } .cc-list-pane { max-height: 220px; border-right: 0; border-bottom: 1px solid var(--cc-border); } }
    </style>
</head>
<body class="<?= $isAdmin ? "admin-layout " : "" ?>cc-page">
<?php if ($isAdmin): ?>
    <?php require __DIR__ . "/admin_nav.php"; ?>
<?php else: ?>
    <header>
        <nav class="nav wrap" aria-label="Employee navigation">
            <a class="brand" href="employee_dashboard.php">Speed <span>Technolabs</span></a>
            <div class="links">
                <a href="employee_dashboard.php">Employee Dashboard</a>
                <a href="add_lead.php">Add Lead</a>
                <a href="chat.php">Team Chat <span class="badge"><?= $chatUnreadCount ?></span></a>
                <a class="active" href="customer_chats.php">Customer Chats</a>
                <form class="nav-logout-form" action="logout.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= cchat_h($csrfToken) ?>">
                    <button class="nav-logout-button" type="submit">Log Out</button>
                </form>
            </div>
        </nav>
    </header>
<?php endif; ?>
<main class="cc-main">
    <header class="cc-hero">
        <div>
            <div class="cc-eyebrow">Direct client support</div>
            <h1>Customer Chats</h1>
            <p><?= $isAdmin ? "View and reply to conversations between customers and assigned agents." : "Chat directly with customers whose leads are assigned to you." ?></p>
        </div>
        <a class="button" href="<?= $isAdmin ? "admin_dashboard.php" : "employee_dashboard.php" ?>">← Back to Dashboard</a>
    </header>

    <section class="cc-shell" aria-label="Customer chats">
        <aside class="cc-list-pane">
            <div class="cc-list-head">Assigned Customer Inquiries</div>
            <div class="cc-threads" id="cc-threads">
                <div class="cc-placeholder">Loading conversations...</div>
            </div>
        </aside>
        <div class="cc-chat-pane">
            <div class="cc-chat-head">
                <div>
                    <div class="cc-chat-title" id="cc-title">Select a customer chat</div>
                    <div class="cc-chat-sub" id="cc-sub">Choose an inquiry on the left to start replying.</div>
                </div>
            </div>
            <div class="cc-error" id="cc-error" role="alert" hidden></div>
            <div class="cc-messages" id="cc-messages" aria-live="polite">
                <div class="cc-placeholder">No conversation selected yet.</div>
            </div>
            <form class="cc-composer" id="cc-form">
                <textarea class="cc-input" id="cc-input" rows="1" maxlength="2000" placeholder="Reply to the customer..." disabled></textarea>
                <button class="cc-send" id="cc-send" type="submit" disabled>Send</button>
            </form>
        </div>
    </section>
</main>
<script>
(() => {
    const csrfToken = <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const initialInquiryId = <?= (int) $initialInquiryId ?>;
    const threadsBox = document.getElementById("cc-threads");
    const titleEl = document.getElementById("cc-title");
    const subEl = document.getElementById("cc-sub");
    const messagesBox = document.getElementById("cc-messages");
    const errorBox = document.getElementById("cc-error");
    const form = document.getElementById("cc-form");
    const input = document.getElementById("cc-input");
    const sendBtn = document.getElementById("cc-send");

    let threads = [];
    let activeId = 0;
    let cursor = 0;
    let rendered = new Set();
    let stopped = false;
    let timer = null;
    let sending = false;

    const initials = name => (String(name || "C").trim().split(/\s+/).slice(0, 2).map(p => p[0].toUpperCase()).join("") || "C");
    const fmtTime = raw => {
        if (!raw) return "";
        const d = new Date(String(raw).replace(" ", "T"));
        return Number.isNaN(d.getTime()) ? "" : d.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
    };
    const showError = msg => { errorBox.textContent = msg || ""; errorBox.hidden = !msg; };

    const renderThreads = () => {
        threadsBox.innerHTML = "";
        if (threads.length === 0) {
            const empty = document.createElement("div");
            empty.className = "cc-placeholder";
            empty.textContent = "No assigned customer chats yet.";
            threadsBox.appendChild(empty);
            return;
        }
        for (const t of threads) {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "cc-thread-btn" + (t.inquiry_id === activeId ? " is-active" : "");
            const av = document.createElement("span");
            av.className = "cc-avatar";
            av.textContent = initials(t.customer_name);
            const meta = document.createElement("span");
            meta.className = "cc-tmeta";
            const top = document.createElement("span");
            top.className = "cc-ttop";
            const name = document.createElement("span");
            name.className = "cc-tname";
            name.textContent = t.customer_name;
            const time = document.createElement("span");
            time.className = "cc-ttime";
            time.textContent = fmtTime(t.last_time);
            top.append(name, time);
            const sub = document.createElement("span");
            sub.className = "cc-tsub";
            sub.textContent = t.reference + " · " + t.title + " (" + t.agent_name + ")";
            const bottom = document.createElement("span");
            bottom.className = "cc-tbottom";
            const prev = document.createElement("span");
            prev.className = "cc-tpreview";
            prev.textContent = t.last_message || "No messages yet";
            bottom.appendChild(prev);
            if (t.unread_count > 0 && t.inquiry_id !== activeId) {
                const badge = document.createElement("span");
                badge.className = "cc-unread";
                badge.textContent = String(t.unread_count);
                bottom.appendChild(badge);
            }
            meta.append(top, sub, bottom);
            btn.append(av, meta);
            btn.addEventListener("click", () => selectThread(t.inquiry_id));
            threadsBox.appendChild(btn);
        }
    };

    const appendMsg = (m, force = false) => {
        if (rendered.has(m.id)) return;
        const nearBottom = messagesBox.scrollHeight - messagesBox.scrollTop - messagesBox.clientHeight < 120;
        if (rendered.size === 0) messagesBox.innerHTML = "";
        const row = document.createElement("div");
        row.className = "cc-bubble-row " + (m.is_mine ? "is-mine" : "is-theirs");
        const bubble = document.createElement("div");
        bubble.className = "cc-bubble";
        bubble.textContent = m.body;
        const meta = document.createElement("div");
        meta.className = "cc-msg-meta";
        const label = m.sender_role === "customer" ? m.sender_name + " (Customer)" : (m.is_mine ? "You" : m.sender_name);
        meta.textContent = label + " · " + fmtTime(m.created_at);
        row.append(bubble, meta);
        messagesBox.appendChild(row);
        rendered.add(m.id);
        if (force || nearBottom) messagesBox.scrollTop = messagesBox.scrollHeight;
    };

    const loadThreads = async () => {
        const res = await fetch("customer_chat_api.php?action=threads", { headers: { "Accept": "application/json" }, cache: "no-store" });
        if (res.status === 401 || res.status === 403) {
            stopped = true;
            showError("Session expired. Please refresh and log in again.");
            input.disabled = true; sendBtn.disabled = true;
            return false;
        }
        const data = await res.json();
        threads = Array.isArray(data.threads) ? data.threads : [];
        const navBadge = document.getElementById("admin-cchat-badge");
        if (navBadge && Number.isInteger(data.total_unread)) navBadge.textContent = String(data.total_unread);
        renderThreads();
        return true;
    };

    const loadMessages = async (inquiryId, initial = false) => {
        const res = await fetch("customer_chat_api.php?action=messages&inquiry_id=" + encodeURIComponent(inquiryId) + "&after=" + encodeURIComponent(initial ? 0 : cursor), { headers: { "Accept": "application/json" }, cache: "no-store" });
        if (res.status === 401 || res.status === 403) {
            stopped = true;
            showError("This conversation is no longer accessible.");
            input.disabled = true; sendBtn.disabled = true;
            return;
        }
        const data = await res.json();
        if (inquiryId !== activeId) return;
        if (data.thread) {
            titleEl.textContent = data.thread.customer_name + " · " + data.thread.title;
            subEl.textContent = data.thread.reference + " · Status: " + data.thread.status + " · Assigned Agent: " + data.thread.agent_name;
        }
        if (initial && (!Array.isArray(data.messages) || data.messages.length === 0)) {
            messagesBox.innerHTML = "";
            const empty = document.createElement("div");
            empty.className = "cc-placeholder";
            empty.textContent = "No messages yet. Say hello to the customer!";
            messagesBox.appendChild(empty);
        } else if (Array.isArray(data.messages)) {
            for (const m of data.messages) appendMsg(m, initial);
        }
        if (Number.isInteger(data.cursor)) cursor = Math.max(cursor, data.cursor);
    };

    const selectThread = async id => {
        if (stopped) return;
        activeId = id; cursor = 0; rendered = new Set(); showError("");
        input.disabled = false; sendBtn.disabled = false;
        renderThreads();
        await loadMessages(id, true);
        await loadThreads();
        input.focus();
    };

    const sendMsg = async () => {
        if (stopped || sending || !activeId) return;
        const body = input.value.trim();
        if (!body) return;
        sending = true; sendBtn.disabled = true; showError("");
        try {
            const fd = new FormData();
            fd.append("action", "send");
            fd.append("inquiry_id", String(activeId));
            fd.append("body", body);
            fd.append("csrf_token", csrfToken);
            const res = await fetch("customer_chat_api.php", { method: "POST", body: fd, headers: { "Accept": "application/json" } });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) { showError(data.error || "Could not send message."); return; }
            input.value = ""; input.style.height = "auto";
            if (data.message) { appendMsg(data.message, true); cursor = Math.max(cursor, data.message.id); }
            await loadThreads();
        } finally {
            sending = false;
            if (!stopped && activeId) sendBtn.disabled = false;
        }
    };

    const poll = async () => {
        if (stopped) return;
        try {
            if (await loadThreads() && activeId) await loadMessages(activeId, false);
        } catch (e) {}
        if (!stopped) timer = window.setTimeout(poll, 4000);
    };

    input.addEventListener("input", () => { input.style.height = "auto"; input.style.height = Math.min(120, input.scrollHeight) + "px"; });
    input.addEventListener("keydown", e => { if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); sendMsg(); } });
    form.addEventListener("submit", e => { e.preventDefault(); sendMsg(); });

    (async () => {
        try {
            if (!await loadThreads()) return;
            const pick = initialInquiryId && threads.some(t => t.inquiry_id === initialInquiryId) ? initialInquiryId : (threads[0] ? threads[0].inquiry_id : 0);
            if (pick) await selectThread(pick);
        } catch (e) { showError("Could not load customer chats."); }
        if (!stopped) timer = window.setTimeout(poll, 4000);
    })();
})();
</script>
</body>
</html>
<?php
$conn->close();
