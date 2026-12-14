-- HARSHVIK GROUP - Additive Migration 005: Chart Intelligence Upgrade
-- Safely adds user_question and chart_platform columns to ai_analyses for MySQL 8.0+.
-- Strictly additive; preserves all existing users, analyses, images, and records.

SET @has_user_q := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_analyses' AND COLUMN_NAME = 'user_question'
);
SET @sql_user_q := IF(@has_user_q = 0,
  'ALTER TABLE `ai_analyses` ADD COLUMN `user_question` TEXT NULL AFTER `analysis_depth`',
  'SELECT 1'
);
PREPARE stmt_user_q FROM @sql_user_q;
EXECUTE stmt_user_q;
DEALLOCATE PREPARE stmt_user_q;

SET @has_platform := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_analyses' AND COLUMN_NAME = 'chart_platform'
);
SET @sql_platform := IF(@has_platform = 0,
  'ALTER TABLE `ai_analyses` ADD COLUMN `chart_platform` VARCHAR(32) NULL AFTER `user_question`',
  'SELECT 1'
);
PREPARE stmt_platform FROM @sql_platform;
EXECUTE stmt_platform;
DEALLOCATE PREPARE stmt_platform;
