-- ============================================================================
-- HARSHVIK AI - Migration 001: MessageCentral VerifyNow OTP Support
-- Safe to run on existing MySQL 8.0+ / MariaDB databases before code deploy
-- ============================================================================

ALTER TABLE `otp_verifications`
  ADD COLUMN IF NOT EXISTS `provider` VARCHAR(32) NOT NULL DEFAULT 'messagecentral' AFTER `purpose`,
  ADD COLUMN IF NOT EXISTS `verification_id` VARCHAR(128) NULL AFTER `provider`,
  ADD INDEX IF NOT EXISTS `idx_otp_verification_id` (`verification_id`);
