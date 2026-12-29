<?php
require_once __DIR__ . "/auth_check.php";

if (($_SESSION["role"] ?? null) === "admin") {
    header("Location: admin_dashboard.php");
    exit();
}

if (($_SESSION["role"] ?? null) === "user") {
    header("Location: employee_dashboard.php");
    exit();
}

header("Location: login.html");
exit();
