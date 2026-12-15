-- HARSHVIK GROUP - Migration 009: Complete 15-Timeframe Catalog Sync
-- Strictly additive & idempotent. Compatible with MySQL 8.0+ and MariaDB 10+.
-- Preserves all existing records and user preferences.

INSERT INTO `timeframe_configs` (`tf_code`, `tf_label`, `tf_minutes`, `is_enabled`, `sort_order`) VALUES
('1M',  '1 Minute',   1,     1, 1),
('3M',  '3 Minutes',  3,     1, 2),
('5M',  '5 Minutes',  5,     1, 3),
('15M', '15 Minutes', 15,    1, 4),
('30M', '30 Minutes', 30,    1, 5),
('45M', '45 Minutes', 45,    1, 6),
('1H',  '1 Hour',     60,    1, 7),
('2H',  '2 Hours',    120,   1, 8),
('4H',  '4 Hours',    240,   1, 9),
('6H',  '6 Hours',    360,   1, 10),
('8H',  '8 Hours',    480,   1, 11),
('12H', '12 Hours',   720,   1, 12),
('D1',  '1 Day',      1440,  1, 13),
('W1',  '1 Week',     10080, 1, 14),
('MN',  '1 Month',    43200, 1, 15)
ON DUPLICATE KEY UPDATE
  `tf_label` = VALUES(`tf_label`),
  `tf_minutes` = VALUES(`tf_minutes`),
  `sort_order` = VALUES(`sort_order`);
