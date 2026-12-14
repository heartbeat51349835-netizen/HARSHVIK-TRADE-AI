-- ============================================================================
-- HARSHVIK GROUP - Migration 004: Enable Reversible Temporary 100% Free Mode
-- Safe & reversible. Preserves all plans, prices, subscriptions, and payments.
-- ============================================================================

INSERT INTO `access_policies` (`policy_key`, `global_mode`, `temporary_free_mode`, `temp_free_scope`, `previous_mode`, `maintenance_message`, `auto_restore_paid`)
VALUES ('default', 'free_for_everyone', 1, 'everyone', 'paid_for_everyone', 'HARSHVIK GROUP is undergoing scheduled maintenance. Please check back shortly.', 1)
ON DUPLICATE KEY UPDATE
  `previous_mode` = IF(`global_mode` IN ('paid_for_everyone', 'mixed', 'custom'), `global_mode`, `previous_mode`),
  `global_mode` = 'free_for_everyone',
  `temporary_free_mode` = 1,
  `temp_free_scope` = 'everyone',
  `starts_at` = NOW(),
  `expires_at` = NULL;

INSERT INTO `website_settings` (`setting_key`, `setting_value`, `setting_group`)
VALUES ('temporary_free_mode', '1', 'monetization')
ON DUPLICATE KEY UPDATE `setting_value` = '1';
