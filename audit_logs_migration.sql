USE demo;

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    actor_id INT(10) UNSIGNED NULL,
    actor_name VARCHAR(255) NOT NULL DEFAULT 'System',
    actor_role VARCHAR(20) NOT NULL DEFAULT 'system',
    action VARCHAR(64) NOT NULL,
    entity_type VARCHAR(32) NOT NULL,
    entity_id INT UNSIGNED NULL,
    target_label VARCHAR(255) NOT NULL DEFAULT '',
    old_value VARCHAR(255) NULL DEFAULT NULL,
    new_value VARCHAR(255) NULL DEFAULT NULL,
    details VARCHAR(500) NOT NULL DEFAULT '',
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_created (created_at),
    INDEX idx_audit_entity (entity_type, entity_id),
    INDEX idx_audit_action (action),
    CONSTRAINT fk_audit_actor
        FOREIGN KEY (actor_id) REFERENCES signup(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
