-- ============================================================================
-- HARSHVIK GROUP - Migration 003: Access Control, Temporary Free Mode & Rules
-- Strictly additive & reversible. Compatible with MySQL 8.0+ / Hostinger phpMyAdmin.
-- Preserves all existing users, plans, subscriptions, credits, and payments.
-- ============================================================================

-- 1. Global Access Mode & Temporary Free Mode Master Policy
CREATE TABLE IF NOT EXISTS `access_policies` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `policy_key` VARCHAR(64) NOT NULL UNIQUE,
  `global_mode` ENUM('free_for_everyone', 'paid_for_everyone', 'mixed', 'custom', 'maintenance') NOT NULL DEFAULT 'paid_for_everyone',
  `temporary_free_mode` TINYINT(1) NOT NULL DEFAULT 0,
  `temp_free_scope` ENUM(
    'everyone',
    'selected_users',
    'new_users',
    'existing_users',
    'active_subscribers',
    'expired_subscribers',
    'selected_roles',
    'selected_groups'
  ) NOT NULL DEFAULT 'everyone',
  `previous_mode` VARCHAR(32) NOT NULL DEFAULT 'paid_for_everyone',
  `scope_config_json` JSON NULL,
  `maintenance_message` VARCHAR(500) NULL,
  `starts_at` DATETIME NULL,
  `expires_at` DATETIME NULL,
  `auto_restore_paid` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_by_admin_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. User Groups & Membership (for Group-Level Free / Paid / Trial Rules)
CREATE TABLE IF NOT EXISTS `user_groups` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(64) NOT NULL UNIQUE,
  `name` VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_group_members` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `added_by_admin_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_group_user` (`group_id`, `user_id`),
  INDEX `idx_ugm_user` (`user_id`),
  CONSTRAINT `fk_ugm_group` FOREIGN KEY (`group_id`) REFERENCES `user_groups` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ugm_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Unified Time-Bound Access Rules (User / Group / Role / Feature Overrides)
CREATE TABLE IF NOT EXISTS `access_rules` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `target_type` ENUM('user', 'group', 'role', 'feature') NOT NULL,
  `target_id` VARCHAR(64) NOT NULL,
  `feature_key` VARCHAR(64) NOT NULL DEFAULT '*',
  `access_mode` ENUM(
    'free',
    'paid',
    'trial',
    'lifetime_free',
    'temp_free',
    'disabled',
    'free_for_everyone',
    'paid_for_everyone',
    'free_selected_users',
    'paid_selected_users',
    'custom'
  ) NOT NULL,
  `custom_price_inr` DECIMAL(10, 2) NULL,
  `discount_percent` DECIMAL(5, 2) NULL,
  `starts_at` DATETIME NULL,
  `expires_at` DATETIME NULL,
  `is_lifetime` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `reason` VARCHAR(255) NULL,
  `created_by_admin_id` BIGINT UNSIGNED NULL,
  `revoked_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_ar_lookup` (`target_type`, `target_id`, `feature_key`, `is_active`),
  INDEX `idx_ar_window` (`starts_at`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Dedicated Access & Pricing Change Audit Logs (Previous vs New Values)
CREATE TABLE IF NOT EXISTS `access_change_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_user_id` BIGINT UNSIGNED NULL,
  `action` VARCHAR(96) NOT NULL,
  `scope_type` VARCHAR(32) NOT NULL,
  `scope_id` VARCHAR(64) NULL,
  `previous_value_json` JSON NULL,
  `new_value_json` JSON NULL,
  `note` VARCHAR(255) NULL,
  `ip_address` VARCHAR(45) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_acl_created` (`created_at`),
  INDEX `idx_acl_scope` (`scope_type`, `scope_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Safe Additive Feature Keys (Preserves Existing 8 Features via INSERT IGNORE)
INSERT IGNORE INTO `features_catalog` (`feature_key`, `name`, `description`, `first_use_free`, `single_use_price_inr`, `promo_price_inr`, `daily_limit`, `monthly_limit`, `min_plan_slug`, `is_enabled`) VALUES
('trading_signals', 'Trading Signals', 'Curated Telegram and institutional trading signal feed', 1, 49.00, NULL, 50, 500, 'pro', 1),
('analysis_history', 'Analysis History', 'Saved chart analysis archive, bookmarks, and re-inspection', 1, 19.00, NULL, 100, 1000, 'starter', 1),
('market_intelligence', 'Market Intelligence', 'Live market quotes and economic calendar feeds', 1, 39.00, NULL, 50, 500, 'pro', 1),
('technical_indicators', 'Technical Indicators', 'SMC/ICT overlays, structure rules, and indicator guides', 1, 29.00, NULL, 50, 500, 'starter', 1),
('trading_education', 'Trading Education', 'Rule-based SMC/ICT educational playbooks and reference guides', 1, 29.00, NULL, 100, 1000, 'starter', 1),
('user_dashboard', 'User Dashboard', 'Core customer workspace and analytics summary access', 1, 0.00, NULL, NULL, NULL, NULL, 1);

-- 6. Default Reversible Global Policy Row (Temporary Free Mode ON, Paid Rules Preserved)
INSERT IGNORE INTO `access_policies` (`policy_key`, `global_mode`, `temporary_free_mode`, `temp_free_scope`, `previous_mode`, `maintenance_message`, `auto_restore_paid`)
VALUES ('default', 'free_for_everyone', 1, 'everyone', 'paid_for_everyone', 'HARSHVIK GROUP is undergoing scheduled maintenance. Please check back shortly.', 1);

INSERT INTO `website_settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('temporary_free_mode', '1', 'monetization')
ON DUPLICATE KEY UPDATE `setting_value` = '1';
