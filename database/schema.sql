-- ============================================================================
-- HARSHVIK AI - COMPLETE MYSQL 8.0+ DATABASE SCHEMA
-- Hostinger-compatible InnoDB / utf8mb4 schema
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. User Roles
CREATE TABLE IF NOT EXISTS `user_roles` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(32) NOT NULL UNIQUE,
  `name` VARCHAR(64) NOT NULL,
  `description` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Users (Customers & Staff references)
CREATE TABLE IF NOT EXISTS `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` CHAR(36) NOT NULL UNIQUE,
  `role_id` INT UNSIGNED NOT NULL DEFAULT 3,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(191) NULL UNIQUE,
  `phone_e164` VARCHAR(24) NULL UNIQUE,
  `phone_verified_at` DATETIME NULL,
  `email_verified_at` DATETIME NULL,
  `google_sub` VARCHAR(128) NULL UNIQUE,
  `avatar_url` VARCHAR(512) NULL,
  `password_hash` VARCHAR(255) NULL,
  `account_status` ENUM('active', 'suspended', 'deactivated') NOT NULL DEFAULT 'active',
  `daily_analysis_limit_override` INT NULL,
  `monthly_analysis_limit_override` INT NULL,
  `device_fingerprint_hash` VARCHAR(128) NULL,
  `signup_ip` VARCHAR(45) NULL,
  `last_login_at` DATETIME NULL,
  `last_login_ip` VARCHAR(45) NULL,
  `is_test_account` TINYINT(1) NOT NULL DEFAULT 0,
  `preferred_market` VARCHAR(32) NOT NULL DEFAULT 'FOREX',
  `preferred_timeframe` VARCHAR(16) NOT NULL DEFAULT '1H',
  `notification_email` TINYINT(1) NOT NULL DEFAULT 1,
  `notification_whatsapp` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_users_role` (`role_id`),
  INDEX `idx_users_status` (`account_status`),
  INDEX `idx_users_fingerprint` (`device_fingerprint_hash`),
  CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `user_roles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Admins (Separate privileged credentials & permissions)
CREATE TABLE IF NOT EXISTS `admins` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL UNIQUE,
  `admin_username` VARCHAR(64) NOT NULL UNIQUE,
  `admin_level` ENUM('super_admin', 'admin') NOT NULL DEFAULT 'admin',
  `testing_mode_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `mfa_secret` VARCHAR(128) NULL,
  `allowed_ips` TEXT NULL,
  `last_admin_action_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_admins_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Authentication Records (Sessions & OAuth Links)
CREATE TABLE IF NOT EXISTS `authentication_records` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `auth_provider` ENUM('phone_otp', 'google_oauth', 'admin_password') NOT NULL,
  `session_token_hash` CHAR(64) NOT NULL UNIQUE,
  `csrf_token` CHAR(64) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `user_agent` VARCHAR(512) NULL,
  `expires_at` DATETIME NOT NULL,
  `revoked_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_auth_user` (`user_id`),
  INDEX `idx_auth_expires` (`expires_at`),
  CONSTRAINT `fk_auth_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. OTP Verification
CREATE TABLE IF NOT EXISTS `otp_verifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `phone_e164` VARCHAR(24) NOT NULL,
  `purpose` ENUM('register', 'login', 'recovery', 'link_phone') NOT NULL,
  `provider` VARCHAR(32) NOT NULL DEFAULT 'messagecentral',
  `verification_id` VARCHAR(128) NULL,
  `otp_hash` VARCHAR(255) NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
  `resend_count` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `ip_address` VARCHAR(45) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `verified_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_otp_phone_purpose` (`phone_e164`, `purpose`),
  INDEX `idx_otp_verification_id` (`verification_id`),
  INDEX `idx_otp_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Subscription Plans (Editable from Admin Dashboard)
CREATE TABLE IF NOT EXISTS `subscription_plans` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(32) NOT NULL UNIQUE,
  `name` VARCHAR(64) NOT NULL,
  `tagline` VARCHAR(160) NULL,
  `price_inr` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
  `billing_cycle_days` INT UNSIGNED NOT NULL DEFAULT 30,
  `monthly_analysis_limit` INT UNSIGNED NOT NULL DEFAULT 10,
  `daily_analysis_limit` INT UNSIGNED NOT NULL DEFAULT 5,
  `allows_advanced_smc` TINYINT(1) NOT NULL DEFAULT 0,
  `allows_mtf` TINYINT(1) NOT NULL DEFAULT 0,
  `allows_annotations` TINYINT(1) NOT NULL DEFAULT 0,
  `allows_assistant` TINYINT(1) NOT NULL DEFAULT 0,
  `allows_journal` TINYINT(1) NOT NULL DEFAULT 0,
  `allows_scanner` TINYINT(1) NOT NULL DEFAULT 0,
  `priority_processing` TINYINT(1) NOT NULL DEFAULT 0,
  `history_retention_days` INT UNSIGNED NOT NULL DEFAULT 30,
  `features_json` JSON NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Subscriptions
CREATE TABLE IF NOT EXISTS `subscriptions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `plan_id` INT UNSIGNED NOT NULL,
  `status` ENUM('active', 'expired', 'cancelled', 'pending') NOT NULL DEFAULT 'pending',
  `gateway` ENUM('razorpay', 'admin_grant', 'promo') NOT NULL DEFAULT 'razorpay',
  `gateway_subscription_id` VARCHAR(128) NULL,
  `starts_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `cancelled_at` DATETIME NULL,
  `is_test_record` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_sub_user_status` (`user_id`, `status`),
  INDEX `idx_sub_expires` (`expires_at`),
  CONSTRAINT `fk_sub_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sub_plan` FOREIGN KEY (`plan_id`) REFERENCES `subscription_plans` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Features Catalog & Pricing (Centralized Feature Access Management)
CREATE TABLE IF NOT EXISTS `features_catalog` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `feature_key` VARCHAR(64) NOT NULL UNIQUE,
  `name` VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) NULL,
  `first_use_free` TINYINT(1) NOT NULL DEFAULT 1,
  `single_use_price_inr` DECIMAL(10, 2) NOT NULL DEFAULT 49.00,
  `promo_price_inr` DECIMAL(10, 2) NULL,
  `daily_limit` INT UNSIGNED NULL,
  `monthly_limit` INT UNSIGNED NULL,
  `min_plan_slug` VARCHAR(32) NULL,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Free Trial Records (Independent First-Time Free Tracking)
CREATE TABLE IF NOT EXISTS `free_trial_records` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `feature_key` VARCHAR(64) NOT NULL,
  `consumed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reference_entity_id` BIGINT UNSIGNED NULL,
  `ip_address` VARCHAR(45) NULL,
  `device_fingerprint_hash` VARCHAR(128) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_user_feature_trial` (`user_id`, `feature_key`),
  INDEX `idx_trial_fp_feature` (`device_fingerprint_hash`, `feature_key`),
  CONSTRAINT `fk_trial_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Feature Entitlements (Individual Paid Access Credits / Unlocks)
CREATE TABLE IF NOT EXISTS `feature_entitlements` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `feature_key` VARCHAR(64) NOT NULL,
  `entitlement_type` ENUM('single_credit', 'time_pass', 'admin_override') NOT NULL DEFAULT 'single_credit',
  `credits_remaining` INT UNSIGNED NOT NULL DEFAULT 1,
  `expires_at` DATETIME NULL,
  `source_payment_id` BIGINT UNSIGNED NULL,
  `is_test_record` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_entitlement_user_feature` (`user_id`, `feature_key`),
  CONSTRAINT `fk_entitlement_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Payments (Razorpay & Server-Side Verification)
CREATE TABLE IF NOT EXISTS `payments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `payment_type` ENUM('subscription', 'feature_purchase') NOT NULL,
  `target_slug` VARCHAR(64) NOT NULL,
  `amount_inr` DECIMAL(10, 2) NOT NULL,
  `currency` CHAR(3) NOT NULL DEFAULT 'INR',
  `gateway` VARCHAR(32) NOT NULL DEFAULT 'razorpay',
  `gateway_order_id` VARCHAR(128) NOT NULL UNIQUE,
  `gateway_payment_id` VARCHAR(128) NULL,
  `gateway_signature` VARCHAR(255) NULL,
  `status` ENUM('created', 'verified', 'failed', 'refunded') NOT NULL DEFAULT 'created',
  `webhook_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `raw_payload_json` JSON NULL,
  `is_test_record` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_payments_user` (`user_id`),
  INDEX `idx_payments_status` (`status`),
  CONSTRAINT `fk_payments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Trading Concepts (Admin ON/OFF + Validity Rules)
CREATE TABLE IF NOT EXISTS `trading_concepts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `concept_key` VARCHAR(64) NOT NULL UNIQUE,
  `category` ENUM('market_structure', 'liquidity', 'institutional', 'additional') NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `short_code` VARCHAR(24) NOT NULL,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `validity_rules` TEXT NULL,
  `annotation_color` VARCHAR(16) NOT NULL DEFAULT '#22c55e',
  `sort_order` INT NOT NULL DEFAULT 0,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. AI Instructions & Methodology Configuration
CREATE TABLE IF NOT EXISTS `ai_instructions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `config_key` VARCHAR(64) NOT NULL UNIQUE,
  `methodology_name` VARCHAR(120) NOT NULL DEFAULT 'HARSHVIK Institutional SMC / ICT',
  `system_instructions` MEDIUMTEXT NOT NULL,
  `bos_rules` TEXT NULL,
  `choch_rules` TEXT NULL,
  `ob_validity_rules` TEXT NULL,
  `fvg_rules` TEXT NULL,
  `liquidity_rules` TEXT NULL,
  `market_bias_rules` TEXT NULL,
  `output_format` ENUM('structured_json') NOT NULL DEFAULT 'structured_json',
  `response_length` ENUM('concise', 'standard', 'detailed') NOT NULL DEFAULT 'concise',
  `analysis_depth` ENUM('standard', 'deep', 'institutional') NOT NULL DEFAULT 'institutional',
  `ai_language` VARCHAR(32) NOT NULL DEFAULT 'English',
  `openai_model` VARCHAR(64) NOT NULL DEFAULT 'gpt-4o',
  `temperature` DECIMAL(3, 2) NOT NULL DEFAULT 0.15,
  `max_tokens` INT UNSIGNED NOT NULL DEFAULT 1800,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_by_admin_id` BIGINT UNSIGNED NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. Prompt Versions (Version Control & Rollback)
CREATE TABLE IF NOT EXISTS `prompt_versions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `version_tag` VARCHAR(32) NOT NULL,
  `methodology_name` VARCHAR(120) NOT NULL,
  `system_instructions` MEDIUMTEXT NOT NULL,
  `rules_snapshot_json` JSON NOT NULL,
  `enabled_concepts_json` JSON NOT NULL,
  `change_note` VARCHAR(255) NULL,
  `created_by_admin_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. Markets & Timeframes Configuration
CREATE TABLE IF NOT EXISTS `market_configs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `market_code` VARCHAR(32) NOT NULL UNIQUE,
  `market_name` VARCHAR(64) NOT NULL,
  `instruments_json` JSON NOT NULL,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `timeframe_configs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tf_code` VARCHAR(16) NOT NULL UNIQUE,
  `tf_label` VARCHAR(32) NOT NULL,
  `tf_minutes` INT UNSIGNED NOT NULL,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. Uploaded Images
CREATE TABLE IF NOT EXISTS `uploaded_images` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `original_filename` VARCHAR(255) NOT NULL,
  `stored_path` VARCHAR(512) NOT NULL,
  `mime_type` VARCHAR(64) NOT NULL,
  `file_size_bytes` INT UNSIGNED NOT NULL,
  `image_width` INT UNSIGNED NULL,
  `image_height` INT UNSIGNED NULL,
  `chart_platform` VARCHAR(32) NOT NULL DEFAULT 'TradingView',
  `sha256_hash` CHAR(64) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_img_user` (`user_id`),
  CONSTRAINT `fk_img_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. AI Analyses
CREATE TABLE IF NOT EXISTS `ai_analyses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` CHAR(36) NOT NULL UNIQUE,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `analysis_type` ENUM('single_chart', 'multi_timeframe') NOT NULL DEFAULT 'single_chart',
  `market_code` VARCHAR(32) NOT NULL,
  `instrument` VARCHAR(64) NOT NULL,
  `timeframe` VARCHAR(32) NOT NULL,
  `analysis_depth` VARCHAR(32) NOT NULL DEFAULT 'institutional',
  `primary_image_id` BIGINT UNSIGNED NULL,
  `prompt_version_id` BIGINT UNSIGNED NULL,
  `model_used` VARCHAR(64) NOT NULL,
  `status` ENUM('pending', 'completed', 'failed', 'insufficient_image') NOT NULL DEFAULT 'pending',
  `market_bias` VARCHAR(32) NULL,
  `confidence_label` VARCHAR(32) NULL,
  `tokens_input` INT UNSIGNED NOT NULL DEFAULT 0,
  `tokens_output` INT UNSIGNED NOT NULL DEFAULT 0,
  `estimated_cost_usd` DECIMAL(10, 6) NOT NULL DEFAULT 0.000000,
  `billing_mode` ENUM('admin_free', 'first_use_free', 'subscription', 'feature_credit', 'admin_test') NOT NULL DEFAULT 'first_use_free',
  `is_test_record` TINYINT(1) NOT NULL DEFAULT 0,
  `is_bookmarked` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_analyses_user` (`user_id`),
  INDEX `idx_analyses_created` (`created_at`),
  CONSTRAINT `fk_analyses_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 18. Analysis Reports (Validated JSON Output + Annotations)
CREATE TABLE IF NOT EXISTS `analysis_reports` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `analysis_id` BIGINT UNSIGNED NOT NULL UNIQUE,
  `structured_json` JSON NOT NULL,
  `annotations_json` JSON NULL,
  `mtf_breakdown_json` JSON NULL,
  `enabled_concepts_snapshot` JSON NOT NULL,
  `raw_ai_response_sanitized` MEDIUMTEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_reports_analysis` FOREIGN KEY (`analysis_id`) REFERENCES `ai_analyses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 19. AI Assistant Conversations & Messages
CREATE TABLE IF NOT EXISTS `assistant_threads` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` CHAR(36) NOT NULL UNIQUE,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(160) NOT NULL DEFAULT 'New Trading Session',
  `linked_analysis_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_thread_user` (`user_id`),
  CONSTRAINT `fk_thread_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `assistant_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `thread_id` BIGINT UNSIGNED NOT NULL,
  `role` ENUM('user', 'assistant') NOT NULL,
  `content` MEDIUMTEXT NOT NULL,
  `tokens_used` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_msg_thread` (`thread_id`),
  CONSTRAINT `fk_msg_thread` FOREIGN KEY (`thread_id`) REFERENCES `assistant_threads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. Watchlists
CREATE TABLE IF NOT EXISTS `watchlists` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `market_code` VARCHAR(32) NOT NULL,
  `instrument` VARCHAR(64) NOT NULL,
  `notes` VARCHAR(255) NULL,
  `is_favourite` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_watchlist_user_inst` (`user_id`, `market_code`, `instrument`),
  CONSTRAINT `fk_watchlist_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. Market Alerts
CREATE TABLE IF NOT EXISTS `market_alerts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `market_code` VARCHAR(32) NOT NULL,
  `instrument` VARCHAR(64) NOT NULL,
  `timeframe` VARCHAR(16) NOT NULL DEFAULT '1H',
  `alert_type` ENUM('price_above', 'price_below', 'pct_change', 'bos_event', 'choch_event', 'liquidity_sweep', 'ob_touch') NOT NULL,
  `threshold_value` DECIMAL(18, 6) NULL,
  `channels_json` JSON NOT NULL,
  `status` ENUM('active', 'triggered', 'paused') NOT NULL DEFAULT 'active',
  `last_triggered_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_alerts_user_status` (`user_id`, `status`),
  CONSTRAINT `fk_alerts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 22. Trading Journals
CREATE TABLE IF NOT EXISTS `trading_journals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `market_code` VARCHAR(32) NOT NULL,
  `instrument` VARCHAR(64) NOT NULL,
  `direction` ENUM('LONG', 'SHORT') NOT NULL,
  `timeframe` VARCHAR(16) NOT NULL,
  `entry_price` DECIMAL(18, 6) NOT NULL,
  `stop_loss` DECIMAL(18, 6) NOT NULL,
  `take_profit` DECIMAL(18, 6) NULL,
  `exit_price` DECIMAL(18, 6) NULL,
  `risk_percent` DECIMAL(5, 2) NOT NULL DEFAULT 1.00,
  `rr_achieved` DECIMAL(8, 2) NULL,
  `pnl_amount` DECIMAL(14, 2) NULL,
  `pnl_percent` DECIMAL(8, 2) NULL,
  `result` ENUM('OPEN', 'WIN', 'LOSS', 'BREAKEVEN') NOT NULL DEFAULT 'OPEN',
  `strategy` VARCHAR(80) NOT NULL DEFAULT 'SMC Order Block',
  `screenshot_image_id` BIGINT UNSIGNED NULL,
  `notes` TEXT NULL,
  `traded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_journal_user` (`user_id`),
  INDEX `idx_journal_result` (`result`),
  CONSTRAINT `fk_journal_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 23. Notifications
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `category` ENUM('system', 'alert', 'billing', 'analysis') NOT NULL DEFAULT 'system',
  `title` VARCHAR(160) NOT NULL,
  `message` TEXT NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_notif_user_read` (`user_id`, `is_read`),
  CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 24. API Usage & Cost Tracking
CREATE TABLE IF NOT EXISTS `api_usage_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NULL,
  `feature_key` VARCHAR(64) NOT NULL,
  `provider` VARCHAR(32) NOT NULL DEFAULT 'openai',
  `model` VARCHAR(64) NOT NULL,
  `prompt_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `completion_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `cost_usd` DECIMAL(10, 6) NOT NULL DEFAULT 0.000000,
  `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('success', 'error') NOT NULL DEFAULT 'success',
  `is_test_record` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_api_usage_created` (`created_at`),
  INDEX `idx_api_usage_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 25. Website Settings (CMS & Gateway Config Flags)
CREATE TABLE IF NOT EXISTS `website_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` MEDIUMTEXT NULL,
  `setting_group` VARCHAR(32) NOT NULL DEFAULT 'general',
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 26. Rate Limits (Anti-abuse for OTP, Login, AI)
CREATE TABLE IF NOT EXISTS `rate_limits` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `rate_key` VARCHAR(128) NOT NULL UNIQUE,
  `hit_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `window_expires_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  INDEX `idx_rate_expires` (`window_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 27. Audit Logs
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_user_id` BIGINT UNSIGNED NULL,
  `actor_role` VARCHAR(32) NOT NULL DEFAULT 'system',
  `action` VARCHAR(96) NOT NULL,
  `target_type` VARCHAR(64) NULL,
  `target_id` VARCHAR(64) NULL,
  `details_json` JSON NULL,
  `ip_address` VARCHAR(45) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_audit_created` (`created_at`),
  INDEX `idx_audit_actor` (`actor_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 28. Contact Inquiries
CREATE TABLE IF NOT EXISTS `contact_inquiries` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `phone` VARCHAR(24) NULL,
  `subject` VARCHAR(160) NOT NULL,
  `message` TEXT NOT NULL,
  `status` ENUM('new', 'reviewed', 'resolved') NOT NULL DEFAULT 'new',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 29. OAuth Accounts (Google Sign-In External Identities)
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

-- 30. Access Control, Temporary Free Mode & Rules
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

SET FOREIGN_KEY_CHECKS = 1;
