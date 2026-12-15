-- HARSHVIK GROUP / HARSHVIK AI - Migration 007: Live Market Signals & Assistant Upgrade
-- Strictly additive & idempotent. Compatible with MySQL 8.0+ and MariaDB 10+.
-- Preserves all existing user accounts, records, analyses, signals, and payments.

SET @db := DATABASE();

-- 1. Register missing feature keys safely into features_catalog without overwriting prices/enabled flags
INSERT IGNORE INTO `features_catalog` (`feature_key`, `name`, `description`, `first_use_free`, `single_use_price_inr`, `promo_price_inr`, `daily_limit`, `monthly_limit`, `min_plan_slug`, `is_enabled`) VALUES
('trading_signals', 'Trading Signals', 'Real-time market-data signal evaluation, Telegram & Admin curated trade setups', 1, 49.00, NULL, 50, 500, 'pro', 1),
('analysis_history', 'Analysis History', 'Saved chart analysis archive, bookmarks, and re-inspection', 1, 19.00, NULL, 100, 1000, 'starter', 1),
('market_intelligence', 'Market Intelligence', 'Live market quotes and economic calendar feeds', 1, 39.00, NULL, 50, 500, 'pro', 1),
('technical_indicators', 'Technical Indicators', 'SMC/ICT overlays, structure rules, and indicator guides', 1, 29.00, NULL, 50, 500, 'starter', 1),
('trading_education', 'Trading Education', 'Rule-based SMC/ICT educational playbooks and reference guides', 1, 29.00, NULL, 100, 1000, 'starter', 1),
('user_dashboard', 'User Dashboard', 'Core customer workspace and analytics summary access', 1, 0.00, NULL, NULL, NULL, NULL, 1);

-- 2. Extend trading_signals safely for genuine market-data provenance, R:R, and lifecycle states
ALTER TABLE `trading_signals` MODIFY COLUMN `source` ENUM('manual', 'telegram', 'market_engine') NOT NULL DEFAULT 'manual';
ALTER TABLE `trading_signals` MODIFY COLUMN `trade_status` VARCHAR(24) NOT NULL DEFAULT 'active';

SELECT COUNT(*) INTO @c_sig_cls FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'signal_classification';
SET @s := IF(@c_sig_cls = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `signal_classification` VARCHAR(16) NOT NULL DEFAULT "BUY" AFTER `direction`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_sig_ez FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'entry_zone';
SET @s := IF(@c_sig_ez = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `entry_zone` VARCHAR(120) NULL AFTER `entry_price`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_sig_rr FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'risk_reward_ratio';
SET @s := IF(@c_sig_rr = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `risk_reward_ratio` VARCHAR(32) NULL AFTER `take_profit_3`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_sig_rat FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'rationale';
SET @s := IF(@c_sig_rat = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `rationale` TEXT NULL AFTER `risk_reward_ratio`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_sig_tc FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'technical_conditions_json';
SET @s := IF(@c_sig_tc = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `technical_conditions_json` TEXT NULL AFTER `rationale`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_sig_ds FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'data_source';
SET @s := IF(@c_sig_ds = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `data_source` VARCHAR(120) NULL AFTER `formatted_message`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_sig_dt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'data_timestamp';
SET @s := IF(@c_sig_dt = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `data_timestamp` DATETIME NULL AFTER `data_source`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_sig_live FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'is_live_data';
SET @s := IF(@c_sig_live = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `is_live_data` TINYINT(1) NOT NULL DEFAULT 0 AFTER `data_timestamp`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SELECT COUNT(*) INTO @c_sig_exp FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'trading_signals' AND COLUMN_NAME = 'expires_at';
SET @s := IF(@c_sig_exp = 0, 'ALTER TABLE `trading_signals` ADD COLUMN `expires_at` DATETIME NULL AFTER `trade_status`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 3. Support optional uploaded chart image attachment on assistant_messages
SELECT COUNT(*) INTO @c_ast_img FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'assistant_messages' AND COLUMN_NAME = 'attached_image_id';
SET @s := IF(@c_ast_img = 0, 'ALTER TABLE `assistant_messages` ADD COLUMN `attached_image_id` BIGINT UNSIGNED NULL AFTER `content`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
