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

    public static function ensureNotificationsSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        try {
            $cols = Database::fetchAll('SHOW COLUMNS FROM notifications');
            $existing = array_column($cols, 'Field');
            if (!in_array('notification_type', $existing, true)) {
                Database::execute("ALTER TABLE notifications ADD COLUMN notification_type VARCHAR(32) NOT NULL DEFAULT 'system' AFTER category");
            }
            if (!in_array('destination_url', $existing, true)) {
                Database::execute('ALTER TABLE notifications ADD COLUMN destination_url VARCHAR(255) NULL AFTER message');
            }
            if (!in_array('signal_uuid', $existing, true)) {
                Database::execute('ALTER TABLE notifications ADD COLUMN signal_uuid CHAR(36) NULL AFTER destination_url');
            }
            if (!in_array('campaign_id', $existing, true)) {
                Database::execute('ALTER TABLE notifications ADD COLUMN campaign_id BIGINT UNSIGNED NULL AFTER signal_uuid');
            }
            if (!in_array('event_key', $existing, true)) {
                Database::execute('ALTER TABLE notifications ADD COLUMN event_key VARCHAR(128) NULL AFTER campaign_id');
            }

            $indexes = Database::fetchAll('SHOW INDEX FROM notifications');
            $idxNames = array_column($indexes, 'Key_name');
            if (!in_array('uq_notif_user_event', $idxNames, true)) {
                Database::execute('ALTER TABLE notifications ADD UNIQUE KEY uq_notif_user_event (user_id, event_key)');
            }
            if (!in_array('idx_notif_signal', $idxNames, true)) {
                Database::execute('ALTER TABLE notifications ADD INDEX idx_notif_signal (signal_uuid)');
            }
        } catch (Throwable $e) {
            error_log('[HARSHVIK_SCHEMA] notifications column guard skipped: ' . $e->getMessage());
        }

        Database::execute(
            "CREATE TABLE IF NOT EXISTS notification_campaigns (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL,
                event_key VARCHAR(128) NOT NULL,
                source ENUM('admin_manual', 'signal_published', 'signal_updated', 'signal_closed', 'signal_cancelled') NOT NULL DEFAULT 'admin_manual',
                target_type ENUM('all', 'selected') NOT NULL DEFAULT 'all',
                target_user_id BIGINT UNSIGNED NULL,
                title VARCHAR(160) NOT NULL,
                message TEXT NOT NULL,
                notification_type VARCHAR(32) NOT NULL DEFAULT 'announcement',
                destination_url VARCHAR(255) NULL,
                signal_uuid CHAR(36) NULL,
                in_app_total INT UNSIGNED NOT NULL DEFAULT 0,
                in_app_sent INT UNSIGNED NOT NULL DEFAULT 0,
                push_total INT UNSIGNED NOT NULL DEFAULT 0,
                push_sent INT UNSIGNED NOT NULL DEFAULT 0,
                push_failed INT UNSIGNED NOT NULL DEFAULT 0,
                push_expired INT UNSIGNED NOT NULL DEFAULT 0,
                created_by BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_notif_camp_uuid (uuid),
                UNIQUE KEY uq_notif_camp_event (event_key),
                INDEX idx_notif_camp_created (created_at),
                INDEX idx_notif_camp_signal (signal_uuid)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        Database::execute(
            "CREATE TABLE IF NOT EXISTS push_subscriptions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                endpoint VARCHAR(700) NOT NULL,
                endpoint_hash CHAR(64) NOT NULL,
                p256dh VARCHAR(255) NOT NULL,
                auth_key VARCHAR(128) NOT NULL,
                content_encoding VARCHAR(32) NOT NULL DEFAULT 'aes128gcm',
                user_agent VARCHAR(255) NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                failure_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                last_error VARCHAR(255) NULL,
                expires_at DATETIME NULL,
                last_success_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_push_sub_uuid (uuid),
                UNIQUE KEY uq_push_sub_endpoint_hash (endpoint_hash),
                INDEX idx_push_user_active (user_id, is_active),
                CONSTRAINT fk_push_sub_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        Database::execute(
            "CREATE TABLE IF NOT EXISTS push_delivery_queue (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                campaign_id BIGINT UNSIGNED NOT NULL,
                subscription_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                payload_json MEDIUMTEXT NOT NULL,
                status ENUM('pending', 'sent', 'failed', 'expired') NOT NULL DEFAULT 'pending',
                attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 3,
                next_retry_at DATETIME NULL,
                http_status SMALLINT UNSIGNED NULL,
                error_message VARCHAR(255) NULL,
                sent_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_push_queue_camp_sub (campaign_id, subscription_id),
                INDEX idx_push_queue_status_retry (status, next_retry_at),
                INDEX idx_push_queue_user (user_id),
                CONSTRAINT fk_push_queue_camp FOREIGN KEY (campaign_id) REFERENCES notification_campaigns (id) ON DELETE CASCADE,
                CONSTRAINT fk_push_queue_sub FOREIGN KEY (subscription_id) REFERENCES `push_subscriptions` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public static function ensureTerminalSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        Database::execute(
            "CREATE TABLE IF NOT EXISTS broker_connections (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                provider_code VARCHAR(32) NOT NULL,
                label VARCHAR(80) NOT NULL,
                account_type ENUM('demo', 'live') NOT NULL DEFAULT 'demo',
                server_name VARCHAR(120) NULL,
                external_account_id VARCHAR(64) NULL,
                encrypted_credentials_json MEDIUMTEXT NULL,
                connection_status ENUM('not_connected', 'configured', 'connected', 'error') NOT NULL DEFAULT 'configured',
                last_error VARCHAR(255) NULL,
                last_synced_at DATETIME NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_broker_conn_uuid (uuid),
                INDEX idx_broker_conn_user (user_id),
                CONSTRAINT fk_broker_conn_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        Database::execute(
            "CREATE TABLE IF NOT EXISTS trading_accounts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                account_number VARCHAR(32) NOT NULL,
                account_name VARCHAR(80) NOT NULL DEFAULT 'Standard Demo Account',
                account_mode ENUM('demo', 'live_broker') NOT NULL DEFAULT 'demo',
                broker_connection_id BIGINT UNSIGNED NULL,
                currency CHAR(3) NOT NULL DEFAULT 'USD',
                leverage INT UNSIGNED NOT NULL DEFAULT 100,
                balance DECIMAL(16, 2) NOT NULL DEFAULT 10000.00,
                initial_balance DECIMAL(16, 2) NOT NULL DEFAULT 10000.00,
                is_default TINYINT(1) NOT NULL DEFAULT 0,
                status ENUM('active', 'archived') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_tr_acc_uuid (uuid),
                UNIQUE KEY uq_tr_acc_num (account_number),
                INDEX idx_tr_acc_user (user_id, status),
                CONSTRAINT fk_tr_acc_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
                CONSTRAINT fk_tr_acc_broker FOREIGN KEY (broker_connection_id) REFERENCES broker_connections (id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        Database::execute(
            "CREATE TABLE IF NOT EXISTS trading_orders (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL,
                account_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                symbol VARCHAR(64) NOT NULL,
                market_code VARCHAR(32) NOT NULL DEFAULT 'FOREX',
                order_type ENUM('MARKET', 'BUY_LIMIT', 'SELL_LIMIT', 'BUY_STOP', 'SELL_STOP') NOT NULL DEFAULT 'MARKET',
                side ENUM('BUY', 'SELL') NOT NULL,
                volume_lots DECIMAL(12, 4) NOT NULL,
                requested_price DECIMAL(18, 6) NULL,
                executed_price DECIMAL(18, 6) NULL,
                stop_loss DECIMAL(18, 6) NULL,
                take_profit DECIMAL(18, 6) NULL,
                status ENUM('PENDING', 'FILLED', 'CANCELLED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
                reject_reason VARCHAR(255) NULL,
                ai_analysis_uuid CHAR(36) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                filled_at DATETIME NULL,
                cancelled_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_tr_ord_uuid (uuid),
                INDEX idx_tr_ord_acc_status (account_id, status),
                INDEX idx_tr_ord_user (user_id, created_at),
                CONSTRAINT fk_tr_ord_acc FOREIGN KEY (account_id) REFERENCES trading_accounts (id) ON DELETE CASCADE,
                CONSTRAINT fk_tr_ord_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        Database::execute(
            "CREATE TABLE IF NOT EXISTS trading_positions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL,
                account_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                order_id BIGINT UNSIGNED NULL,
                symbol VARCHAR(64) NOT NULL,
                market_code VARCHAR(32) NOT NULL DEFAULT 'FOREX',
                side ENUM('BUY', 'SELL') NOT NULL,
                volume_lots DECIMAL(12, 4) NOT NULL,
                contract_size DECIMAL(14, 2) NOT NULL DEFAULT 100000.00,
                open_price DECIMAL(18, 6) NOT NULL,
                close_price DECIMAL(18, 6) NULL,
                stop_loss DECIMAL(18, 6) NULL,
                take_profit DECIMAL(18, 6) NULL,
                margin_used DECIMAL(16, 2) NOT NULL DEFAULT 0.00,
                commission DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
                swap DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
                realized_pnl DECIMAL(16, 2) NULL,
                status ENUM('OPEN', 'CLOSED') NOT NULL DEFAULT 'OPEN',
                close_reason ENUM('MANUAL', 'STOP_LOSS', 'TAKE_PROFIT', 'STOP_OUT') NULL,
                opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                closed_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_tr_pos_uuid (uuid),
                INDEX idx_tr_pos_acc_status (account_id, status),
                INDEX idx_tr_pos_user (user_id, opened_at),
                CONSTRAINT fk_tr_pos_acc FOREIGN KEY (account_id) REFERENCES trading_accounts (id) ON DELETE CASCADE,
                CONSTRAINT fk_tr_pos_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        Database::execute(
            "CREATE TABLE IF NOT EXISTS account_ledger (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL,
                account_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                entry_type ENUM('INITIAL_DEPOSIT', 'TOP_UP', 'RESET', 'TRADE_PNL', 'COMMISSION') NOT NULL,
                amount DECIMAL(16, 2) NOT NULL,
                balance_after DECIMAL(16, 2) NOT NULL,
                note VARCHAR(255) NULL,
                ref_uuid CHAR(36) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_ledger_uuid (uuid),
                INDEX idx_ledger_acc (account_id, created_at),
                CONSTRAINT fk_ledger_acc FOREIGN KEY (account_id) REFERENCES trading_accounts (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }
}
