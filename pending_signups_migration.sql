USE demo;

CREATE TABLE IF NOT EXISTS pending_signups (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    username VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    password VARCHAR(255) NOT NULL,
    verification_token VARCHAR(64) NULL DEFAULT NULL,
    token_expires_at DATETIME NULL DEFAULT NULL,
    is_email_verified TINYINT(1) NOT NULL DEFAULT 0,
    verified_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pending_username (username),
    UNIQUE KEY uq_pending_email (email),
    INDEX idx_pending_token (verification_token),
    INDEX idx_pending_verified (is_email_verified, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
