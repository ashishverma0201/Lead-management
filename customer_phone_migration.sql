USE demo;

ALTER TABLE `customers`
  ADD COLUMN `phone` VARCHAR(30) DEFAULT NULL AFTER `email`;
