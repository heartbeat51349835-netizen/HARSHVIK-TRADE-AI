-- ============================================================================
-- HARSHVIK AI - Migration 001: MessageCentral VerifyNow OTP Support
-- Compatible with MySQL 8.0+ and MariaDB 10.x (phpMyAdmin / CLI safe)
-- ============================================================================

SET @has_provider := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'otp_verifications' AND COLUMN_NAME = 'provider'
);
SET @sql_provider := IF(
  @has_provider = 0,
  'ALTER TABLE `otp_verifications` ADD COLUMN `provider` VARCHAR(32) NOT NULL DEFAULT ''messagecentral'' AFTER `purpose`',
  'SELECT 1'
);
PREPARE stmt_provider FROM @sql_provider;
EXECUTE stmt_provider;
DEALLOCATE PREPARE stmt_provider;

SET @has_ver_id := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'otp_verifications' AND COLUMN_NAME = 'verification_id'
);
SET @sql_ver_id := IF(
  @has_ver_id = 0,
  'ALTER TABLE `otp_verifications` ADD COLUMN `verification_id` VARCHAR(128) NULL AFTER `provider`',
  'SELECT 1'
);
PREPARE stmt_ver_id FROM @sql_ver_id;
EXECUTE stmt_ver_id;
DEALLOCATE PREPARE stmt_ver_id;

SET @has_idx := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'otp_verifications' AND INDEX_NAME = 'idx_otp_verification_id'
);
SET @sql_idx := IF(
  @has_idx = 0,
  'ALTER TABLE `otp_verifications` ADD INDEX `idx_otp_verification_id` (`verification_id`)',
  'SELECT 1'
);
PREPARE stmt_idx FROM @sql_idx;
EXECUTE stmt_idx;
DEALLOCATE PREPARE stmt_idx;
