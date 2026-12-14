-- ============================================================================
-- HARSHVIK AI - SEED DATA
-- Default Roles, Plans, Features Catalog, SMC/ICT Concepts, Markets, Timeframes
-- ============================================================================

SET NAMES utf8mb4;

-- 1. Roles
INSERT INTO `user_roles` (`id`, `slug`, `name`, `description`) VALUES
(1, 'super_admin', 'Super Admin', 'Unrestricted platform & system administrator with unlimited free access'),
(2, 'admin', 'Admin', 'Platform administrator with AI, user, and pricing controls'),
(3, 'customer', 'Customer', 'Registered trader account with first-time free & paid entitlements')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

-- 2. Default Super Admin (password_hash intentionally NULL; set securely on server via APP_KEY initialization)
INSERT INTO `users` (`id`, `uuid`, `role_id`, `full_name`, `email`, `phone_e164`, `email_verified_at`, `phone_verified_at`, `password_hash`, `account_status`) VALUES
(1, '00000000-0000-4000-8000-000000000001', 1, 'Harshvik Super Admin', 'admin@harshvik.ai', NULL, NOW(), NULL, NULL, 'active')
ON DUPLICATE KEY UPDATE `full_name` = VALUES(`full_name`);

INSERT INTO `admins` (`user_id`, `admin_username`, `admin_level`, `testing_mode_enabled`) VALUES
(1, 'harshvik_superadmin', 'super_admin', 1)
ON DUPLICATE KEY UPDATE `admin_level` = 'super_admin';

-- 3. Subscription Plans
INSERT INTO `subscription_plans`
(`slug`, `name`, `tagline`, `price_inr`, `billing_cycle_days`, `monthly_analysis_limit`, `daily_analysis_limit`, `allows_advanced_smc`, `allows_mtf`, `allows_annotations`, `allows_assistant`, `allows_journal`, `allows_scanner`, `priority_processing`, `history_retention_days`, `features_json`, `is_active`, `sort_order`)
VALUES
('free_trial', 'FREE FIRST USE', 'One free successful use of every eligible feature', 0.00, 30, 1, 1, 1, 1, 1, 1, 1, 1, 0, 30,
 '["1 Free AI Chart Analysis","1 Free Multi-Timeframe Analysis","1 Free AI Assistant Session","1 Free Chart Annotation","1 Free Market Scanner Run","1 Free Trading Journal Entry","1 Free Trading Calculator Use"]', 1, 1),

('starter', 'STARTER PLAN', 'Essential SMC structure & chart analysis for growing traders', 299.00, 30, 30, 5, 0, 0, 1, 0, 1, 0, 0, 90,
 '["30 AI Chart Analyses / month","Basic SMC Concepts (BOS, CHoCH, S/R)","Interactive Chart Annotations","90-Day Analysis History","Full Trading Calculators Suite"]', 1, 2),

('pro', 'PRO PLAN', 'Complete SMC / ICT institutional workflow for active traders', 699.00, 30, 120, 15, 1, 1, 1, 1, 1, 1, 0, 180,
 '["120 AI Chart Analyses / month","Full Advanced SMC & ICT Concepts","Multi-Timeframe Analysis Engine","Interactive Chart Annotations","HARSHVIK AI Trading Assistant","Trading Journal & Analytics","Market Scanner & Watchlist Alerts"]', 1, 3),

('elite', 'ELITE PLAN', 'High-volume institutional intelligence with priority execution', 1499.00, 30, 500, 40, 1, 1, 1, 1, 1, 1, 1, 730,
 '["500 AI Chart Analyses / month","All SMC / ICT & Institutional Rules","Priority OpenAI Vision Processing","Extended 2-Year Analysis History","Unlimited Multi-Timeframe & Annotations","Full AI Assistant & Scanner Access","Exportable PDF / JSON Reports"]', 1, 4)
ON DUPLICATE KEY UPDATE `price_inr` = VALUES(`price_inr`), `name` = VALUES(`name`);

-- 4. Features Catalog (First-Time Free Usage & Individual Feature Pricing)
INSERT INTO `features_catalog` (`feature_key`, `name`, `description`, `first_use_free`, `single_use_price_inr`, `promo_price_inr`, `daily_limit`, `monthly_limit`, `min_plan_slug`, `is_enabled`) VALUES
('ai_chart_analysis', 'AI Chart Analysis', 'Single screenshot SMC/ICT vision analysis with structured JSON output', 1, 49.00, 29.00, 30, 500, 'starter', 1),
('multi_timeframe_analysis', 'Multi-Timeframe Analysis', 'Top-down multi-chart alignment (Weekly/Daily/4H/1H/15M/5M)', 1, 99.00, 69.00, 15, 200, 'pro', 1),
('ai_trading_assistant', 'AI Trading Assistant', 'Context-aware conversational SMC/ICT mentor linked to uploaded charts', 1, 39.00, NULL, 50, 500, 'pro', 1),
('chart_annotation', 'Chart Annotation Engine', 'Visual SVG/Canvas overlay with BOS, CHoCH, OB, FVG & liquidity zones', 1, 29.00, NULL, 30, 500, 'starter', 1),
('market_scanner', 'Market Scanner', 'Filter instruments by structure, liquidity sweeps, OB proximity & FVG', 1, 59.00, NULL, 25, 300, 'pro', 1),
('risk_calculator', 'Premium Trading Calculators', 'Position size, pip, margin, drawdown & compounding suite', 1, 19.00, NULL, 100, 1000, 'starter', 1),
('trading_journal', 'Trading Journal & Analytics', 'Log trades, attach screenshots & track win rate, R:R and drawdown', 1, 49.00, NULL, 50, 1000, 'pro', 1),
('watchlist_alerts', 'Watchlist & Alerts', 'Custom instrument watchlist with configurable price & structure alerts', 1, 39.00, NULL, 30, 500, 'pro', 1),
('trading_signals', 'Trading Signals', 'Curated Telegram and institutional trading signal feed', 1, 49.00, NULL, 50, 500, 'pro', 1),
('analysis_history', 'Analysis History', 'Saved chart analysis archive, bookmarks, and re-inspection', 1, 19.00, NULL, 100, 1000, 'starter', 1),
('market_intelligence', 'Market Intelligence', 'Live market quotes and economic calendar feeds', 1, 39.00, NULL, 50, 500, 'pro', 1),
('technical_indicators', 'Technical Indicators', 'SMC/ICT overlays, structure rules, and indicator guides', 1, 29.00, NULL, 50, 500, 'starter', 1),
('trading_education', 'Trading Education', 'Rule-based SMC/ICT educational playbooks and reference guides', 1, 29.00, NULL, 100, 1000, 'starter', 1),
('user_dashboard', 'User Dashboard', 'Core customer workspace and analytics summary access', 1, 0.00, NULL, NULL, NULL, NULL, 1)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `single_use_price_inr` = VALUES(`single_use_price_inr`);

-- 5. Trading Concepts (Every SMC, ICT, Price Action & Technical Concept with independent ON/OFF)
INSERT INTO `trading_concepts` (`concept_key`, `category`, `name`, `short_code`, `is_enabled`, `validity_rules`, `annotation_color`, `sort_order`) VALUES
-- Market Structure
('bos', 'market_structure', 'Break of Structure', 'BOS', 1, 'Confirmed only when candle body closes beyond prior structural swing high/low in trend direction; wicks alone are liquidity sweeps.', '#22c55e', 1),
('choch', 'market_structure', 'Change of Character', 'CHoCH', 1, 'First confirmed body close breaking the most recent counter-trend internal/external swing point signaling potential reversal.', '#f59e0b', 2),
('mss', 'market_structure', 'Market Structure Shift', 'MSS', 1, 'Displacement move with FVG that breaks key structural swing level after a liquidity sweep.', '#ef4444', 3),
('internal_structure', 'market_structure', 'Internal Structure', 'INT', 1, 'Minor swing highs and lows formed within a larger external dealing range.', '#94a3b8', 4),
('external_structure', 'market_structure', 'External Structure', 'EXT', 1, 'Major swing highs and swing lows defining the primary timeframe trend.', '#e2e8f0', 5),
('swing_highs_lows', 'market_structure', 'Swing Highs & Swing Lows', 'SWING', 1, 'Three-candle or five-candle fractal pivot extremes clearly visible on the chart.', '#cbd5e1', 6),
('hh_hl_lh_ll', 'market_structure', 'HH / HL / LH / LL Sequence', 'SEQ', 1, 'Sequential labeling of Higher Highs, Higher Lows, Lower Highs, Lower Lows.', '#38bdf8', 7),

-- Liquidity Analysis
('bsl', 'liquidity', 'Buy Side Liquidity', 'BSL', 1, 'Resting buy stops above obvious swing highs, double tops, or equal highs.', '#22c55e', 8),
('ssl', 'liquidity', 'Sell Side Liquidity', 'SSL', 1, 'Resting sell stops below obvious swing lows, double bottoms, or equal lows.', '#ef4444', 9),
('equal_highs', 'liquidity', 'Equal Highs', 'EQH', 1, 'Two or more swing highs aligning closely at a similar horizontal zone.', '#10b981', 10),
('equal_lows', 'liquidity', 'Equal Lows', 'EQL', 1, 'Two or more swing lows aligning closely at a similar horizontal zone.', '#f43f5e', 11),
('irl', 'liquidity', 'Internal Range Liquidity', 'IRL', 1, 'Fair value gaps or internal swings inside the current dealing range.', '#64748b', 12),
('erl', 'liquidity', 'External Range Liquidity', 'ERL', 1, 'Major swing highs and lows bounding the external dealing range.', '#cbd5e1', 13),
('inducement', 'liquidity', 'Inducement', 'IDM', 1, 'First minor pullback/liquidity pool before a genuine Order Block or POI.', '#eab308', 14),
('liquidity_sweeps', 'liquidity', 'Liquidity Sweeps', 'SWEEP', 1, 'Wick penetration beyond BSL/SSL followed by rapid rejection and close back inside range.', '#f97316', 15),
('liquidity_pools', 'liquidity', 'Liquidity Pools', 'POOL', 1, 'Clustered highs/lows where institutional stop orders accumulate.', '#a855f7', 16),

-- Institutional Concepts
('order_blocks', 'institutional', 'Order Blocks', 'OB', 1, 'Last opposite-colored candle prior to an impulsive displacement move that creates FVG and breaks structure.', '#22c55e', 17),
('breaker_blocks', 'institutional', 'Breaker Blocks', 'BB', 1, 'Failed Order Block violated with displacement that flips polarity into support/resistance.', '#ec4899', 18),
('mitigation_blocks', 'institutional', 'Mitigation Blocks', 'MB', 1, 'Failed structural swing zone revisited to close out institutional losing positions.', '#8b5cf6', 19),
('fvg', 'institutional', 'Fair Value Gaps', 'FVG', 1, 'Three-candle price inefficiency where candle 1 wick and candle 3 wick do not overlap.', '#3b82f6', 20),
('ifvg', 'institutional', 'Inverse Fair Value Gaps', 'IFVG', 1, 'Violated FVG closed through with body displacement acting as opposing reaction zone.', '#06b6d4', 21),
('volume_imbalance', 'institutional', 'Volume Imbalance', 'VI', 1, 'Gap between consecutive candle bodies where wicks still overlap.', '#6366f1', 22),
('displacement', 'institutional', 'Displacement', 'DISP', 1, 'Strong consecutive full-bodied candles leaving FVG and breaking market structure.', '#10b981', 23),
('premium_discount', 'institutional', 'Premium & Discount Zones', 'P/D', 1, 'Upper 50% (Premium) and lower 50% (Discount) of the active dealing range.', '#94a3b8', 24),
('equilibrium', 'institutional', 'Equilibrium', 'EQ', 1, 'Exact 50% midpoint of the current structural swing range.', '#e2e8f0', 25),

-- Additional Concepts
('ote', 'additional', 'Optimal Trade Entry', 'OTE', 1, '0.618 to 0.786 Fibonacci retracement zone inside discount/premium aligning with OB or FVG.', '#22c55e', 26),
('fibonacci', 'additional', 'Fibonacci Retracement', 'FIB', 1, 'Key retracement levels (0.5, 0.618, 0.705, 0.786) measured from swing low to swing high.', '#64748b', 27),
('support_resistance', 'additional', 'Support and Resistance', 'S/R', 1, 'Horizontal historical price reaction levels with multiple visible touches.', '#cbd5e1', 28),
('supply_demand', 'additional', 'Supply and Demand', 'S&D', 1, 'Consolidation base zones preceding sharp rally-base-drop or drop-base-rally moves.', '#14b8a6', 29),
('trend_analysis', 'additional', 'Trend Analysis', 'TREND', 1, 'Overall directional trajectory across visible candles.', '#f8fafc', 30),
('price_action', 'additional', 'Price Action & Candlestick Confirmation', 'PA', 1, 'Engulfing, pin bar, rejection wicks, and momentum shifts at key POIs.', '#facc15', 31)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

-- 6. Default AI Instructions
INSERT INTO `ai_instructions`
(`config_key`, `methodology_name`, `system_instructions`, `bos_rules`, `choch_rules`, `ob_validity_rules`, `fvg_rules`, `liquidity_rules`, `market_bias_rules`, `output_format`, `response_length`, `analysis_depth`, `ai_language`, `openai_model`, `temperature`, `max_tokens`, `is_active`, `updated_by_admin_id`)
VALUES
('default', 'HARSHVIK Institutional SMC / ICT',
'Analyze charts strictly using the administrator-configured Smart Money Concepts (SMC) and ICT methodology. Identify ONLY visually verifiable structures from the uploaded chart image. Never invent exact price numbers if axis labels are unreadable or cropped. If any concept cannot be identified with confidence from the chart, output "Not Identifiable from the uploaded chart." If the screenshot is blurry, too zoomed out, or illegible, set image_quality to "insufficient" and request a clearer screenshot. Do not provide financial advice, profit guarantees, or unrequested conversational filler. Return ONLY valid JSON matching the strict schema and containing ONLY enabled concepts.',
'BOS requires a full candle body close beyond the prior structural swing high (bullish) or swing low (bearish). A wick-only break must be classified as a Liquidity Sweep, not a BOS.',
'CHoCH is valid only when price breaks the most recent counter-trend swing point with a confirmed candle body close after reaching a HTF POI or liquidity sweep.',
'An Order Block is valid only if it is the last opposite candle before strong displacement that creates a Fair Value Gap and results in a BOS/CHoCH. Ignore unmitigated noise without displacement.',
'A Fair Value Gap requires a clear 3-candle imbalance where the high of candle 1 does not overlap the low of candle 3 (bullish) or low of candle 1 does not overlap high of candle 3 (bearish).',
'Label BSL above clear equal/swing highs and SSL below clear equal/swing lows. Distinguish between swept liquidity (wick pierce + close back) and resting untouched liquidity.',
'Determine market bias from external swing sequence (HH/HL = Bullish, LH/LL = Bearish, Range-bound = Neutral/Consolidation) combined with displacement direction.',
'structured_json', 'concise', 'institutional', 'English', 'gpt-4o', 0.15, 1800, 1, 1)
ON DUPLICATE KEY UPDATE `methodology_name` = VALUES(`methodology_name`);

-- Initial Prompt Version Snapshot
INSERT INTO `prompt_versions` (`id`, `version_tag`, `methodology_name`, `system_instructions`, `rules_snapshot_json`, `enabled_concepts_json`, `change_note`, `created_by_admin_id`) VALUES
(1, 'v1.0.0', 'HARSHVIK Institutional SMC / ICT',
'Analyze charts strictly using the administrator-configured Smart Money Concepts (SMC) and ICT methodology.',
'{"response_length":"concise","analysis_depth":"institutional","openai_model":"gpt-4o"}',
'["bos","choch","mss","bsl","ssl","order_blocks","fvg","premium_discount","liquidity_sweeps"]',
'Initial production baseline prompt', 1)
ON DUPLICATE KEY UPDATE `version_tag` = 'v1.0.0';

-- 7. Supported Markets
INSERT INTO `market_configs` (`market_code`, `market_name`, `instruments_json`, `is_enabled`, `sort_order`) VALUES
('FOREX', 'Forex Pairs', '["EURUSD","GBPUSD","USDJPY","AUDUSD","USDCAD","USDCHF","NZDUSD","EURJPY","GBPJPY"]', 1, 1),
('COMMODITIES', 'Commodities & Metals', '["XAUUSD","XAGUSD","USOIL","UKOIL","NGAS"]', 1, 2),
('CRYPTO', 'Cryptocurrency', '["BTCUSD","ETHUSD","SOLUSD","BNBUSD","XRPUSD"]', 1, 3),
('INDIAN', 'Indian Markets (NSE/BSE)', '["NIFTY 50","BANK NIFTY","FINNIFTY","RELIANCE","TCS","HDFCBANK","INFY","ICICIBANK","SBIN"]', 1, 4),
('US_EQUITIES', 'US Equities & Indices', '["NAS100","US30","SPX500","AAPL","MSFT","NVDA","TSLA","AMZN","META"]', 1, 5)
ON DUPLICATE KEY UPDATE `market_name` = VALUES(`market_name`);

-- 8. Supported Timeframes
INSERT INTO `timeframe_configs` (`tf_code`, `tf_label`, `tf_minutes`, `is_enabled`, `sort_order`) VALUES
('1M', '1 Minute', 1, 1, 1),
('5M', '5 Minutes', 5, 1, 2),
('15M', '15 Minutes', 15, 1, 3),
('30M', '30 Minutes', 30, 1, 4),
('1H', '1 Hour', 60, 1, 5),
('4H', '4 Hours', 240, 1, 6),
('D1', 'Daily', 1440, 1, 7),
('W1', 'Weekly', 10080, 1, 8)
ON DUPLICATE KEY UPDATE `tf_label` = VALUES(`tf_label`);

-- 9. Website Settings
INSERT INTO `website_settings` (`setting_key`, `setting_value`, `setting_group`) VALUES
('site_name', 'HARSHVIK AI', 'branding'),
('site_tagline', 'Understand the Market. Analyze the Structure. Trade with Intelligence.', 'branding'),
('support_email', 'support@harshvik.ai', 'contact'),
('support_phone', '+91 98765 43210', 'contact'),
('office_location', 'Mumbai, Maharashtra, India', 'contact'),
('maintenance_mode', '0', 'system'),
('first_use_free_global', '1', 'monetization'),
('razorpay_mode', 'test', 'payments'),
('market_data_provider', 'not_configured', 'integrations'),
('economic_calendar_provider', 'not_configured', 'integrations'),
('sms_otp_provider', 'not_configured', 'integrations'),
('temporary_free_mode', '1', 'monetization'),
('risk_disclaimer_banner', 'Trading stocks, forex, commodities, indices, and cryptocurrencies carries high risk. HARSHVIK AI provides rule-based educational structural analysis only and never guarantees profits or provides SEBI-registered investment advice.', 'compliance')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

-- 10. Default Global Access Policy (Reversible Temporary Free Mode ON, Paid Rules Preserved)
INSERT IGNORE INTO `access_policies` (`policy_key`, `global_mode`, `temporary_free_mode`, `temp_free_scope`, `previous_mode`, `maintenance_message`, `auto_restore_paid`)
VALUES ('default', 'free_for_everyone', 1, 'everyone', 'paid_for_everyone', 'HARSHVIK GROUP is undergoing scheduled maintenance. Please check back shortly.', 1);
