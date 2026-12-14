-- ============================================================================
-- HARSHVIK GROUP - Migration 002: Dedicated OAuth Accounts Table
-- Strictly additive. Compatible with MySQL 8.0+ / Hostinger phpMyAdmin.
-- Preserves existing users table, IDs, roles, OTP records, and subscriptions.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `oauth_accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `provider` VARCHAR(32) NOT NULL DEFAULT 'google',
  `provider_user_id` VARCHAR(128) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `email_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `full_name` VARCHAR(120) NULL,
  `avatar_url` VARCHAR(512) NULL,
  `last_login_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_oauth_provider_uid` (`provider`, `provider_user_id`),
  UNIQUE KEY `uniq_oauth_user_provider` (`user_id`, `provider`),
  INDEX `idx_oauth_email` (`provider`, `email`),
  CONSTRAINT `fk_oauth_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
