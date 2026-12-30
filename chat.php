<?php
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
$meStmt = $conn->prepare("SELECT name, username FROM signup WHERE id = ? AND role = ? AND is_verified = 1");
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

$csrfToken = csrf_get_token();
$isAdmin = $role === "admin";
$peerRole = $isAdmin ? "user" : "admin";

$unreadStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM chat_messages WHERE recipient_id = ? AND read_at IS NULL"
);
$unreadStmt->bind_param("i", $userId);
$unreadStmt->execute();
$chatUnreadCount = (int) $unreadStmt->get_result()->fetch_assoc()["total"];
$unreadStmt->close();

$initialPeerId = filter_var($_GET["with"] ?? 0, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
if ($initialPeerId === false || $initialPeerId === null) {
    $initialPeerId = 0;
}

function chat_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Team Chat | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261230">
    <style>
        body.chat-page {
            --chat-bg: <?= $isAdmin ? "#f5f3ff" : "#f0fdfa" ?>;
            --chat-primary: <?= $isAdmin ? "#6d28d9" : "#0f766e" ?>;
            --chat-primary-dark: <?= $isAdmin ? "#5b21b6" : "#115e59" ?>;
            --chat-grad: <?= $isAdmin ? "linear-gradient(125deg, #312e81, #6d28d9 65%, #9333ea)" : "linear-gradient(125deg, #0f766e, #0e7490 65%, #2563eb)" ?>;
            --chat-soft: <?= $isAdmin ? "#ede9fe" : "#ccfbf1" ?>;
            --chat-border: <?= $isAdmin ? "#e4dff5" : "#cfe9ea" ?>;
            --chat-ink: <?= $isAdmin ? "#312e81" : "#134e4a" ?>;
            --chat-focus: <?= $isAdmin ? "#ddd6fe" : "#99f6e4" ?>;
            --chat-active-row: <?= $isAdmin ? "#f3efff" : "#e6fffa" ?>;
            background: var(--chat-bg);
            min-height: 100vh;
        }
        .chat-main { padding: 26px 0 36px; }
        .chat-hero {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 18px;
            padding: 20px 26px;
            border-radius: 16px;
            color: #fff;
            background: var(--chat-grad);
            box-shadow: 0 12px 28px rgba(15, 23, 42, .12);
        }
        .chat-hero h1 { margin: 2px 0 4px; color: #fff; font-size: clamp(1.6rem, 3vw, 2.1rem); }
        .chat-hero p { margin: 0; color: rgba(255, 255, 255, .86); font-size: .95rem; }
        .chat-eyebrow { font-size: .72rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; opacity: .82; }
        .chat-hero .button { flex: 0 0 auto; background: #fff; color: var(--chat-ink); }
        .chat-hero .button:hover { background: var(--chat-soft); }
        .chat-shell {
            display: grid;
            grid-template-columns: 310px minmax(0, 1fr);
            height: min(680px, calc(100vh - 205px));
            min-height: 460px;
            overflow: hidden;
            border: 1px solid var(--chat-border);
            border-radius: 18px;
            background: #fff;
            box-shadow: 0 12px 30px rgba(15, 23, 42, .07);
        }
        .chat-contacts {
            display: flex;
            flex-direction: column;
            min-height: 0;
            border-right: 1px solid var(--chat-border);
            background: #fcfcff;
        }
        .chat-contacts-head { padding: 14px; border-bottom: 1px solid var(--chat-border); }
        .chat-search {
            width: 100%;
            padding: 9px 12px;
            border: 1px solid var(--chat-border);
            border-radius: 10px;
            background: #fff;
            font-size: .92rem;
        }
        .chat-search:focus, .chat-input:focus { outline: 3px solid var(--chat-focus); border-color: var(--chat-primary); }
        .chat-contact-list { flex: 1; overflow-y: auto; padding: 8px; display: flex; flex-direction: column; gap: 4px; }
        .chat-contact {
            display: flex;
            align-items: center;
            gap: 11px;
            width: 100%;
            padding: 11px 12px;
            border: 1px solid transparent;
            border-radius: 12px;
            background: transparent;
            text-align: left;
            font: inherit;
            cursor: pointer;
            transition: background .15s ease, border-color .15s ease;
        }
        .chat-contact:hover { background: var(--chat-active-row); }
        .chat-contact.is-active { background: var(--chat-active-row); border-color: var(--chat-border); }
        .chat-avatar {
            display: grid;
            flex: 0 0 40px;
            width: 40px;
            height: 40px;
            place-items: center;
            border-radius: 50%;
            color: #fff;
            background: var(--chat-grad);
            font-size: .84rem;
            font-weight: 800;
        }
        .chat-contact-meta { flex: 1; min-width: 0; }
        .chat-contact-top { display: flex; align-items: center; justify-content: space-between; gap: 6px; }
        .chat-contact-name { color: var(--chat-ink); font-weight: 700; font-size: .95rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .chat-contact-time { color: #64748b; font-size: .74rem; white-space: nowrap; }
        .chat-contact-bottom { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-top: 2px; }
        .chat-contact-preview { color: #64748b; font-size: .82rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .chat-unread-pill {
            display: inline-grid;
            flex: 0 0 auto;
            min-width: 20px;
            height: 20px;
            padding: 0 6px;
            place-items: center;
            border-radius: 999px;
            color: #fff;
            background: var(--chat-primary);
            font-size: .72rem;
            font-weight: 800;
        }
        .chat-empty-contacts { padding: 26px 16px; color: #64748b; font-size: .9rem; text-align: center; }

        .chat-thread { display: flex; flex-direction: column; min-width: 0; min-height: 0; background: #fff; }
        .chat-thread-head {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 14px 18px;
            border-bottom: 1px solid var(--chat-border);
            background: #fff;
        }
        .chat-back-btn {
            display: none;
            padding: 7px 11px;
            border: 1px solid var(--chat-border);
            border-radius: 8px;
            background: #fff;
            color: var(--chat-ink);
            font: inherit;
            font-size: .85rem;
            font-weight: 700;
            cursor: pointer;
        }
        .chat-thread-title { color: var(--chat-ink); font-size: 1.02rem; font-weight: 800; line-height: 1.25; }
        .chat-thread-sub { color: #64748b; font-size: .82rem; }
        .chat-messages {
            flex: 1;
            min-height: 0;
            overflow-y: auto;
            padding: 18px 20px;
            display: flex;
            flex-direction: column;
            gap: 10px;
            background: linear-gradient(180deg, #fafaff, #f8fafc);
        }
        .chat-date-divider {
            align-self: center;
            margin: 8px 0 4px;
            padding: 4px 12px;
            border: 1px solid var(--chat-border);
            border-radius: 999px;
            background: #fff;
            color: #64748b;
            font-size: .74rem;
            font-weight: 700;
        }
        .chat-bubble-row { display: flex; flex-direction: column; max-width: 74%; }
        .chat-bubble-row.is-mine { align-self: flex-end; align-items: flex-end; }
        .chat-bubble-row.is-theirs { align-self: flex-start; align-items: flex-start; }
        .chat-bubble {
            padding: 10px 14px;
            border-radius: 16px;
            font-size: .94rem;
            line-height: 1.48;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            box-shadow: 0 2px 8px rgba(15, 23, 42, .05);
        }
        .chat-bubble-row.is-mine .chat-bubble {
            color: #fff;
            background: var(--chat-grad);
            border-bottom-right-radius: 5px;
        }
        .chat-bubble-row.is-theirs .chat-bubble {
            color: #1e293b;
            background: #fff;
            border: 1px solid var(--chat-border);
            border-bottom-left-radius: 5px;
        }
        .chat-meta {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-top: 4px;
            padding: 0 4px;
            color: #64748b;
            font-size: .72rem;
        }
        .chat-meta .read-state { color: var(--chat-primary); font-weight: 700; }
        .chat-placeholder {
            flex: 1;
            display: grid;
            place-items: center;
            padding: 36px 20px;
            color: #64748b;
            text-align: center;
        }
        .chat-placeholder strong { display: block; margin-bottom: 6px; color: var(--chat-ink); font-size: 1.1rem; }
        .chat-error {
            margin: 10px 18px 0;
            padding: 9px 12px;
            border: 1px solid #fecaca;
            border-radius: 9px;
            background: #fef2f2;
            color: #b91c1c;
            font-size: .86rem;
            font-weight: 600;
        }
        .chat-error[hidden] { display: none; }
        .chat-composer {
            display: flex;
            align-items: flex-end;
            gap: 10px;
            padding: 12px 16px;
            border-top: 1px solid var(--chat-border);
            background: #fff;
        }
        .chat-composer-wrap { flex: 1; display: flex; flex-direction: column; gap: 4px; }
        .chat-input {
            width: 100%;
            min-height: 44px;
            max-height: 130px;
            padding: 10px 13px;
            border: 1px solid var(--chat-border);
            border-radius: 12px;
            resize: none;
            font: inherit;
            font-size: .94rem;
            line-height: 1.4;
        }
        .chat-hint { display: flex; justify-content: space-between; color: #94a3b8; font-size: .73rem; padding: 0 2px; }
        .chat-send-btn {
            flex: 0 0 auto;
            height: 44px;
            padding: 0 20px;
            border: 0;
            border-radius: 12px;
            background: var(--chat-primary);
            color: #fff;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
            transition: background .15s ease;
        }
        .chat-send-btn:hover:not(:disabled) { background: var(--chat-primary-dark); }
        .chat-send-btn:disabled { opacity: .55; cursor: not-allowed; }
        .badge { display: inline-block; min-width: 20px; padding: 1px 6px; border-radius: 999px; background: var(--chat-soft); color: var(--chat-primary); text-align: center; font-size: .8rem; }
        @media (max-width: 780px) {
            .chat-hero { align-items: flex-start; flex-direction: column; padding: 18px 20px; }
            .chat-shell { grid-template-columns: 1fr; height: calc(100vh - 230px); min-height: 440px; }
            .chat-shell:not(.is-chat-open) .chat-thread { display: none; }
            .chat-shell.is-chat-open .chat-contacts { display: none; }
            .chat-back-btn { display: inline-block; }
            .chat-bubble-row { max-width: 86%; }
        }
    </style>
</head>
<body class="<?= $isAdmin ? "admin-layout " : "" ?>chat-page">
<?php if ($isAdmin): ?>
    <?php require __DIR__ . "/admin_nav.php"; ?>
<?php else: ?>
    <header>
        <nav class="nav wrap" aria-label="Employee navigation">
            <a class="brand" href="employee_dashboard.php">Speed <span>Technolabs</span></a>
            <div class="links">
                <a href="employee_dashboard.php">Employee Dashboard</a>
                <a href="add_lead.php">Add Lead</a>
                <a class="active" href="chat.php">Chat <span class="badge" id="nav-chat-badge"><?= $chatUnreadCount ?></span></a>
                <form class="nav-logout-form" action="logout.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= chat_h($csrfToken) ?>">
                    <button class="nav-logout-button" type="submit">Log Out</button>
                </form>
            </div>
        </nav>
    </header>
<?php endif; ?>
<main class="wrap chat-main">
    <header class="chat-hero">
        <div>
            <div class="chat-eyebrow">Direct messaging</div>
            <h1>Team Chat</h1>
            <p><?= $isAdmin ? "Message your verified employees directly." : "Chat directly with your administrator team." ?></p>
        </div>
        <a class="button" href="<?= $isAdmin ? "admin_dashboard.php" : "employee_dashboard.php" ?>">← Back to Dashboard</a>
    </header>

    <section class="chat-shell" id="chat-shell" aria-label="Team chat">
        <aside class="chat-contacts" aria-label="Conversations">
            <div class="chat-contacts-head">
                <input id="chat-search" class="chat-search" type="search" placeholder="Search <?= $isAdmin ? "employees" : "admins" ?>..." aria-label="Search contacts">
            </div>
            <div id="chat-contact-list" class="chat-contact-list" role="listbox" aria-label="Contacts">
                <div class="chat-empty-contacts">Loading conversations...</div>
            </div>
        </aside>

        <div class="chat-thread">
            <div class="chat-thread-head" id="chat-thread-head">
                <button type="button" class="chat-back-btn" id="chat-back-btn">← Contacts</button>
                <div class="chat-avatar" id="chat-peer-avatar" hidden></div>
                <div>
                    <div class="chat-thread-title" id="chat-peer-name">Select a conversation</div>
                    <div class="chat-thread-sub" id="chat-peer-sub">Choose someone on the left to start chatting.</div>
                </div>
            </div>

            <div class="chat-error" id="chat-error" role="alert" hidden></div>

            <div class="chat-messages" id="chat-messages" aria-live="polite">
                <div class="chat-placeholder">
                    <div>
                        <strong>Start a conversation</strong>
                        Select a <?= $isAdmin ? "team member" : "manager" ?> from the list to view messages and send a reply.
                    </div>
                </div>
            </div>

            <form class="chat-composer" id="chat-form">
                <div class="chat-composer-wrap">
                    <textarea id="chat-input" class="chat-input" maxlength="2000" rows="1" placeholder="Write a message..." disabled></textarea>
                    <div class="chat-hint">
                        <span>Enter to send · Shift+Enter for new line</span>
                        <span id="chat-char-count">0 / 2000</span>
                    </div>
                </div>
                <button type="submit" class="chat-send-btn" id="chat-send-btn" disabled>Send</button>
            </form>
        </div>
    </section>
</main>
<script>
(() => {
    const csrfToken = <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const initialPeerId = <?= (int) $initialPeerId ?>;
    const emptyLabel = <?= json_encode($isAdmin ? "No verified employees available yet." : "No administrators available yet.") ?>;

    const shell = document.getElementById("chat-shell");
    const searchInput = document.getElementById("chat-search");
    const contactList = document.getElementById("chat-contact-list");
    const backBtn = document.getElementById("chat-back-btn");
    const peerAvatar = document.getElementById("chat-peer-avatar");
    const peerName = document.getElementById("chat-peer-name");
    const peerSub = document.getElementById("chat-peer-sub");
    const messagesBox = document.getElementById("chat-messages");
    const errorBox = document.getElementById("chat-error");
    const form = document.getElementById("chat-form");
    const input = document.getElementById("chat-input");
    const sendBtn = document.getElementById("chat-send-btn");
    const charCount = document.getElementById("chat-char-count");
    const navBadge = document.getElementById("nav-chat-badge") || document.getElementById("admin-chat-badge");

    let contacts = [];
    let activePeerId = 0;
    let cursor = 0;
    let renderedIds = new Set();
    let lastDateLabel = "";
    let stopped = false;
    let pollTimer = null;
    let sending = false;

    const showError = text => {
        if (!text) {
            errorBox.hidden = true;
            errorBox.textContent = "";
            return;
        }
        errorBox.textContent = text;
        errorBox.hidden = false;
    };

    const getInitials = name => {
        const parts = String(name || "").trim().split(/\s+/).filter(Boolean).slice(0, 2);
        return parts.map(p => p[0].toUpperCase()).join("") || "U";
    };

    const parseSqlDate = raw => {
        if (!raw) return null;
        const normalized = String(raw).replace(" ", "T");
        const date = new Date(normalized);
        return Number.isNaN(date.getTime()) ? null : date;
    };

    const formatClock = raw => {
        const date = parseSqlDate(raw);
        if (!date) return "";
        return date.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
    };

    const formatDateLabel = raw => {
        const date = parseSqlDate(raw);
        if (!date) return "";
        const today = new Date();
        const yesterday = new Date();
        yesterday.setDate(today.getDate() - 1);
        if (date.toDateString() === today.toDateString()) return "Today";
        if (date.toDateString() === yesterday.toDateString()) return "Yesterday";
        return date.toLocaleDateString([], { day: "numeric", month: "short", year: "numeric" });
    };

    const renderContacts = () => {
        const query = searchInput.value.trim().toLowerCase();
        const filtered = contacts.filter(c =>
            !query || c.name.toLowerCase().includes(query) || c.username.toLowerCase().includes(query)
        );
        contactList.innerHTML = "";
        if (filtered.length === 0) {
            const empty = document.createElement("div");
            empty.className = "chat-empty-contacts";
            empty.textContent = contacts.length === 0 ? emptyLabel : "No contacts match your search.";
            contactList.appendChild(empty);
            return;
        }

        for (const contact of filtered) {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "chat-contact" + (contact.id === activePeerId ? " is-active" : "");
            btn.setAttribute("role", "option");
            btn.setAttribute("aria-selected", String(contact.id === activePeerId));

            const avatar = document.createElement("span");
            avatar.className = "chat-avatar";
            avatar.setAttribute("aria-hidden", "true");
            avatar.textContent = getInitials(contact.name);

            const meta = document.createElement("span");
            meta.className = "chat-contact-meta";

            const top = document.createElement("span");
            top.className = "chat-contact-top";
            const nameEl = document.createElement("span");
            nameEl.className = "chat-contact-name";
            nameEl.textContent = contact.name;
            const timeEl = document.createElement("span");
            timeEl.className = "chat-contact-time";
            timeEl.textContent = contact.last_time ? formatClock(contact.last_time) : "";
            top.append(nameEl, timeEl);

            const bottom = document.createElement("span");
            bottom.className = "chat-contact-bottom";
            const preview = document.createElement("span");
            preview.className = "chat-contact-preview";
            preview.textContent = contact.last_message || ("@" + contact.username + " · No messages yet");
            bottom.appendChild(preview);

            if (contact.unread_count > 0 && contact.id !== activePeerId) {
                const badge = document.createElement("span");
                badge.className = "chat-unread-pill";
                badge.textContent = contact.unread_count > 99 ? "99+" : String(contact.unread_count);
                bottom.appendChild(badge);
            }

            meta.append(top, bottom);
            btn.append(avatar, meta);
            btn.addEventListener("click", () => selectPeer(contact.id));
            contactList.appendChild(btn);
        }
    };

    const appendMessage = (msg, forceScroll = false) => {
        if (renderedIds.has(msg.id)) return;
        const nearBottom = messagesBox.scrollHeight - messagesBox.scrollTop - messagesBox.clientHeight < 120;

        if (renderedIds.size === 0) {
            messagesBox.innerHTML = "";
        }

        const label = formatDateLabel(msg.created_at);
        if (label && label !== lastDateLabel) {
            const divider = document.createElement("div");
            divider.className = "chat-date-divider";
            divider.textContent = label;
            messagesBox.appendChild(divider);
            lastDateLabel = label;
        }

        const row = document.createElement("div");
        row.className = "chat-bubble-row " + (msg.is_mine ? "is-mine" : "is-theirs");
        row.dataset.msgId = String(msg.id);

        const bubble = document.createElement("div");
        bubble.className = "chat-bubble";
        bubble.textContent = msg.body;

        const meta = document.createElement("div");
        meta.className = "chat-meta";
        const time = document.createElement("span");
        time.textContent = formatClock(msg.created_at);
        meta.appendChild(time);
        if (msg.is_mine) {
            const status = document.createElement("span");
            status.className = "read-state";
            status.textContent = msg.read_at ? "Read" : "Sent";
            meta.appendChild(status);
        }

        row.append(bubble, meta);
        messagesBox.appendChild(row);
        renderedIds.add(msg.id);

        if (forceScroll || nearBottom) {
            messagesBox.scrollTop = messagesBox.scrollHeight;
        }
    };

    const applyReadStates = readIds => {
        if (!Array.isArray(readIds)) return;
        const readSet = new Set(readIds);
        messagesBox.querySelectorAll(".chat-bubble-row.is-mine").forEach(row => {
            const id = Number.parseInt(row.dataset.msgId || "0", 10);
            if (readSet.has(id)) {
                const state = row.querySelector(".read-state");
                if (state) state.textContent = "Read";
            }
        });
    };

    const stopPolling = message => {
        stopped = true;
        if (pollTimer) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }
        input.disabled = true;
        sendBtn.disabled = true;
        showError(message);
    };

    const loadContacts = async () => {
        const res = await fetch("chat_api.php?action=contacts", {
            headers: { "Accept": "application/json" },
            cache: "no-store"
        });
        if (res.status === 401 || res.status === 403) {
            stopPolling("Your session has expired. Please refresh and log in again.");
            return false;
        }
        if (!res.ok) throw new Error("Failed to load contacts");
        const data = await res.json();
        contacts = Array.isArray(data.contacts) ? data.contacts : [];
        if (navBadge && Number.isInteger(data.total_unread)) {
            navBadge.textContent = String(data.total_unread);
        }
        renderContacts();
        return true;
    };

    const loadMessages = async (peerId, initial = false) => {
        const res = await fetch(
            "chat_api.php?action=messages&peer_id=" + encodeURIComponent(peerId) + "&after=" + encodeURIComponent(initial ? 0 : cursor),
            { headers: { "Accept": "application/json" }, cache: "no-store" }
        );
        if (res.status === 401 || res.status === 403) {
            stopPolling("Your session has expired or this chat is unavailable. Please refresh.");
            return;
        }
        if (!res.ok) throw new Error("Failed to load messages");
        const data = await res.json();
        if (peerId !== activePeerId) return;

        if (data.peer) {
            peerAvatar.hidden = false;
            peerAvatar.textContent = getInitials(data.peer.name);
            peerName.textContent = data.peer.name;
            peerSub.textContent = "@" + data.peer.username + " · " + (data.peer.role === "admin" ? "Administrator" : "Employee");
        }

        if (initial && (!Array.isArray(data.messages) || data.messages.length === 0)) {
            messagesBox.innerHTML = "";
            const empty = document.createElement("div");
            empty.className = "chat-placeholder";
            const inner = document.createElement("div");
            const title = document.createElement("strong");
            title.textContent = "No messages yet";
            inner.append(title, document.createTextNode("Say hello to start the conversation."));
            empty.appendChild(inner);
            messagesBox.appendChild(empty);
        } else if (Array.isArray(data.messages)) {
            for (const msg of data.messages) {
                appendMessage(msg, initial);
            }
        }
        applyReadStates(data.read_ids);
        if (Number.isInteger(data.cursor)) cursor = Math.max(cursor, data.cursor);
    };

    const selectPeer = async peerId => {
        if (stopped) return;
        activePeerId = peerId;
        cursor = 0;
        renderedIds = new Set();
        lastDateLabel = "";
        showError("");
        shell.classList.add("is-chat-open");
        input.disabled = false;
        sendBtn.disabled = false;
        renderContacts();

        try {
            await loadMessages(peerId, true);
            await loadContacts();
            input.focus();
        } catch (err) {
            showError("Could not load messages right now. Retrying automatically...");
        }
    };

    const sendMessage = async () => {
        if (stopped || sending || !activePeerId) return;
        const body = input.value.trim();
        if (!body) return;
        sending = true;
        sendBtn.disabled = true;
        showError("");

        try {
            const formData = new FormData();
            formData.append("action", "send");
            formData.append("peer_id", String(activePeerId));
            formData.append("body", body);
            formData.append("csrf_token", csrfToken);

            const res = await fetch("chat_api.php", {
                method: "POST",
                body: formData,
                headers: { "Accept": "application/json" }
            });
            const data = await res.json().catch(() => ({}));
            if (res.status === 401) {
                stopPolling("Your session has expired. Please refresh and log in again.");
                return;
            }
            if (!res.ok) {
                showError(data.error || "Could not send your message.");
                return;
            }
            input.value = "";
            input.style.height = "auto";
            charCount.textContent = "0 / 2000";
            if (data.message) {
                appendMessage(data.message, true);
                cursor = Math.max(cursor, data.message.id);
            }
            await loadContacts();
        } catch (err) {
            showError("Network error while sending message. Please try again.");
        } finally {
            sending = false;
            if (!stopped && activePeerId) sendBtn.disabled = false;
        }
    };

    const poll = async () => {
        if (stopped) return;
        try {
            const ok = await loadContacts();
            if (ok && activePeerId) {
                await loadMessages(activePeerId, false);
            }
        } catch (err) {
            // Keep polling quietly after transient hiccups.
        }
        if (!stopped) {
            pollTimer = window.setTimeout(poll, 4000);
        }
    };

    searchInput.addEventListener("input", renderContacts);
    backBtn.addEventListener("click", () => shell.classList.remove("is-chat-open"));
    input.addEventListener("input", () => {
        input.style.height = "auto";
        input.style.height = Math.min(130, input.scrollHeight) + "px";
        charCount.textContent = input.value.length + " / 2000";
    });
    input.addEventListener("keydown", event => {
        if (event.key === "Enter" && !event.shiftKey) {
            event.preventDefault();
            sendMessage();
        }
    });
    form.addEventListener("submit", event => {
        event.preventDefault();
        sendMessage();
    });

    (async () => {
        try {
            const ok = await loadContacts();
            if (!ok) return;
            const preferred = initialPeerId && contacts.some(c => c.id === initialPeerId)
                ? initialPeerId
                : (contacts[0] ? contacts[0].id : 0);
            if (preferred) {
                await selectPeer(preferred);
            }
        } catch (err) {
            showError("Chat is temporarily unavailable. Please try again shortly.");
        }
        if (!stopped) {
            pollTimer = window.setTimeout(poll, 4000);
        }
    })();
})();
</script>
</body>
</html>
<?php
$conn->close();
