USE demo;

ALTER TABLE customer_inquiries
    ADD COLUMN IF NOT EXISTS lead_id INT NULL DEFAULT NULL AFTER customer_id,
    ADD COLUMN IF NOT EXISTS assigned_employee_id INT(10) UNSIGNED NULL DEFAULT NULL AFTER status,
    ADD COLUMN IF NOT EXISTS assigned_employee_name VARCHAR(255) NULL DEFAULT NULL AFTER assigned_employee_id,
    ADD INDEX idx_customer_inquiries_lead_id (lead_id),
    ADD INDEX idx_customer_inquiries_agent (assigned_employee_id);

CREATE TABLE IF NOT EXISTS customer_agent_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    customer_id BIGINT UNSIGNED NOT NULL,
    employee_id INT(10) UNSIGNED NOT NULL,
    sender_role ENUM('customer', 'employee', 'admin') NOT NULL,
    sender_name VARCHAR(255) NOT NULL,
    body TEXT NOT NULL,
    read_by_customer TINYINT(1) NOT NULL DEFAULT 0,
    read_by_staff TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cam_inquiry_id (inquiry_id, id),
    INDEX idx_cam_customer_unread (customer_id, read_by_customer),
    INDEX idx_cam_employee_unread (employee_id, read_by_staff),
    CONSTRAINT fk_cam_inquiry
        FOREIGN KEY (inquiry_id) REFERENCES customer_inquiries(id) ON DELETE CASCADE,
    CONSTRAINT fk_cam_customer
        FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE,
    CONSTRAINT fk_cam_employee
        FOREIGN KEY (employee_id) REFERENCES signup(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
