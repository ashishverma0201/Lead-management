USE demo;

CREATE TABLE IF NOT EXISTS customer_inquiries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(32) NOT NULL UNIQUE,
    title VARCHAR(255) NOT NULL,
    category VARCHAR(100) NOT NULL DEFAULT 'General Inquiry',
    timeline VARCHAR(100) NOT NULL DEFAULT '2-3 weeks',
    budget VARCHAR(100) NOT NULL DEFAULT 'To be discussed',
    description TEXT NOT NULL,
    status ENUM('Received', 'In Review', 'Contacted', 'Completed') NOT NULL DEFAULT 'Received',
    latest_update TEXT NOT NULL,
    action_prompt TEXT DEFAULT NULL,
    action_due_date VARCHAR(40) DEFAULT NULL,
    action_completed TINYINT(1) NOT NULL DEFAULT 0,
    action_response TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_customer_inquiries_customer_status (customer_id, status),
    CONSTRAINT fk_customer_inquiries_customer
        FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inquiry_updates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    inquiry_id BIGINT UNSIGNED NOT NULL,
    author_type ENUM('team', 'customer') NOT NULL DEFAULT 'team',
    author_name VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_inquiry_updates_inquiry_created (inquiry_id, created_at),
    CONSTRAINT fk_inquiry_updates_inquiry
        FOREIGN KEY (inquiry_id) REFERENCES customer_inquiries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
