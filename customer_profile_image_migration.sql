USE demo;

ALTER TABLE `customers`
  ADD COLUMN `profile_image_path` VARCHAR(255) DEFAULT NULL AFTER `email`;
