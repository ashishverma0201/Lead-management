<?php
require_once __DIR__ . "/security_headers.php";

function db_env(string $name, string $default): string
{
    $value = getenv($name);
    if (is_string($value) && $value !== "") {
        return $value;
    }

    if (function_exists("apache_getenv")) {
        $value = apache_getenv($name);
        if (is_string($value) && $value !== "") {
            return $value;
        }
    }

    $value = $_SERVER[$name] ?? "";
    return (is_string($value) && $value !== "") ? $value : $default;
}

function db_connect(): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $connection = mysqli_init();
    if ($connection === false) {
        throw new mysqli_sql_exception("Could not initialize database client.");
    }
    // Prevent LOAD DATA LOCAL INFILE attacks.
    $connection->options(MYSQLI_OPT_LOCAL_INFILE, 0);
    $dbPass = getenv("DB_PASS");
    if ($dbPass === false && function_exists("apache_getenv")) {
        $dbPass = apache_getenv("DB_PASS");
    }
    if ($dbPass === false) {
        $dbPass = isset($_SERVER["DB_PASS"]) && is_string($_SERVER["DB_PASS"]) ? $_SERVER["DB_PASS"] : "";
    }
    $connection->real_connect(
        db_env("DB_HOST", "localhost"),
        db_env("DB_USER", "root"),
        (string) $dbPass,
        db_env("DB_NAME", "demo")
    );
    $connection->set_charset("utf8mb4");
    return $connection;
}
