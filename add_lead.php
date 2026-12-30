<?php
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = !empty($_SERVER["HTTPS"]) && strtolower($_SERVER["HTTPS"]) !== "off";
    session_set_cookie_params([
        "lifetime" => 0,
        "path" => "/",
        "secure" => $isHttps,
        "httponly" => true,
        "samesite" => "Lax",
    ]);
    session_start();
}
if (($_SESSION["role"] ?? null) === "admin") {
    require_once __DIR__ . "/admin_auth.php";
} else {
    require_once __DIR__ . "/auth_check.php";
}
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/lead_mailer.php";
require_once __DIR__ . "/lead_automation.php";
require_once __DIR__ . "/audit_log.php";

$role = $_SESSION["role"] ?? "";
if (!in_array($role, ["admin", "user"], true)) {
    header("Location: login.html");
    exit();
}

$conn = db_connect();
$userId = (int) $_SESSION["user_id"];
$csrfToken = $_SESSION["csrf_token"] ?? bin2hex(random_bytes(32));
$_SESSION["csrf_token"] = $csrfToken;
$formError = "";
$leadInput = ["name" => "", "email" => "", "phone" => "", "company" => "", "interest" => "", "details" => "", "source" => "Phone Call", "temperature" => "Warm", "assigned_to" => ""];
$leadSources = ["Phone Call", "WhatsApp", "Website", "Ads", "Other"];
$leadTemperatures = ["Hot", "Warm", "Cold"];

if ($role === "admin") {
    $employeeStatement = $conn->prepare("SELECT id, name FROM signup WHERE role = 'user' AND is_verified = 1 ORDER BY name");
    $employeeStatement->execute();
    $employees = $employeeStatement->get_result()->fetch_all(MYSQLI_ASSOC);
    $employeeStatement->close();
} else {
    $employees = [];
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $postedToken = $_POST["csrf_token"] ?? "";
    if (!is_string($postedToken) || !hash_equals($csrfToken, $postedToken)) {
        $formError = "Your session token expired. Refresh the page and try again.";
    } else {
        foreach ($leadInput as $field => $_) {
            $leadInput[$field] = isset($_POST[$field]) && is_string($_POST[$field]) ? trim($_POST[$field]) : "";
        }

        $name = $leadInput["name"];
        $email = $leadInput["email"];
        $phone = $leadInput["phone"];
        $company = $leadInput["company"];
        $interest = $leadInput["interest"];
        $details = $leadInput["details"];
        $source = $leadInput["source"];
        $temperature = $leadInput["temperature"];
        $assignedTo = $role === "user" ? $userId : null;

        if ($name === "" || mb_strlen($name, "UTF-8") > 100 ||
            ($email !== "" && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email, "UTF-8") > 255)) ||
            mb_strlen($phone, "UTF-8") > 30 || mb_strlen($company, "UTF-8") > 150 ||
            $interest === "" || mb_strlen($interest, "UTF-8") > 100 || mb_strlen($details, "UTF-8") > 2000 ||
            !in_array($source, $leadSources, true) || !in_array($temperature, $leadTemperatures, true)) {
            $formError = "Check the lead details. Name and interest are required; email, phone, company, and notes must fit their limits.";
        } elseif ($role === "admin" && $leadInput["assigned_to"] !== "") {
            $employeeId = filter_var($leadInput["assigned_to"], FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
            if ($employeeId === false) {
                $formError = "Select a valid employee or leave the lead unassigned.";
            } else {
                $employeeCheck = $conn->prepare("SELECT id FROM signup WHERE id = ? AND role = 'user' AND is_verified = 1");
                $employeeCheck->bind_param("i", $employeeId);
                $employeeCheck->execute();
                $employeeExists = $employeeCheck->get_result()->num_rows === 1;
                $employeeCheck->close();
                if ($employeeExists) {
                    $assignedTo = $employeeId;
                } else {
                    $formError = "Select a valid employee or leave the lead unassigned.";
                }
            }
        }

        if ($formError === "") {
            try {
                $conn->begin_transaction();
                $statement = $conn->prepare(
                    "INSERT INTO leads (name, email, phone, company, interest, details, source, temperature, assigned_to)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $statement->bind_param("ssssssssi", $name, $email, $phone, $company, $interest, $details, $source, $temperature, $assignedTo);
                $statement->execute();
                $leadId = $conn->insert_id;
                $statement->close();
                if ($assignedTo !== null) {
                    $eventStatement = $conn->prepare("INSERT INTO lead_assignment_events (lead_id, employee_id) VALUES (?, ?)");
                    $eventStatement->bind_param("ii", $leadId, $assignedTo);
                    $eventStatement->execute();
                    $eventStatement->close();
                }
                $conn->commit();

                $leadData = [
                    "id" => (int) $leadId,
                    "name" => $name,
                    "email" => $email,
                    "phone" => $phone,
                    "company" => $company,
                    "interest" => $interest,
                    "details" => $details,
                    "source" => $source,
                    "temperature" => $temperature,
                ];

                $actorName = "Team Member";
                $actorStmt = $conn->prepare("SELECT name FROM signup WHERE id = ?");
                $actorStmt->bind_param("i", $userId);
                $actorStmt->execute();
                $actorRow = $actorStmt->get_result()->fetch_assoc();
                $actorStmt->close();
                if ($actorRow && $actorRow["name"] !== "") {
                    $actorName = $actorRow["name"];
                }

                if ($role === "user") {
                    lead_notify_admins_new_lead($conn, $leadData, "Added manually by " . $actorName);
                } elseif ($role === "admin" && $assignedTo !== null) {
                    lead_notify_employee_assigned($conn, (int) $assignedTo, $leadData, $actorName);
                    $empNameStmt = $conn->prepare("SELECT name FROM signup WHERE id = ?");
                    $empNameStmt->bind_param("i", $assignedTo);
                    $empNameStmt->execute();
                    $empRow = $empNameStmt->get_result()->fetch_assoc();
                    $empNameStmt->close();
                    if ($empRow && $empRow["name"] !== "") {
                        customer_notify_agent_assigned($leadData, (string) $empRow["name"]);
                    }
                }

                audit_log(
                    $conn,
                    "lead_created",
                    "lead",
                    (int) $leadId,
                    $name,
                    null,
                    "Created",
                    "Interest: " . $interest . " · Source: " . $source . " · Temp: " . $temperature,
                    $userId,
                    $actorName,
                    $role
                );
                lead_automation_process_queue_if_enabled($conn, $role === "admin" ? $userId : null, $actorName);

                header("Location: " . ($role === "admin" ? "admin_dashboard.php" : "employee_dashboard.php") . "?notice=created");
                exit();
            } catch (mysqli_sql_exception $error) {
                $conn->rollback();
                error_log("Manual lead creation failed: " . $error->getMessage());
                $formError = "The lead could not be saved. Please try again.";
            }
        }
    }
}

function add_lead_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Lead | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261230">
    <style>
        body.add-lead-page { background: #f5f3ff; }
        .add-lead-main { padding: 38px 0 64px; }
        .add-lead-heading { margin-bottom: 24px; padding: 25px 30px; border-radius: 18px; color: #fff; background: linear-gradient(120deg, #312e81, #6d28d9 65%, #a855f7); box-shadow: 0 16px 34px rgba(76, 29, 149, .15); }
        .add-lead-heading h1 { margin: 5px 0 7px; color: #fff; font-size: 2.35rem; }
        .add-lead-heading p { margin: 0; color: #ede9fe; }
        .add-lead-eyebrow { color: #c4b5fd; font-size: .75rem; font-weight: 800; letter-spacing: .13em; text-transform: uppercase; }
        .add-lead-card { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; padding: 24px; border: 1px solid #e7e5f4; border-top: 4px solid #8b5cf6; border-radius: 14px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .06); }
        .add-lead-card label { color: #4338a5; }
        .add-lead-card textarea { min-height: 130px; }
        .add-lead-full { grid-column: 1 / -1; }
        .add-lead-card input:focus,.add-lead-card select:focus,.add-lead-card textarea:focus { outline: 3px solid #ddd6fe; border-color: #8b5cf6; }
        .add-lead-page .button { background: #6d28d9; }
        .add-lead-page .button:hover { background: #5b21b6; }
        .add-lead-error { margin: 16px 0; padding: 12px 16px; border: 1px solid #fecaca; border-radius: 10px; color: #b91c1c; background: #fef2f2; }
        @media(max-width:600px) { .add-lead-heading { padding: 22px; } .add-lead-heading h1 { font-size: 2rem; } .add-lead-card { grid-template-columns: 1fr; padding: 18px; } .add-lead-full { grid-column: auto; } }
    </style>
</head>
<body class="<?= $role === "admin" ? "admin-layout " : "" ?>add-lead-page">
<?php if ($role === "admin"): ?>
    <?php require __DIR__ . "/admin_nav.php"; ?>
<?php else: ?>
    <header>
        <nav class="nav wrap" aria-label="Employee navigation">
            <a class="brand" href="employee_dashboard.php">Speed <span>Technolabs</span></a>
            <div class="links">
                <a href="employee_dashboard.php">Employee Dashboard</a>
                <a class="active" href="add_lead.php">Add Lead</a>
                <a href="chat.php">Chat</a>
                <form class="nav-logout-form" action="logout.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= add_lead_h($csrfToken) ?>">
                    <button class="nav-logout-button" type="submit">Log Out</button>
                </form>
            </div>
        </nav>
    </header>
<?php endif; ?>
<main class="wrap add-lead-main">
    <div class="add-lead-heading">
        <div class="add-lead-eyebrow">Manual entry</div>
        <h1>Add Lead</h1>
        <p>Save the contact details and call notes. Email, phone, and company are optional.</p>
    </div>
    <?php if ($formError !== ""): ?><p class="add-lead-error" role="alert"><?= add_lead_h($formError) ?></p><?php endif; ?>
    <form class="add-lead-card" method="post">
        <input type="hidden" name="csrf_token" value="<?= add_lead_h($csrfToken) ?>">
        <div>
            <label for="lead-name">Contact name *</label>
            <input id="lead-name" name="name" maxlength="100" value="<?= add_lead_h($leadInput["name"]) ?>" required>
        </div>
        <div>
            <label for="lead-interest">Product or service interest *</label>
            <input id="lead-interest" name="interest" maxlength="100" value="<?= add_lead_h($leadInput["interest"]) ?>" required>
        </div>
        <div>
            <label for="lead-phone">Phone</label>
            <input id="lead-phone" name="phone" type="tel" maxlength="30" value="<?= add_lead_h($leadInput["phone"]) ?>">
        </div>
        <div>
            <label for="lead-email">Email</label>
            <input id="lead-email" name="email" type="email" maxlength="255" value="<?= add_lead_h($leadInput["email"]) ?>">
        </div>
        <div>
            <label for="lead-company">Company</label>
            <input id="lead-company" name="company" maxlength="150" value="<?= add_lead_h($leadInput["company"]) ?>">
        </div>
        <div>
            <label for="lead-source">Lead source *</label>
            <select id="lead-source" name="source" required>
                <?php foreach ($leadSources as $sourceOption): ?>
                    <option value="<?= add_lead_h($sourceOption) ?>" <?= $leadInput["source"] === $sourceOption ? "selected" : "" ?>><?= add_lead_h($sourceOption) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="lead-temperature">Lead temperature *</label>
            <select id="lead-temperature" name="temperature" required>
                <?php foreach ($leadTemperatures as $temperatureOption): ?>
                    <option value="<?= add_lead_h($temperatureOption) ?>" <?= $leadInput["temperature"] === $temperatureOption ? "selected" : "" ?>><?= add_lead_h($temperatureOption) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($role === "admin"): ?>
            <div>
                <label for="lead-assignee">Assign to</label>
                <select id="lead-assignee" name="assigned_to">
                    <option value="">Unassigned</option>
                    <?php foreach ($employees as $employee): ?>
                        <option value="<?= (int) $employee["id"] ?>" <?= $leadInput["assigned_to"] === (string) $employee["id"] ? "selected" : "" ?>><?= add_lead_h($employee["name"]) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div class="add-lead-full">
            <label for="lead-details">Call notes</label>
            <textarea id="lead-details" name="details" maxlength="2000" placeholder="What was discussed? Add follow-up details."><?= add_lead_h($leadInput["details"]) ?></textarea>
        </div>
        <div class="add-lead-full"><button class="button" type="submit">Save Lead</button></div>
    </form>
</main>
</body>
</html>
