<?php

function app_config_env(string $name): string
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

    return "";
}

function app_base_url(): string
{
    $baseUrl = trim(app_config_env("APP_BASE_URL"));
    if ($baseUrl === "") {
        return "http://localhost";
    }

    $parts = parse_url($baseUrl);
    if (
        filter_var($baseUrl, FILTER_VALIDATE_URL) === false ||
        !is_array($parts) ||
        !in_array(strtolower((string) ($parts["scheme"] ?? "")), ["http", "https"], true) ||
        empty($parts["host"]) ||
        isset($parts["user"]) ||
        isset($parts["pass"]) ||
        isset($parts["query"]) ||
        isset($parts["fragment"]) ||
        preg_match('/[\x00-\x20\x7f\\\\]/', $baseUrl)
    ) {
        throw new RuntimeException("APP_BASE_URL must be an absolute HTTP(S) URL without credentials, query, or fragment.");
    }

    if (isset($parts["port"]) && ((int) $parts["port"] < 1 || (int) $parts["port"] > 65535)) {
        throw new RuntimeException("APP_BASE_URL contains an invalid port.");
    }

    return rtrim($baseUrl, "/");
}
