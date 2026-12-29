USE demo;

CREATE TABLE lead_assignment_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    lead_id INT NOT NULL,
    employee_id INT(10) UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_lead_assignment_employee_event (employee_id, id),
    CONSTRAINT fk_lead_assignment_event_lead
        FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE,
    CONSTRAINT fk_lead_assignment_event_employee
        FOREIGN KEY (employee_id) REFERENCES signup(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
