<?php
/**
 * HARSHVIK GROUP - Safe Runtime Additive Schema Guards
 * Ensures additive tables/columns exist automatically without altering or destroying existing records.
 */

declare(strict_types=1);

final class SchemaHelper
{
    public static function ensureJournalCols(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $cols = Database::fetchAll('SHOW COLUMNS FROM trading_journals');
            $existing = array_column($cols, 'Field');
            if (!in_array('lot_size', $existing, true)) {
                Database::execute('ALTER TABLE trading_journals ADD COLUMN lot_size DECIMAL(12, 4) NULL AFTER risk_percent');
            }
            if (!in_array('setup_type', $existing, true)) {
                Database::execute('ALTER TABLE trading_journals ADD COLUMN setup_type VARCHAR(80) NULL AFTER strategy');
            }
            if (!in_array('emotional_state', $existing, true)) {
                Database::execute('ALTER TABLE trading_journals ADD COLUMN emotional_state VARCHAR(64) NULL AFTER setup_type');
            }
        } catch (Throwable $e) {
            error_log('[HARSHVIK_SCHEMA] Journal column guard skipped: ' . $e->getMessage());
        }
    }

    public static function ensureFeaturesCatalog(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $defaults = [
                ['trading_signals', 'Trading Signals', 'Real-time market-data signal evaluation, Telegram & Admin curated trade setups', 1, 49.00, null, 50, 500, 'pro', 1],
                ['analysis_history', 'Analysis History', 'Saved chart analysis archive, bookmarks, and re-inspection', 1, 19.00, null, 100, 1000, 'starter', 1],
                ['market_intelligence', 'Market Intelligence', 'Live market quotes and economic calendar feeds', 1, 39.00, null, 50, 500, 'pro', 1],
                ['technical_indicators', 'Technical Indicators', 'SMC/ICT overlays, structure rules, and indicator guides', 1, 29.00, null, 50, 500, 'starter', 1],
                ['trading_education', 'Trading Education', 'Rule-based SMC/ICT educational playbooks and reference guides', 1, 29.00, null, 100, 1000, 'starter', 1],
                ['user_dashboard', 'User Dashboard', 'Core customer workspace and analytics summary access', 1, 0.00, null, null, null, null, 1],
            ];
            foreach ($defaults as $row) {
                Database::execute(
                    'INSERT IGNORE INTO features_catalog (feature_key, name, description, first_use_free, single_use_price_inr, promo_price_inr, daily_limit, monthly_limit, min_plan_slug, is_enabled)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    $row
                );
            }
        } catch (Throwable $e) {
            error_log('[HARSHVIK_SCHEMA] Features catalog sync skipped: ' . $e->getMessage());
        }
    }

    public static function ensureTimeframesCatalog(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $sort = 1;
            foreach (MarketDataService::SUPPORTED_TIMEFRAMES as $tf) {
                Database::execute(
                    'INSERT INTO timeframe_configs (tf_code, tf_label, tf_minutes, is_enabled, sort_order)
                     VALUES (?, ?, ?, 1, ?)
                     ON DUPLICATE KEY UPDATE tf_label = VALUES(tf_label), tf_minutes = VALUES(tf_minutes), sort_order = VALUES(sort_order)',
                    [$tf['tf_code'], $tf['tf_label'], $tf['tf_minutes'], $sort++]
                );
            }
        } catch (Throwable $e) {
            error_log('[HARSHVIK_SCHEMA] Timeframes sync skipped: ' . $e->getMessage());
        }
    }

    public static function ensureSignalsSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        self::ensureFeaturesCatalog();
        Database::execute(
            "CREATE TABLE IF NOT EXISTS trading_signals (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL UNIQUE,
                source ENUM('manual', 'telegram', 'market_engine') NOT NULL DEFAULT 'manual',
                source_message_id VARCHAR(64) NULL,
                source_channel VARCHAR(120) NULL,
                content_hash CHAR(64) NULL,
                market_code VARCHAR(32) NOT NULL DEFAULT 'FOREX',
                instrument VARCHAR(64) NOT NULL,
                timeframe VARCHAR(16) NOT NULL DEFAULT '1H',
                direction VARCHAR(16) NOT NULL DEFAULT 'BUY',
                signal_classification VARCHAR(16) NOT NULL DEFAULT 'BUY',
                entry_price VARCHAR(64) NULL,
                entry_zone VARCHAR(120) NULL,
                stop_loss VARCHAR(64) NULL,
                take_profit_1 VARCHAR(64) NULL,
                take_profit_2 VARCHAR(64) NULL,
                take_profit_3 VARCHAR(64) NULL,
                risk_reward_ratio VARCHAR(32) NULL,
                rationale TEXT NULL,
                technical_conditions_json TEXT NULL,
                risk_note TEXT NULL,
                raw_message TEXT NULL,
                formatted_message TEXT NULL,
                data_source VARCHAR(120) NULL,
                data_timestamp DATETIME NULL,
                is_live_data TINYINT(1) NOT NULL DEFAULT 0,
                status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'approved',
                trade_status VARCHAR(24) NOT NULL DEFAULT 'active',
                expires_at DATETIME NULL,
                created_by BIGINT UNSIGNED NULL,
                published_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                INDEX idx_signals_status (status, trade_status),
                INDEX idx_signals_market (market_code, instrument),
                INDEX idx_signals_hash (content_hash)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        try {
            $cols = Database::fetchAll('SHOW COLUMNS FROM trading_signals');
            $existing = array_column($cols, 'Field');
            $colDefs = [
                'signal_classification' => 'ALTER TABLE trading_signals ADD COLUMN signal_classification VARCHAR(16) NOT NULL DEFAULT "BUY" AFTER direction',
                'entry_zone' => 'ALTER TABLE trading_signals ADD COLUMN entry_zone VARCHAR(120) NULL AFTER entry_price',
                'risk_reward_ratio' => 'ALTER TABLE trading_signals ADD COLUMN risk_reward_ratio VARCHAR(32) NULL AFTER take_profit_3',
                'rationale' => 'ALTER TABLE trading_signals ADD COLUMN rationale TEXT NULL AFTER risk_reward_ratio',
                'technical_conditions_json' => 'ALTER TABLE trading_signals ADD COLUMN technical_conditions_json TEXT NULL AFTER rationale',
                'data_source' => 'ALTER TABLE trading_signals ADD COLUMN data_source VARCHAR(120) NULL AFTER formatted_message',
                'data_timestamp' => 'ALTER TABLE trading_signals ADD COLUMN data_timestamp DATETIME NULL AFTER data_source',
                'is_live_data' => 'ALTER TABLE trading_signals ADD COLUMN is_live_data TINYINT(1) NOT NULL DEFAULT 0 AFTER data_timestamp',
                'expires_at' => 'ALTER TABLE trading_signals ADD COLUMN expires_at DATETIME NULL AFTER trade_status',
                'chart_image_path' => 'ALTER TABLE trading_signals ADD COLUMN chart_image_path VARCHAR(255) NULL AFTER formatted_message',
                'chart_image_mime' => 'ALTER TABLE trading_signals ADD COLUMN chart_image_mime VARCHAR(64) NULL AFTER chart_image_path',
                'is_pinned' => 'ALTER TABLE trading_signals ADD COLUMN is_pinned TINYINT(1) NOT NULL DEFAULT 0 AFTER status',
                'entry_type' => 'ALTER TABLE trading_signals ADD COLUMN entry_type VARCHAR(24) NOT NULL DEFAULT "price" AFTER entry_zone',
                'external_publish_targets_json' => 'ALTER TABLE trading_signals ADD COLUMN external_publish_targets_json TEXT NULL AFTER expires_at',
                'external_publish_results_json' => 'ALTER TABLE trading_signals ADD COLUMN external_publish_results_json TEXT NULL AFTER external_publish_targets_json',
            ];
            foreach ($colDefs as $colName => $ddl) {
                if (!in_array($colName, $existing, true)) {
                    Database::execute($ddl);
                }
            }
            foreach ($cols as $c) {
                if (($c['Field'] ?? '') === 'source' && !str_contains(strtolower((string)($c['Type'] ?? '')), 'market_engine')) {
                    Database::execute("ALTER TABLE trading_signals MODIFY COLUMN source ENUM('manual', 'telegram', 'market_engine') NOT NULL DEFAULT 'manual'");
                }
                if (($c['Field'] ?? '') === 'trade_status' && str_starts_with(strtolower((string)($c['Type'] ?? '')), 'enum(')) {
                    Database::execute("ALTER TABLE trading_signals MODIFY COLUMN trade_status VARCHAR(24) NOT NULL DEFAULT 'active'");
                }
            }
        } catch (Throwable $e) {
            error_log('[HARSHVIK_SCHEMA] Signals column guard skipped: ' . $e->getMessage());
        }

        // Dedicated tables for Live Message Feed (Telegram + WhatsApp), Source Config, and Admin Signal Audit History
        Database::execute(
            "CREATE TABLE IF NOT EXISTS signal_sources (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL UNIQUE,
                provider ENUM('telegram_channel', 'telegram_bot', 'whatsapp') NOT NULL,
                source_name VARCHAR(120) NOT NULL,
                external_source_id VARCHAR(128) NOT NULL,
                is_enabled TINYINT(1) NOT NULL DEFAULT 1,
                last_event_at DATETIME NULL,
                last_status VARCHAR(32) NOT NULL DEFAULT 'awaiting_test',
                last_error VARCHAR(500) NULL,
                meta_json TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_sig_source (provider, external_source_id),
                INDEX idx_sig_source_enabled (provider, is_enabled)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS live_signal_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL UNIQUE,
                source_type ENUM('telegram_channel', 'telegram_bot', 'whatsapp') NOT NULL,
                origin_label ENUM('TELEGRAM', 'WHATSAPP') NOT NULL,
                source_id BIGINT UNSIGNED NULL,
                source_name VARCHAR(120) NOT NULL,
                external_chat_id VARCHAR(128) NOT NULL DEFAULT '',
                external_message_id VARCHAR(128) NOT NULL DEFAULT '',
                dedupe_key VARCHAR(190) NOT NULL,
                sender_name VARCHAR(120) NULL,
                sender_handle VARCHAR(120) NULL,
                message_text MEDIUMTEXT NULL,
                caption_text TEXT NULL,
                media_type ENUM('none', 'image', 'document', 'video', 'audio') NOT NULL DEFAULT 'none',
                media_mime VARCHAR(96) NULL,
                media_filename VARCHAR(180) NULL,
                media_local_path VARCHAR(255) NULL,
                external_timestamp DATETIME NULL,
                raw_payload_json MEDIUMTEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_lsm_dedupe (dedupe_key),
                INDEX idx_lsm_source_time (source_type, external_timestamp, id),
                INDEX idx_lsm_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS admin_signal_audit_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                signal_uuid CHAR(36) NOT NULL,
                admin_user_id BIGINT UNSIGNED NULL,
                action VARCHAR(32) NOT NULL,
                previous_snapshot_json MEDIUMTEXT NULL,
                new_snapshot_json MEDIUMTEXT NULL,
                note VARCHAR(255) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                INDEX idx_asa_signal (signal_uuid, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public static function ensureAssistantSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $cols = Database::fetchAll('SHOW COLUMNS FROM assistant_messages');
            $existing = array_column($cols, 'Field');
            if (!in_array('attached_image_id', $existing, true)) {
                Database::execute('ALTER TABLE assistant_messages ADD COLUMN attached_image_id BIGINT UNSIGNED NULL AFTER content');
            }
        } catch (Throwable $e) {
            error_log('[HARSHVIK_SCHEMA] Assistant column guard skipped: ' . $e->getMessage());
        }
    }

    public static function ensurePortfolioSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        Database::execute(
            "CREATE TABLE IF NOT EXISTS portfolio_holdings (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                market_code VARCHAR(32) NOT NULL DEFAULT 'INDIAN',
                instrument VARCHAR(64) NOT NULL,
                quantity DECIMAL(18, 6) NOT NULL DEFAULT 0,
                avg_buy_price DECIMAL(18, 6) NOT NULL DEFAULT 0,
                current_price DECIMAL(18, 6) NULL,
                notes VARCHAR(255) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_holding_user_inst (user_id, market_code, instrument),
                CONSTRAINT fk_holding_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        Database::execute(
            "CREATE TABLE IF NOT EXISTS portfolio_transactions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                holding_id BIGINT UNSIGNED NULL,
                tx_type ENUM('BUY', 'SELL') NOT NULL DEFAULT 'BUY',
                market_code VARCHAR(32) NOT NULL,
                instrument VARCHAR(64) NOT NULL,
                quantity DECIMAL(18, 6) NOT NULL,
                price DECIMAL(18, 6) NOT NULL,
                fee DECIMAL(14, 2) NOT NULL DEFAULT 0.00,
                notes VARCHAR(255) NULL,
                executed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                INDEX idx_ptx_user (user_id, executed_at),
                CONSTRAINT fk_ptx_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public static function ensureBacktestingSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        Database::execute(
            "CREATE TABLE IF NOT EXISTS backtest_runs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL UNIQUE,
                user_id BIGINT UNSIGNED NOT NULL,
                strategy_name VARCHAR(120) NOT NULL,
                market_code VARCHAR(32) NOT NULL,
                instrument VARCHAR(64) NOT NULL,
                timeframe VARCHAR(16) NOT NULL,
                initial_capital DECIMAL(14, 2) NOT NULL,
                risk_per_trade_pct DECIMAL(5, 2) NOT NULL,
                win_rate_assumption DECIMAL(5, 2) NOT NULL,
                rr_assumption DECIMAL(6, 2) NOT NULL,
                total_trades INT UNSIGNED NOT NULL,
                final_capital DECIMAL(14, 2) NOT NULL,
                net_profit DECIMAL(14, 2) NOT NULL,
                max_drawdown_pct DECIMAL(6, 2) NOT NULL,
                profit_factor DECIMAL(8, 2) NOT NULL,
                equity_curve_json MEDIUMTEXT NOT NULL,
                notes VARCHAR(255) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                INDEX idx_bt_user (user_id, created_at),
                CONSTRAINT fk_bt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public static function ensureAcademySchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        Database::execute(
            "CREATE TABLE IF NOT EXISTS academy_progress (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL,
                lesson_slug VARCHAR(96) NOT NULL,
                category_slug VARCHAR(64) NOT NULL,
                quiz_score TINYINT UNSIGNED NULL,
                is_completed TINYINT(1) NOT NULL DEFAULT 1,
                completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_academy_user_lesson (user_id, lesson_slug),
                CONSTRAINT fk_academy_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
}
