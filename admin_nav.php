<?php
$navChatUnread = 0;
$navUserId = (int) ($_SESSION["user_id"] ?? 0);
if ($navUserId > 0) {
    $navUnreadStmt = $conn->prepare("SELECT COUNT(*) FROM chat_messages WHERE recipient_id = ? AND read_at IS NULL");
    $navUnreadStmt->bind_param("i", $navUserId);
    $navUnreadStmt->execute();
    $navChatUnread = (int) $navUnreadStmt->get_result()->fetch_row()[0];
    $navUnreadStmt->close();
}
$navCustomerChatUnread = 0;
if ($navUserId > 0) {
    $navCStmt = $conn->prepare("SELECT COUNT(*) FROM customer_agent_messages WHERE read_by_staff = 0 AND sender_role = 'customer'");
    $navCStmt->execute();
    $navCustomerChatUnread = (int) $navCStmt->get_result()->fetch_row()[0];
    $navCStmt->close();
}
$pendingApprovalCount = (int) $conn
    ->query("SELECT COUNT(*) FROM pending_signups WHERE is_email_verified = 1")
    ->fetch_row()[0];
$currentAdminPage = basename($_SERVER["SCRIPT_NAME"] ?? "");
$navCsrfToken = $_SESSION["csrf_token"] ?? bin2hex(random_bytes(32));
$_SESSION["csrf_token"] = $navCsrfToken;
?>
<aside class="admin-sidebar">
    <a class="admin-sidebar-brand" href="admin_dashboard.php">Speed <span>Technolabs</span></a>
    <div class="admin-sidebar-label">ADMIN MENU</div>
    <nav class="admin-sidebar-links" aria-label="Admin navigation">
        <a href="admin_dashboard.php" class="<?= $currentAdminPage === "admin_dashboard.php" ? "active" : "" ?>" <?= $currentAdminPage === "admin_dashboard.php" ? 'aria-current="page"' : "" ?>>All Leads</a>
        <a href="admin_automation.php" class="<?= $currentAdminPage === "admin_automation.php" ? "active" : "" ?>" <?= $currentAdminPage === "admin_automation.php" ? 'aria-current="page"' : "" ?>>Lead Automation</a>
        <a href="admin_analytics.php" class="<?= $currentAdminPage === "admin_analytics.php" ? "active" : "" ?>" <?= $currentAdminPage === "admin_analytics.php" ? 'aria-current="page"' : "" ?>>Analytics &amp; Reporting</a>
        <a href="add_lead.php" class="<?= $currentAdminPage === "add_lead.php" ? "active" : "" ?>" <?= $currentAdminPage === "add_lead.php" ? 'aria-current="page"' : "" ?>>Add Lead</a>
        <a href="chat.php" class="<?= $currentAdminPage === "chat.php" ? "active" : "" ?>" <?= $currentAdminPage === "chat.php" ? 'aria-current="page"' : "" ?>>Team Chat <b class="badge" id="admin-chat-badge"><?= $navChatUnread ?></b></a>
        <a href="customer_chats.php" class="<?= $currentAdminPage === "customer_chats.php" ? "active" : "" ?>" <?= $currentAdminPage === "customer_chats.php" ? 'aria-current="page"' : "" ?>>Customer Chats <b class="badge" id="admin-cchat-badge"><?= $navCustomerChatUnread ?></b></a>
        <a href="admin_team.php" class="<?= $currentAdminPage === "admin_team.php" ? "active" : "" ?>" <?= $currentAdminPage === "admin_team.php" ? 'aria-current="page"' : "" ?>>Manage Team</a>
        <a href="admin_approvals.php" class="<?= $currentAdminPage === "admin_approvals.php" ? "active" : "" ?>" <?= $currentAdminPage === "admin_approvals.php" ? 'aria-current="page"' : "" ?>>Approvals <b class="badge"><?= $pendingApprovalCount ?></b></a>
        <a href="admin_audit_log.php" class="<?= $currentAdminPage === "admin_audit_log.php" ? "active" : "" ?>" <?= $currentAdminPage === "admin_audit_log.php" ? 'aria-current="page"' : "" ?>>Audit Log</a>
    </nav>
    <form class="admin-sidebar-logout-form" action="logout.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($navCsrfToken, ENT_QUOTES, "UTF-8") ?>">
        <button class="admin-sidebar-logout" type="submit">Log Out</button>
    </form>
</aside>
