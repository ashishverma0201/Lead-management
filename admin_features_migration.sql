USE demo;

-- Run once against the existing leads table. Existing lead records are preserved.
ALTER TABLE leads
    ADD COLUMN assigned_to INT(10) UNSIGNED NULL DEFAULT NULL AFTER details,
    ADD COLUMN status ENUM('New', 'Contacted', 'Qualified', 'Converted', 'Lost')
        NOT NULL DEFAULT 'New' AFTER assigned_to,
    ADD INDEX idx_leads_assigned_to_status (assigned_to, status),
    ADD CONSTRAINT fk_leads_assigned_to
        FOREIGN KEY (assigned_to) REFERENCES signup(id) ON DELETE SET NULL;

CREATE TABLE `queries` (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_id INT(10) UNSIGNED NOT NULL,
    message TEXT NOT NULL,
    status ENUM('Pending', 'Answered') NOT NULL DEFAULT 'Pending',
    admin_reply TEXT NULL,
    answered_by INT(10) UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    answered_at TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_queries_status_created (status, created_at),
    CONSTRAINT fk_queries_employee
        FOREIGN KEY (employee_id) REFERENCES signup(id) ON DELETE CASCADE,
    CONSTRAINT fk_queries_answered_by
        FOREIGN KEY (answered_by) REFERENCES signup(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
