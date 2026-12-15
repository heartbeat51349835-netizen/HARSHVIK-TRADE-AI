-- ============================================================================
-- HARSHVIK GROUP - Notification Management & Web Push System (Additive)
-- Safe for MySQL 8.0+ & MariaDB: preserves all existing tables and rows.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `notification_campaigns` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` CHAR(36) NOT NULL,
  `event_key` VARCHAR(128) NOT NULL,
  `source` ENUM('admin_manual', 'signal_published', 'signal_updated', 'signal_closed', 'signal_cancelled') NOT NULL DEFAULT 'admin_manual',
  `target_type` ENUM('all', 'selected') NOT NULL DEFAULT 'all',
  `target_user_id` BIGINT UNSIGNED NULL,
  `title` VARCHAR(160) NOT NULL,
  `message` TEXT NOT NULL,
  `notification_type` VARCHAR(32) NOT NULL DEFAULT 'announcement',
  `destination_url` VARCHAR(255) NULL,
  `signal_uuid` CHAR(36) NULL,
  `in_app_total` INT UNSIGNED NOT NULL DEFAULT 0,
  `in_app_sent` INT UNSIGNED NOT NULL DEFAULT 0,
  `push_total` INT UNSIGNED NOT NULL DEFAULT 0,
  `push_sent` INT UNSIGNED NOT NULL DEFAULT 0,
  `push_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `push_expired` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_notif_camp_uuid` (`uuid`),
  UNIQUE KEY `uq_notif_camp_event` (`event_key`),
  INDEX `idx_notif_camp_created` (`created_at`),
  INDEX `idx_notif_camp_signal` (`signal_uuid`),
  CONSTRAINT `fk_notif_camp_target_user` FOREIGN KEY (`target_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_notif_camp_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `push_subscriptions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` CHAR(36) NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `endpoint` VARCHAR(700) NOT NULL,
  `endpoint_hash` CHAR(64) NOT NULL,
  `p256dh` VARCHAR(255) NOT NULL,
  `auth_key` VARCHAR(128) NOT NULL,
  `content_encoding` VARCHAR(32) NOT NULL DEFAULT 'aes128gcm',
  `user_agent` VARCHAR(255) NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `failure_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `last_error` VARCHAR(255) NULL,
  `expires_at` DATETIME NULL,
  `last_success_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_push_sub_uuid` (`uuid`),
  UNIQUE KEY `uq_push_sub_endpoint_hash` (`endpoint_hash`),
  INDEX `idx_push_user_active` (`user_id`, `is_active`),
  CONSTRAINT `fk_push_sub_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `push_delivery_queue` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `campaign_id` BIGINT UNSIGNED NOT NULL,
  `subscription_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `payload_json` MEDIUMTEXT NOT NULL,
  `status` ENUM('pending', 'sent', 'failed', 'expired') NOT NULL DEFAULT 'pending',
  `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `max_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 3,
  `next_retry_at` DATETIME NULL,
  `http_status` SMALLINT UNSIGNED NULL,
  `error_message` VARCHAR(255) NULL,
  `sent_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_push_queue_camp_sub` (`campaign_id`, `subscription_id`),
  INDEX `idx_push_queue_status_retry` (`status`, `next_retry_at`),
  INDEX `idx_push_queue_user` (`user_id`),
  CONSTRAINT `fk_push_queue_camp` FOREIGN KEY (`campaign_id`) REFERENCES `notification_campaigns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_push_queue_sub` FOREIGN KEY (`subscription_id`) REFERENCES `push_subscriptions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @db = DATABASE();
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'notification_type') = 0,
  'ALTER TABLE `notifications` ADD COLUMN `notification_type` VARCHAR(32) NOT NULL DEFAULT ''system'' AFTER `category`, ADD COLUMN `destination_url` VARCHAR(255) NULL AFTER `message`, ADD COLUMN `signal_uuid` CHAR(36) NULL AFTER `destination_url`, ADD COLUMN `campaign_id` BIGINT UNSIGNED NULL AFTER `signal_uuid`, ADD COLUMN `event_key` VARCHAR(128) NULL AFTER `campaign_id`, ADD UNIQUE KEY `uq_notif_user_event` (`user_id`, `event_key`)',
  'SELECT 1'
));
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
