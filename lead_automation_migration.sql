USE demo;

CREATE TABLE IF NOT EXISTS lead_automation_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    max_active_leads TINYINT UNSIGNED NOT NULL DEFAULT 4,
    duplicate_check_enabled TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO lead_automation_settings (id, max_active_leads, duplicate_check_enabled)
VALUES (1, 4, 1);

CREATE TABLE IF NOT EXISTS lead_automation_control (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO lead_automation_control (id, is_enabled) VALUES (1, 1);

CREATE TABLE IF NOT EXISTS lead_automation_agent_status (
    employee_id INT(10) UNSIGNED NOT NULL PRIMARY KEY,
    is_available TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_lead_automation_agent_employee
        FOREIGN KEY (employee_id) REFERENCES signup(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lead_automation_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    lead_id INT NULL DEFAULT NULL,
    actor_id INT(10) UNSIGNED NULL DEFAULT NULL,
    event_type VARCHAR(32) NOT NULL,
    detail TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_lead_automation_logs_created (created_at),
    INDEX idx_lead_automation_logs_lead (lead_id),
    CONSTRAINT fk_lead_automation_log_lead
        FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE SET NULL,
    CONSTRAINT fk_lead_automation_log_actor
        FOREIGN KEY (actor_id) REFERENCES signup(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
