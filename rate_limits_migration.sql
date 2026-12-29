USE demo;

CREATE TABLE IF NOT EXISTS rate_limits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bucket VARCHAR(64) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    hit_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_rate_limits_bucket_ip_time (bucket, ip_address, hit_at),
    INDEX idx_rate_limits_time (hit_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
