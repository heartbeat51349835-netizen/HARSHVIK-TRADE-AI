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

    public static function ensureSignalsSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        Database::execute(
            "CREATE TABLE IF NOT EXISTS trading_signals (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid CHAR(36) NOT NULL UNIQUE,
                source ENUM('manual', 'telegram') NOT NULL DEFAULT 'manual',
                source_message_id VARCHAR(64) NULL,
                source_channel VARCHAR(120) NULL,
                content_hash CHAR(64) NULL,
                market_code VARCHAR(32) NOT NULL DEFAULT 'FOREX',
                instrument VARCHAR(64) NOT NULL,
                timeframe VARCHAR(16) NOT NULL DEFAULT '1H',
                direction VARCHAR(16) NOT NULL DEFAULT 'BUY',
                entry_price VARCHAR(64) NULL,
                stop_loss VARCHAR(64) NULL,
                take_profit_1 VARCHAR(64) NULL,
                take_profit_2 VARCHAR(64) NULL,
                take_profit_3 VARCHAR(64) NULL,
                risk_note TEXT NULL,
                raw_message TEXT NULL,
                formatted_message TEXT NULL,
                status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'approved',
                trade_status ENUM('active', 'target_hit', 'stopped_out', 'closed', 'cancelled') NOT NULL DEFAULT 'active',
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
