-- Import this file into the project's MySQL database.
-- Customer accounts are kept separate from admin and employee accounts.
CREATE TABLE IF NOT EXISTS `customers` (
  `customer_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(254) NOT NULL,
  `phone` VARCHAR(30) DEFAULT NULL,
  `account_type` ENUM('individual', 'company') NOT NULL DEFAULT 'individual',
  `company_name` VARCHAR(150) DEFAULT NULL,
  `profile_image_path` VARCHAR(255) DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `email_verified_at` DATETIME DEFAULT NULL,
  `email_verification_token_hash` CHAR(64) DEFAULT NULL,
  `email_verification_expires_at` DATETIME DEFAULT NULL,
  `email_verification_sent_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`customer_id`),
  UNIQUE KEY `uq_customers_email` (`email`),
  UNIQUE KEY `uq_customers_verification_token_hash` (`email_verification_token_hash`),
  KEY `idx_customers_email_verified_at` (`email_verified_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
