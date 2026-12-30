USE demo;

ALTER TABLE `customers`
  ADD COLUMN `account_type` ENUM('individual', 'company') NOT NULL DEFAULT 'individual' AFTER `phone`,
  ADD COLUMN `company_name` VARCHAR(150) DEFAULT NULL AFTER `account_type`;
