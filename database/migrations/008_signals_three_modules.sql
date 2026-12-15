-- HARSHVIK GROUP - Migration 008: Three-Module Trading Signals Architecture
-- Strictly additive & idempotent. Compatible with MySQL 8.0+ and MariaDB 10+.
-- Preserves all existing users, analyses, journals, and historical signals.

SET @db := DATABASE();

-- 1. Authorized External Sources (Telegram Channel/Group, Telegram Bot, WhatsApp Cloud API)
CREATE TABLE IF NOT EXISTS `signal_sources` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` CHAR(36) NOT NULL UNIQUE,
  `provider` ENUM('telegram_channel', 'telegram_bot', 'whatsapp') NOT NULL,
  `source_name` VARCHAR(120) NOT NULL,
  `external_source_id` VARCHAR(128) NOT NULL,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `last_event_at` DATETIME NULL,
  `last_status` VARCHAR(32) NOT NULL DEFAULT 'awaiting_test',
  `last_error` VARCHAR(500) NULL,
  `meta_json` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sig_source` (`provider`, `external_source_id`),
  INDEX `idx_sig_source_enabled` (`provider`, `is_enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Live Message Feed (Strictly separate incoming Telegram & WhatsApp messages with deduplication)
CREATE TABLE IF NOT EXISTS `live_signal_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` CHAR(36) NOT NULL UNIQUE,
  `source_type` ENUM('telegram_channel', 'telegram_bot', 'whatsapp') NOT NULL,
  `origin_label` ENUM('TELEGRAM', 'WHATSAPP') NOT NULL,
  `source_id` BIGINT UNSIGNED NULL,
  `source_name` VARCHAR(120) NOT NULL,
  `external_chat_id` VARCHAR(128) NOT NULL DEFAULT '',
  `external_message_id` VARCHAR(128) NOT NULL DEFAULT '',
  `dedupe_key` VARCHAR(190) NOT NULL,
  `sender_name` VARCHAR(120) NULL,
  `sender_handle` VARCHAR(120) NULL,
  `message_text` MEDIUMTEXT NULL,
  `caption_text` TEXT NULL,
  `media_type` ENUM('none', 'image', 'document', 'video', 'audio') NOT NULL DEFAULT 'none',
  `media_mime` VARCHAR(96) NULL,
  `media_filename` VARCHAR(180) NULL,
  `media_local_path` VARCHAR(255) NULL,
  `external_timestamp` DATETIME NULL,
  `raw_payload_json` MEDIUMTEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_lsm_dedupe` (`dedupe_key`),
  INDEX `idx_lsm_source_time` (`source_type`, `external_timestamp`, `id`),
  INDEX `idx_lsm_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Additive Admin Publishing Columns on trading_signals
SELECT COUNT(*) INTO @c_ts_img FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'chart_image_path';
SET @s := IF(@c_ts_img = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `chart_image_path` VARCHAR(255) NULL AFTER `formatted_message`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_ts_mime FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'chart_image_mime';
SET @s := IF(@c_ts_mime = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `chart_image_mime` VARCHAR(64) NULL AFTER `chart_image_path`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_ts_pin FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'is_pinned';
SET @s := IF(@c_ts_pin = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `is_pinned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_ts_etype FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'entry_type';
SET @s := IF(@c_ts_etype = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `entry_type` VARCHAR(24) NOT NULL DEFAULT "price" AFTER `entry_zone`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_ts_ep FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'external_publish_targets_json';
SET @s := IF(@c_ts_ep = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `external_publish_targets_json` TEXT NULL AFTER `expires_at`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_ts_epr FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'external_publish_results_json';
SET @s := IF(@c_ts_epr = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `external_publish_results_json` TEXT NULL AFTER `external_publish_targets_json`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 4. Admin Signal Audit History
CREATE TABLE IF NOT EXISTS `admin_signal_audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `signal_uuid` CHAR(36) NOT NULL,
  `admin_user_id` BIGINT UNSIGNED NULL,
  `action` VARCHAR(32) NOT NULL,
  `previous_snapshot_json` MEDIUMTEXT NULL,
  `new_snapshot_json` MEDIUMTEXT NULL,
  `note` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_asa_signal` (`signal_uuid`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
