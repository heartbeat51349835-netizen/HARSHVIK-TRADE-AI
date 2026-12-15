<?php
/**
 * HARSHVIK AI - Trading Tools, Journal, Watchlist, Alerts, Scanner, Calendar & Profile Routes
 */

declare(strict_types=1);

function handle_trading_routes(string $method, string $route): bool
{
    // --- Public Markets & Timeframes Config ---
    if ($route === 'config/trading' && $method === 'GET') {
        SchemaHelper::ensureTimeframesCatalog();
        $markets = Database::fetchAll('SELECT market_code, market_name, instruments_json FROM market_configs WHERE is_enabled = 1 ORDER BY sort_order ASC');
        foreach ($markets as &$m) {
            $m['instruments'] = json_decode((string)$m['instruments_json'], true) ?: [];
            unset($m['instruments_json']);
        }
        $timeframes = Database::fetchAll('SELECT tf_code, tf_label, tf_minutes FROM timeframe_configs WHERE is_enabled = 1 ORDER BY tf_minutes ASC, sort_order ASC');
        require_once dirname(__DIR__) . '/config/config.php';
        $maxUploadBytes = (int)(hv_config()['app']['max_upload_bytes'] ?? 8388608);
        $concepts = Database::fetchAll('SELECT concept_key, category, name, short_code, is_enabled, annotation_color FROM trading_concepts ORDER BY sort_order ASC');
        Response::success([
            'markets' => $markets,
            'timeframes' => $timeframes,
            'supported_timeframes' => MarketDataService::SUPPORTED_TIMEFRAMES,
            'concepts' => $concepts,
            'max_upload_bytes' => $maxUploadBytes,
            'max_upload_mb' => (int)round($maxUploadBytes / 1048576),
        ]);
    }

    // --- Public Contact Inquiry ---
    if ($route === 'contact' && $method === 'POST') {
        Security::enforceRateLimit('contact_' . Security::getClientIp(), 5, 3600);
        $b = Security::readJsonBody();
        $name = Security::sanitizeText($b['name'] ?? '', 120);
        $email = filter_var(trim((string)($b['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $phone = Security::sanitizeText($b['phone'] ?? '', 24);
        $subject = Security::sanitizeText($b['subject'] ?? 'General Inquiry', 160);
        $msg = Security::sanitizeText($b['message'] ?? '', 2000);

        if ($name === '' || !$email || $msg === '') {
            Response::error('Name, valid email, and message are required.', 422, 'INVALID_CONTACT');
        }
        Database::insert(
            'INSERT INTO contact_inquiries (name, email, phone, subject, message) VALUES (?, ?, ?, ?, ?)',
            [$name, $email, $phone ?: null, $subject, $msg]
        );
        Response::success(null, 'Inquiry received. Our team will respond shortly.');
    }

    // --- Customer Dashboard Overview Aggregation ---
    if ($route === 'dashboard/overview' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'user_dashboard');
        $uid = (int)$user['id'];

        $totalAnalyses = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM ai_analyses WHERE user_id = ?', [$uid])['c'] ?? 0);
        $recentAnalyses = Database::fetchAll(
            'SELECT a.uuid, a.analysis_type, a.market_code, a.instrument, a.timeframe, a.analysis_depth,
                    a.model_used, a.market_bias, a.status, a.primary_image_id, a.created_at
             FROM ai_analyses a WHERE a.user_id = ? ORDER BY a.id DESC LIMIT 6',
            [$uid]
        );
        foreach ($recentAnalyses as &$ra) {
            $ra['image_url'] = !empty($ra['primary_image_id']) ? '/api/ai/image/' . (int)$ra['primary_image_id'] : null;
        }
        unset($ra);

        $watchlist = Database::fetchAll(
            'SELECT id, market_code, instrument, is_favourite FROM watchlists WHERE user_id = ? ORDER BY is_favourite DESC, id DESC LIMIT 8',
            [$uid]
        );
        $journalStats = compute_journal_stats($uid);
        $recentTrades = Database::fetchAll(
            'SELECT id, instrument, direction, timeframe, result, pnl_amount, traded_at
             FROM trading_journals WHERE user_id = ? ORDER BY traded_at DESC, id DESC LIMIT 4',
            [$uid]
        );

        $activity = [];
        foreach (array_slice($recentAnalyses, 0, 4) as $ra) {
            $activity[] = [
                'kind' => 'analysis',
                'uuid' => $ra['uuid'],
                'title' => $ra['instrument'] . ' (' . $ra['timeframe'] . ') Chart Analysis',
                'meta' => ($ra['market_bias'] ?: $ra['status']) . ' • ' . $ra['market_code'],
                'timestamp' => $ra['created_at'],
            ];
        }
        foreach ($recentTrades as $rt) {
            $activity[] = [
                'kind' => 'journal',
                'title' => $rt['instrument'] . ' ' . $rt['direction'] . ' (' . $rt['result'] . ')',
                'meta' => 'Timeframe ' . $rt['timeframe'] . ($rt['pnl_amount'] !== null ? ' • PnL ' . $rt['pnl_amount'] : ''),
                'timestamp' => $rt['traded_at'],
            ];
        }
        usort($activity, static fn(array $a, array $b): int => strcmp((string)$b['timestamp'], (string)$a['timestamp']));
        $activity = array_slice($activity, 0, 6);

        try {
            SchemaHelper::ensureNotificationsSchema();
            $unreadNotifs = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0', [$uid])['c'] ?? 0);
        } catch (Throwable $e) {
            $unreadNotifs = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0', [$uid])['c'] ?? 0);
        }
        $academyCompleted = 0;
        $publishedSignalsCount = 0;
        try {
            $academyCompleted = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM academy_progress WHERE user_id = ? AND is_completed = 1', [$uid])['c'] ?? 0);
        } catch (Throwable $e) {
            $academyCompleted = 0;
        }
        try {
            $publishedSignalsCount = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM trading_signals WHERE status = 'approved'", [])['c'] ?? 0);
        } catch (Throwable $e) {
            $publishedSignalsCount = 0;
        }

        require_once dirname(__DIR__) . '/config/config.php';
        $mktCfg = hv_config()['market_data'] ?? [];
        $liveMarketConfigured = (($mktCfg['twelve_data_key'] ?? '') !== '');

        $analysisDaily = Database::fetchAll(
            'SELECT DATE(created_at) AS d, COUNT(*) AS cnt FROM ai_analyses WHERE user_id = ? AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(created_at)',
            [$uid]
        );
        $tradeDaily = Database::fetchAll(
            'SELECT DATE(traded_at) AS d, COUNT(*) AS cnt FROM trading_journals WHERE user_id = ? AND traded_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(traded_at)',
            [$uid]
        );
        $anMap = [];
        foreach ($analysisDaily as $row) {
            $anMap[(string)$row['d']] = (int)$row['cnt'];
        }
        $trMap = [];
        foreach ($tradeDaily as $row) {
            $trMap[(string)$row['d']] = (int)$row['cnt'];
        }
        $activitySeries = [];
        for ($i = 6; $i >= 0; $i--) {
            $dKey = gmdate('Y-m-d', strtotime("-{$i} days"));
            $activitySeries[] = [
                'date' => $dKey,
                'label' => gmdate('D', strtotime($dKey)),
                'analyses' => $anMap[$dKey] ?? 0,
                'trades' => $trMap[$dKey] ?? 0,
            ];
        }

        $watchlistQuotes = ['connected' => false, 'quotes' => []];
        if ($liveMarketConfigured && count($watchlist) > 0) {
            $syms = array_map(static fn($w) => (string)$w['instrument'], array_slice($watchlist, 0, 6));
            $qRes = MarketDataService::getLiveQuotes($syms);
            $watchlistQuotes = [
                'connected' => !empty($qRes['connected']),
                'quotes' => $qRes['quotes'] ?? [],
            ];
        }

        Response::success([
            'total_analyses' => $totalAnalyses,
            'recent_analyses' => $recentAnalyses,
            'recent_trades' => $recentTrades,
            'recent_activity' => $activity,
            'activity_series' => $activitySeries,
            'watchlist' => $watchlist,
            'watchlist_quotes' => $watchlistQuotes,
            'journal_stats' => $journalStats,
            'unread_notifications' => $unreadNotifs,
            'academy_progress' => ['completed_lessons' => $academyCompleted, 'total_lessons' => 16],
            'published_signals_count' => $publishedSignalsCount,
            'system_status' => [
                'database' => 'Connected',
                'ai_analysis' => GeminiService::isConfigured() ? 'Operational' : 'Configuration Required',
                'market_feed' => $liveMarketConfigured ? 'Live Feed Connected' : 'Demo Mode',
                'platform_access' => 'Open Access',
            ],
            'entitlements' => EntitlementService::getAllFeatureStatuses($user),
        ]);
    }

    // --- Trading Journal ---
    if ($route === 'journal' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureJournalCols();
        $uid = (int)$user['id'];
        $entries = Database::fetchAll(
            'SELECT * FROM trading_journals WHERE user_id = ? ORDER BY traded_at DESC, id DESC LIMIT 200',
            [$uid]
        );
        Response::success([
            'entries' => $entries,
            'stats' => compute_journal_stats($uid),
            'entitlement' => EntitlementService::evaluateFeatureAccess($user, 'trading_journal'),
        ]);
    }

    if ($route === 'journal' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureJournalCols();
        $uid = (int)$user['id'];

        $entitlement = AccessControlService::enforce($user, 'trading_journal');

        $b = Security::readJsonBody();
        $instrument = Security::sanitizeText($b['instrument'] ?? '', 64);
        $direction = ($b['direction'] ?? 'LONG') === 'SHORT' ? 'SHORT' : 'LONG';
        $entry = (float)($b['entry_price'] ?? 0);
        $sl = (float)($b['stop_loss'] ?? 0);
        $tp = isset($b['take_profit']) && $b['take_profit'] !== '' ? (float)$b['take_profit'] : null;
        $exit = isset($b['exit_price']) && $b['exit_price'] !== '' ? (float)$b['exit_price'] : null;
        $result = in_array($b['result'] ?? 'OPEN', ['OPEN', 'WIN', 'LOSS', 'BREAKEVEN'], true) ? $b['result'] : 'OPEN';
        $lotSize = isset($b['lot_size']) && $b['lot_size'] !== '' ? (float)$b['lot_size'] : null;
        $setupType = Security::sanitizeText($b['setup_type'] ?? '', 80) ?: null;
        $emotionalState = Security::sanitizeText($b['emotional_state'] ?? '', 64) ?: null;

        if ($instrument === '' || $entry <= 0 || $sl <= 0) {
            Response::error('Instrument, Entry Price, and Stop Loss are required.', 422);
        }

        $rr = null;
        $riskDist = abs($entry - $sl);
        if ($riskDist > 0 && $exit !== null) {
            $rewardDist = $direction === 'LONG' ? ($exit - $entry) : ($entry - $exit);
            $rr = round($rewardDist / $riskDist, 2);
        } elseif ($riskDist > 0 && $tp !== null) {
            $rr = round(abs($tp - $entry) / $riskDist, 2);
        }

        $id = Database::insert(
            'INSERT INTO trading_journals (user_id, market_code, instrument, direction, timeframe, entry_price, stop_loss, take_profit, exit_price, risk_percent, lot_size, rr_achieved, pnl_amount, pnl_percent, result, strategy, setup_type, emotional_state, notes, traded_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $uid,
                Security::sanitizeText($b['market_code'] ?? 'FOREX', 32),
                $instrument,
                $direction,
                Security::sanitizeText($b['timeframe'] ?? '1H', 16),
                $entry,
                $sl,
                $tp,
                $exit,
                (float)($b['risk_percent'] ?? 1.0),
                $lotSize,
                $rr,
                isset($b['pnl_amount']) && $b['pnl_amount'] !== '' ? (float)$b['pnl_amount'] : null,
                isset($b['pnl_percent']) && $b['pnl_percent'] !== '' ? (float)$b['pnl_percent'] : null,
                $result,
                Security::sanitizeText($b['strategy'] ?? 'SMC Order Block', 80),
                $setupType,
                $emotionalState,
                Security::sanitizeText($b['notes'] ?? '', 2000),
                !empty($b['traded_at']) ? date('Y-m-d H:i:s', strtotime((string)$b['traded_at'])) : date('Y-m-d H:i:s'),
            ]
        );

        EntitlementService::consumeAfterSuccess($user, $entitlement, 'trading_journal', $id);
        Response::success(['id' => $id], 'Trade recorded in journal.', 201);
    }

    if (preg_match('#^journal/(\d+)$#', $route, $m) && ($method === 'PATCH' || $method === 'PUT')) {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureJournalCols();
        $uid = (int)$user['id'];
        $jid = (int)$m[1];
        $existing = Database::fetchOne('SELECT * FROM trading_journals WHERE id = ? AND user_id = ? LIMIT 1', [$jid, $uid]);
        if ($existing === null) {
            Response::error('Journal entry not found.', 404);
        }
        $b = Security::readJsonBody();
        $entry = isset($b['entry_price']) && $b['entry_price'] !== '' ? (float)$b['entry_price'] : (float)$existing['entry_price'];
        $sl = isset($b['stop_loss']) && $b['stop_loss'] !== '' ? (float)$b['stop_loss'] : (float)$existing['stop_loss'];
        $tp = array_key_exists('take_profit', $b) ? ($b['take_profit'] !== '' && $b['take_profit'] !== null ? (float)$b['take_profit'] : null) : ($existing['take_profit'] !== null ? (float)$existing['take_profit'] : null);
        $exit = array_key_exists('exit_price', $b) ? ($b['exit_price'] !== '' && $b['exit_price'] !== null ? (float)$b['exit_price'] : null) : ($existing['exit_price'] !== null ? (float)$existing['exit_price'] : null);
        $direction = in_array($b['direction'] ?? $existing['direction'], ['LONG', 'SHORT'], true) ? ($b['direction'] ?? $existing['direction']) : $existing['direction'];
        $result = in_array($b['result'] ?? $existing['result'], ['OPEN', 'WIN', 'LOSS', 'BREAKEVEN'], true) ? ($b['result'] ?? $existing['result']) : $existing['result'];

        $rr = $existing['rr_achieved'];
        $riskDist = abs($entry - $sl);
        if ($riskDist > 0 && $exit !== null) {
            $rewardDist = $direction === 'LONG' ? ($exit - $entry) : ($entry - $exit);
            $rr = round($rewardDist / $riskDist, 2);
        } elseif ($riskDist > 0 && $tp !== null) {
            $rr = round(abs($tp - $entry) / $riskDist, 2);
        }

        Database::execute(
            'UPDATE trading_journals
             SET instrument = ?, direction = ?, timeframe = ?, entry_price = ?, stop_loss = ?, take_profit = ?, exit_price = ?,
                 lot_size = ?, rr_achieved = ?, pnl_amount = ?, result = ?, strategy = ?, setup_type = ?, emotional_state = ?, notes = ?
             WHERE id = ? AND user_id = ?',
            [
                Security::sanitizeText($b['instrument'] ?? $existing['instrument'], 64),
                $direction,
                Security::sanitizeText($b['timeframe'] ?? $existing['timeframe'], 16),
                $entry,
                $sl,
                $tp,
                $exit,
                array_key_exists('lot_size', $b) ? ($b['lot_size'] !== '' && $b['lot_size'] !== null ? (float)$b['lot_size'] : null) : $existing['lot_size'],
                $rr,
                array_key_exists('pnl_amount', $b) ? ($b['pnl_amount'] !== '' && $b['pnl_amount'] !== null ? (float)$b['pnl_amount'] : null) : $existing['pnl_amount'],
                $result,
                Security::sanitizeText($b['strategy'] ?? $existing['strategy'], 80),
                Security::sanitizeText($b['setup_type'] ?? ($existing['setup_type'] ?? ''), 80) ?: null,
                Security::sanitizeText($b['emotional_state'] ?? ($existing['emotional_state'] ?? ''), 64) ?: null,
                Security::sanitizeText($b['notes'] ?? ($existing['notes'] ?? ''), 2000),
                $jid,
                $uid,
            ]
        );
        Response::success(null, 'Journal entry updated.');
    }

    if (preg_match('#^journal/(\d+)$#', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        Database::execute('DELETE FROM trading_journals WHERE id = ? AND user_id = ?', [(int)$m[1], (int)$user['id']]);
        Response::success(null, 'Journal entry deleted.');
    }

    // --- Watchlist & Alerts ---
    if ($route === 'watchlist' && $method === 'GET') {
        $user = Auth::requireUser();
        $items = Database::fetchAll('SELECT * FROM watchlists WHERE user_id = ? ORDER BY is_favourite DESC, id DESC', [(int)$user['id']]);
        $alerts = Database::fetchAll('SELECT * FROM market_alerts WHERE user_id = ? ORDER BY id DESC', [(int)$user['id']]);
        Response::success(['watchlist' => $items, 'alerts' => $alerts]);
    }

    if ($route === 'watchlist' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $b = Security::readJsonBody();
        $market = Security::sanitizeText($b['market_code'] ?? 'FOREX', 32);
        $instrument = Security::sanitizeText($b['instrument'] ?? '', 64);
        if ($instrument === '') {
            Response::error('Instrument is required.', 422);
        }
        Database::execute(
            'INSERT INTO watchlists (user_id, market_code, instrument, notes, is_favourite)
             VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE is_favourite = VALUES(is_favourite), notes = VALUES(notes)',
            [(int)$user['id'], $market, $instrument, Security::sanitizeText($b['notes'] ?? '', 255), !empty($b['is_favourite']) ? 1 : 0]
        );
        Response::success(null, 'Added to watchlist.');
    }

    if (preg_match('#^watchlist/(\d+)$#', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        Database::execute('DELETE FROM watchlists WHERE id = ? AND user_id = ?', [(int)$m[1], (int)$user['id']]);
        Response::success(null, 'Removed from watchlist.');
    }

    if (preg_match('#^watchlist/(\d+)/pin$#', $route, $m) && ($method === 'PATCH' || $method === 'POST')) {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        Database::execute('UPDATE watchlists SET is_favourite = NOT is_favourite WHERE id = ? AND user_id = ?', [(int)$m[1], (int)$user['id']]);
        Response::success(null, 'Watchlist priority updated.');
    }

    if ($route === 'alerts' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $entitlement = AccessControlService::enforce($user, 'watchlist_alerts');
        $b = Security::readJsonBody();
        $id = Database::insert(
            'INSERT INTO market_alerts (user_id, market_code, instrument, timeframe, alert_type, threshold_value, channels_json)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                (int)$user['id'],
                Security::sanitizeText($b['market_code'] ?? 'FOREX', 32),
                Security::sanitizeText($b['instrument'] ?? 'EURUSD', 64),
                Security::sanitizeText($b['timeframe'] ?? '1H', 16),
                in_array($b['alert_type'] ?? '', ['price_above', 'price_below', 'pct_change', 'bos_event', 'choch_event', 'liquidity_sweep', 'ob_touch'], true)
                    ? $b['alert_type'] : 'price_above',
                isset($b['threshold_value']) && $b['threshold_value'] !== '' ? (float)$b['threshold_value'] : null,
                json_encode($b['channels'] ?? ['web']),
            ]
        );
        EntitlementService::consumeAfterSuccess($user, $entitlement, 'watchlist_alerts', $id);
        Response::success(['id' => $id], 'Alert configured.');
    }

    if (preg_match('#^alerts/(\d+)$#', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        Database::execute('DELETE FROM market_alerts WHERE id = ? AND user_id = ?', [(int)$m[1], (int)$user['id']]);
        Response::success(null, 'Alert deleted.');
    }

    // --- Market Quotes, Scanner & Economic Calendar ---
    if ($route === 'market/quotes' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'market_intelligence');
        $symbols = explode(',', (string)($_GET['symbols'] ?? 'EUR/USD,XAU/USD,BTC/USD'));
        $qData = MarketDataService::getLiveQuotes($symbols);
        if (!empty($qData['connected']) && !empty($qData['quotes'])) {
            NotificationService::evaluatePriceAlertsForUser((int)$user['id'], $qData['quotes']);
        }
        Response::success($qData);
    }

    if ($route === 'market/scanner' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $entitlement = AccessControlService::enforce($user, 'market_scanner');
        $filters = Security::readJsonBody();
        $scan = MarketDataService::getScannerResults($filters);
        EntitlementService::consumeAfterSuccess($user, $entitlement, 'market_scanner');
        Response::success($scan);
    }

    if ($route === 'market/economic-calendar' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'market_intelligence');
        Response::success(MarketDataService::getEconomicCalendar());
    }

    // --- Public Multi-Asset Ticker Strip & Approved Trading Signals ---
    if ($route === 'public/quotes' && $method === 'GET') {
        $symbols = ['EUR/USD', 'XAU/USD', 'BTC/USD', 'ETH/USD', 'GBP/USD', 'USD/JPY'];
        Response::success(MarketDataService::getLiveQuotes($symbols));
    }

    if ($route === 'public/signals' && $method === 'GET') {
        SchemaHelper::ensureSignalsSchema();
        $limit = max(1, min(30, (int)($_GET['limit'] ?? 12)));
        $rows = Database::fetchAll(
            "SELECT uuid, source, source_channel, market_code, instrument, timeframe, direction, signal_classification, entry_price, entry_zone, stop_loss, take_profit_1, take_profit_2, take_profit_3, risk_reward_ratio, rationale, technical_conditions_json, risk_note, formatted_message, chart_image_path, is_pinned, data_source, data_timestamp, is_live_data, trade_status, expires_at, published_at, created_at
             FROM trading_signals
             WHERE status = 'approved' AND source IN ('manual', 'market_engine')
             ORDER BY is_pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT {$limit}"
        );
        Response::success(array_map(static fn($r) => SignalEngineService::formatSignalRow($r), $rows));
    }

    // Secure Signal & Feed Media Streamer (anonymized 'item' route + legacy 'live'/'admin' aliases)
    if (preg_match('#^signals/media/(item|live|admin)/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'trading_signals');
        SchemaHelper::ensureSignalsSchema();

        $kind = strtolower($m[1]);
        $uuid = $m[2];
        $relPath = '';
        $mime = 'application/octet-stream';
        $filename = null;

        if ($kind === 'live' || $kind === 'item') {
            $row = Database::fetchOne(
                'SELECT media_local_path, media_mime, media_filename FROM live_signal_messages WHERE uuid = ? LIMIT 1',
                [$uuid]
            );
            if ($row !== null && !empty($row['media_local_path'])) {
                $relPath = (string)$row['media_local_path'];
                $mime = (string)($row['media_mime'] ?: 'application/octet-stream');
                $filename = $row['media_filename'] ?: null;
            }
        }
        if ($relPath === '' && ($kind === 'admin' || $kind === 'item')) {
            $row = Database::fetchOne(
                'SELECT chart_image_path, chart_image_mime, status FROM trading_signals WHERE uuid = ? LIMIT 1',
                [$uuid]
            );
            if ($row !== null && !empty($row['chart_image_path']) && ($row['status'] === 'approved' || Auth::isAdmin($user))) {
                $relPath = (string)$row['chart_image_path'];
                $mime = (string)($row['chart_image_mime'] ?: 'image/png');
            }
        }
        if ($relPath === '') {
            Response::error('Media not found.', 404);
        }

        $baseDir = realpath(UPLOAD_PATH . DIRECTORY_SEPARATOR . 'signals');
        $absPath = realpath(UPLOAD_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
        if (!$baseDir || !$absPath || !str_starts_with($absPath, $baseDir) || !is_file($absPath)) {
            Response::error('Media file missing on disk.', 404);
        }

        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        if ($filename) {
            header('Content-Disposition: inline; filename="' . preg_replace('/[^a-zA-Z0-9._\-]/', '_', $filename) . '"');
        }
        readfile($absPath);
        exit;
    }

    // SECTION 1: ALL SIGNALS — UNIFIED CHRONOLOGICAL FEED (Telegram + WhatsApp + Admin Signals, NO source metadata exposed)
    if ($route === 'signals/unified-feed' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'trading_signals');
        SchemaHelper::ensureSignalsSchema();

        $q = strtolower(trim((string)($_GET['q'] ?? '')));
        $dirFilter = strtoupper(trim((string)($_GET['direction'] ?? 'ALL')));
        $stFilter = strtoupper(trim((string)($_GET['trade_status'] ?? 'ALL')));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(5, min(50, (int)($_GET['limit'] ?? 15)));

        // Fetch incoming messages (never selecting or exposing sender/source identity in customer response)
        $msgRows = Database::fetchAll(
            'SELECT uuid, message_text, caption_text, media_type, media_mime, media_filename, media_local_path, external_timestamp, created_at
             FROM live_signal_messages
             ORDER BY COALESCE(external_timestamp, created_at) DESC, id DESC LIMIT 250'
        );

        // Fetch manually published Admin signals (strictly excluding market_engine AI signals)
        $admRows = Database::fetchAll(
            "SELECT uuid, market_code, instrument, timeframe, direction, signal_classification, entry_price, entry_zone, stop_loss, take_profit_1, take_profit_2, take_profit_3, risk_reward_ratio, rationale, risk_note, formatted_message, chart_image_path, is_pinned, trade_status, expires_at, published_at, created_at
             FROM trading_signals
             WHERE status = 'approved' AND source = 'manual'
             ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT 250"
        );

        $combined = [];
        foreach ($msgRows as $m) {
            $tsStr = (string)($m['external_timestamp'] ?: $m['created_at']);
            $tsUnix = strtotime($tsStr . ' UTC') ?: strtotime($tsStr) ?: 0;
            $combined[] = [
                'uuid' => $m['uuid'],
                'item_kind' => 'message',
                'message_text' => $m['message_text'],
                'caption_text' => $m['caption_text'],
                'media_type' => $m['media_type'] ?: 'none',
                'media_filename' => $m['media_filename'],
                'media_url' => !empty($m['media_local_path']) ? ('/api/signals/media/item/' . $m['uuid']) : null,
                'timestamp_utc' => $tsStr,
                '_sort_ts' => $tsUnix,
            ];
        }

        foreach ($admRows as $a) {
            $fmt = SignalEngineService::formatSignalRow($a);
            $tsStr = (string)($a['published_at'] ?: $a['created_at']);
            $tsUnix = strtotime($tsStr . ' UTC') ?: strtotime($tsStr) ?: 0;
            $combined[] = [
                'uuid' => $fmt['uuid'],
                'item_kind' => 'structured',
                'market_code' => $fmt['market_code'],
                'instrument' => $fmt['instrument'],
                'timeframe' => $fmt['timeframe'],
                'direction' => $fmt['signal_classification'],
                'entry_price' => $fmt['entry_price'],
                'entry_zone' => $fmt['entry_zone'],
                'stop_loss' => $fmt['stop_loss'],
                'take_profit_1' => $fmt['take_profit_1'],
                'take_profit_2' => $fmt['take_profit_2'],
                'take_profit_3' => $fmt['take_profit_3'],
                'risk_reward_ratio' => $fmt['risk_reward_ratio'],
                'analysis_text' => $fmt['formatted_message'] ?: $fmt['rationale'],
                'risk_note' => $fmt['risk_note'],
                'lifecycle_status' => $fmt['lifecycle_status'],
                'is_pinned' => !empty($fmt['is_pinned']),
                'media_type' => !empty($a['chart_image_path']) ? 'image' : 'none',
                'media_url' => !empty($a['chart_image_path']) ? ('/api/signals/media/item/' . $fmt['uuid']) : null,
                'timestamp_utc' => $tsStr,
                '_sort_ts' => $tsUnix,
            ];
        }

        // Strict filters
        $filtered = array_values(array_filter($combined, static function ($it) use ($q, $dirFilter, $stFilter) {
            if ($dirFilter !== 'ALL') {
                if (($it['item_kind'] ?? '') !== 'structured' || strtoupper((string)($it['direction'] ?? '')) !== $dirFilter) {
                    return false;
                }
            }
            if ($stFilter !== 'ALL') {
                if (($it['item_kind'] ?? '') !== 'structured' || strtoupper((string)($it['lifecycle_status'] ?? '')) !== $stFilter) {
                    return false;
                }
            }
            if ($q !== '') {
                $haystack = strtolower(implode(' ', [
                    (string)($it['instrument'] ?? ''),
                    (string)($it['market_code'] ?? ''),
                    (string)($it['timeframe'] ?? ''),
                    (string)($it['analysis_text'] ?? ''),
                    (string)($it['message_text'] ?? ''),
                    (string)($it['caption_text'] ?? ''),
                    (string)($it['risk_note'] ?? ''),
                ]));
                if (!str_contains($haystack, $q)) {
                    return false;
                }
            }
            return true;
        }));

        // Pure chronological sorting: newest first across all combined messages & signals
        usort($filtered, static fn($a, $b) => ($b['_sort_ts'] <=> $a['_sort_ts']) ?: strcmp((string)$b['uuid'], (string)$a['uuid']));

        $total = count($filtered);
        $totalPages = max(1, (int)ceil($total / $limit));
        $page = min($page, $totalPages);
        $slice = array_slice($filtered, ($page - 1) * $limit, $limit);
        foreach ($slice as &$row) {
            unset($row['_sort_ts']);
        }
        unset($row);

        Response::success([
            'items' => $slice,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
            'server_utc' => gmdate('Y-m-d H:i:s') . ' UTC',
        ]);
    }

    // SECTION 1: LIVE MESSAGE FEED (Telegram Channel/Group, Telegram Bot & WhatsApp Cloud API)
    if ($route === 'signals/live-feed' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'trading_signals');
        SchemaHelper::ensureSignalsSchema();

        $srcFilter = strtolower(trim((string)($_GET['source'] ?? 'all')));
        $q = trim((string)($_GET['q'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(5, min(50, (int)($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $params = [];
        if (in_array($srcFilter, ['telegram_channel', 'telegram_bot', 'whatsapp'], true)) {
            $where[] = 'source_type = ?';
            $params[] = $srcFilter;
        }
        if ($q !== '') {
            $where[] = '(message_text LIKE ? OR caption_text LIKE ? OR sender_name LIKE ? OR source_name LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }
        $sqlWhere = implode(' AND ', $where);

        $total = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM live_signal_messages WHERE {$sqlWhere}", $params)['c'] ?? 0);
        $rows = Database::fetchAll(
            "SELECT uuid, source_type, origin_label, source_name, sender_name, sender_handle, message_text, caption_text, media_type, media_mime, media_filename, media_local_path, external_timestamp, created_at
             FROM live_signal_messages
             WHERE {$sqlWhere}
             ORDER BY COALESCE(external_timestamp, created_at) DESC, id DESC
             LIMIT {$limit} OFFSET {$offset}",
            $params
        );

        foreach ($rows as &$r) {
            $r['source_type_label'] = match ($r['source_type']) {
                'telegram_channel' => 'Telegram Channel/Group',
                'telegram_bot' => 'Telegram Bot',
                'whatsapp' => 'WhatsApp',
                default => 'Live Source',
            };
            $r['media_url'] = !empty($r['media_local_path']) ? ('/api/signals/media/live/' . $r['uuid']) : null;
            unset($r['media_local_path']);
        }
        unset($r);

        Response::success([
            'messages' => $rows,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => max(1, (int)ceil($total / $limit)),
            ],
            'server_utc' => gmdate('Y-m-d H:i:s') . ' UTC',
        ]);
    }

    // SECTION 2: ADMIN PUBLISHED SIGNALS ONLY
    if ($route === 'signals/admin-published' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'trading_signals');
        SchemaHelper::ensureSignalsSchema();

        $where = ["status = 'approved'", "source = 'manual'"];
        $params = [];
        $mkt = trim((string)($_GET['market'] ?? ''));
        if ($mkt !== '' && strtoupper($mkt) !== 'ALL') {
            $where[] = 'market_code = ?';
            $params[] = $mkt;
        }
        $dir = trim((string)($_GET['direction'] ?? ''));
        if ($dir !== '' && strtoupper($dir) !== 'ALL') {
            $where[] = 'UPPER(COALESCE(signal_classification, direction)) = ?';
            $params[] = strtoupper($dir);
        }
        $sqlWhere = implode(' AND ', $where);
        $rows = Database::fetchAll(
            "SELECT uuid, source, source_channel, market_code, instrument, timeframe, direction, signal_classification, entry_price, entry_zone, entry_type, stop_loss, take_profit_1, take_profit_2, take_profit_3, risk_reward_ratio, rationale, risk_note, formatted_message, chart_image_path, is_pinned, trade_status, expires_at, published_at, created_at
             FROM trading_signals
             WHERE {$sqlWhere}
             ORDER BY is_pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT 100",
            $params
        );
        $formatted = array_map(static fn($r) => SignalEngineService::formatSignalRow($r), $rows);

        $st = strtoupper(trim((string)($_GET['trade_status'] ?? '')));
        if ($st !== '' && $st !== 'ALL') {
            $formatted = array_values(array_filter($formatted, static fn($r) => strtoupper((string)$r['lifecycle_status']) === $st));
        }

        Response::success($formatted);
    }

    // SECTION 3: AI MARKET SIGNALS ONLY
    if ($route === 'signals/ai-market' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'trading_signals');
        SchemaHelper::ensureSignalsSchema();

        $where = ["status = 'approved'", "source = 'market_engine'"];
        $params = [];
        $mkt = trim((string)($_GET['market'] ?? ''));
        if ($mkt !== '' && strtoupper($mkt) !== 'ALL') {
            $where[] = 'market_code = ?';
            $params[] = $mkt;
        }
        $dir = trim((string)($_GET['direction'] ?? ''));
        if ($dir !== '' && strtoupper($dir) !== 'ALL') {
            $where[] = 'UPPER(COALESCE(signal_classification, direction)) = ?';
            $params[] = strtoupper($dir);
        }
        $sqlWhere = implode(' AND ', $where);
        $rows = Database::fetchAll(
            "SELECT uuid, source, source_channel, market_code, instrument, timeframe, direction, signal_classification, entry_price, entry_zone, stop_loss, take_profit_1, take_profit_2, take_profit_3, risk_reward_ratio, rationale, technical_conditions_json, risk_note, formatted_message, data_source, data_timestamp, is_live_data, trade_status, expires_at, published_at, created_at
             FROM trading_signals
             WHERE {$sqlWhere}
             ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT 100",
            $params
        );
        $formatted = array_map(static fn($r) => SignalEngineService::formatSignalRow($r), $rows);

        $st = strtoupper(trim((string)($_GET['trade_status'] ?? '')));
        if ($st !== '' && $st !== 'ALL') {
            $formatted = array_values(array_filter($formatted, static fn($r) => strtoupper((string)$r['lifecycle_status']) === $st));
        }

        Response::success($formatted);
    }

    if ($route === 'signals/market-snapshot' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'trading_signals');
        Response::success([
            'supported_instruments' => MarketDataService::getSupportedInstruments(),
            'quotes' => MarketDataService::getLiveQuotes(['XAUUSD', 'BTCUSD', 'ETHUSD', 'EURUSD', 'GBPUSD', 'USDJPY', 'NIFTY 50', 'NAS100']),
            'provider_mode' => MarketDataService::getActiveProviderMode(),
            'server_utc' => gmdate('Y-m-d H:i:s') . ' UTC',
        ]);
    }

    if ($route === 'signals/generate' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $entitlement = AccessControlService::enforce($user, 'trading_signals');
        $b = Security::readJsonBody();
        $inst = Security::sanitizeText((string)($b['instrument'] ?? 'XAUUSD'), 64) ?: 'XAUUSD';
        $tf = strtoupper(Security::sanitizeText((string)($b['timeframe'] ?? '1H'), 16) ?: '1H');
        $withAi = !isset($b['with_ai_rationale']) || !empty($b['with_ai_rationale']);

        $gen = SignalEngineService::generateAndStoreSignal($inst, $tf, (int)$user['id'], $withAi);
        if (empty($gen['ok'])) {
            Response::error(
                (string)($gen['message'] ?? 'Live market data unavailable; signal could not be generated.'),
                503,
                (string)($gen['error_code'] ?? 'LIVE_MARKET_DATA_UNAVAILABLE')
            );
        }
        EntitlementService::consumeAfterSuccess($user, $entitlement, 'trading_signals');
        Response::success([
            'signal' => $gen['signal'],
            'reused' => !empty($gen['reused']),
        ], !empty($gen['reused']) ? 'Latest live AI Market Signal returned for this interval.' : 'AI Market Signal generated from live market data.');
    }

    if ($route === 'signals' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'trading_signals');
        SchemaHelper::ensureSignalsSchema();
        $where = ["status = 'approved'"];
        $params = [];
        $mkt = trim((string)($_GET['market'] ?? ''));
        if ($mkt !== '' && strtoupper($mkt) !== 'ALL') {
            $where[] = 'market_code = ?';
            $params[] = $mkt;
        }
        $dir = trim((string)($_GET['direction'] ?? ''));
        if ($dir !== '' && strtoupper($dir) !== 'ALL') {
            $where[] = 'UPPER(COALESCE(signal_classification, direction)) = ?';
            $params[] = strtoupper($dir);
        }
        $sqlWhere = implode(' AND ', $where);
        $rows = Database::fetchAll(
            "SELECT uuid, source, source_channel, market_code, instrument, timeframe, direction, signal_classification, entry_price, entry_zone, stop_loss, take_profit_1, take_profit_2, take_profit_3, risk_reward_ratio, rationale, technical_conditions_json, risk_note, raw_message, formatted_message, chart_image_path, is_pinned, data_source, data_timestamp, is_live_data, trade_status, expires_at, published_at, created_at
             FROM trading_signals
             WHERE {$sqlWhere}
             ORDER BY is_pinned DESC, COALESCE(published_at, created_at) DESC, id DESC LIMIT 100",
            $params
        );
        $formatted = array_map(static fn($r) => SignalEngineService::formatSignalRow($r), $rows);

        $st = strtoupper(trim((string)($_GET['trade_status'] ?? '')));
        if ($st !== '' && $st !== 'ALL') {
            $formatted = array_values(array_filter($formatted, static function ($r) use ($st) {
                return strtoupper((string)($r['lifecycle_status'] ?? '')) === $st
                    || strtoupper((string)($r['trade_status'] ?? '')) === $st;
            }));
        }

        Response::success($formatted);
    }

    // --- Portfolio Tracker ---
    if ($route === 'portfolio' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensurePortfolioSchema();
        $uid = (int)$user['id'];
        $holdings = Database::fetchAll('SELECT * FROM portfolio_holdings WHERE user_id = ? ORDER BY updated_at DESC, id DESC', [$uid]);
        $txs = Database::fetchAll('SELECT * FROM portfolio_transactions WHERE user_id = ? ORDER BY executed_at DESC, id DESC LIMIT 100', [$uid]);

        $livePriceMap = [];
        if ($holdings !== []) {
            $syms = array_values(array_unique(array_column($holdings, 'instrument')));
            $qRes = MarketDataService::getLiveQuotes($syms);
            foreach ($qRes['quotes'] ?? [] as $q) {
                $k = strtoupper(str_replace(['/', '-', '_'], '', (string)($q['symbol'] ?? '')));
                if ($k !== '' && !empty($q['price'])) {
                    $livePriceMap[$k] = (float)$q['price'];
                }
            }
        }

        $totalCost = 0.0;
        $totalValue = 0.0;
        $byMarket = [];
        foreach ($holdings as &$h) {
            $qty = (float)$h['quantity'];
            $avg = (float)$h['avg_buy_price'];
            $normKey = strtoupper(str_replace(['/', '-', '_'], '', (string)$h['instrument']));
            if (isset($livePriceMap[$normKey]) && $livePriceMap[$normKey] > 0) {
                $cur = $livePriceMap[$normKey];
                $h['current_price'] = $cur;
                $h['live_priced'] = true;
            } else {
                $cur = $h['current_price'] !== null ? (float)$h['current_price'] : $avg;
                $h['live_priced'] = false;
            }
            $cost = $qty * $avg;
            $val = $qty * $cur;
            $h['cost_basis'] = round($cost, 2);
            $h['market_value'] = round($val, 2);
            $h['unrealized_pnl'] = round($val - $cost, 2);
            $totalCost += $cost;
            $totalValue += $val;
            $mc = (string)$h['market_code'];
            $byMarket[$mc] = ($byMarket[$mc] ?? 0.0) + $val;
        }
        unset($h);

        $allocation = [];
        foreach ($byMarket as $mc => $val) {
            $allocation[] = [
                'market_code' => $mc,
                'value' => round($val, 2),
                'share_pct' => $totalValue > 0 ? round(($val / $totalValue) * 100, 1) : 0.0,
            ];
        }

        Response::success([
            'holdings' => $holdings,
            'transactions' => $txs,
            'allocation' => $allocation,
            'summary' => [
                'positions_count' => count($holdings),
                'total_cost_basis' => round($totalCost, 2),
                'total_market_value' => round($totalValue, 2),
                'unrealized_pnl' => round($totalValue - $totalCost, 2),
            ],
        ]);
    }

    if ($route === 'portfolio/transaction' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensurePortfolioSchema();
        $uid = (int)$user['id'];
        $b = Security::readJsonBody();

        $txType = strtoupper(trim((string)($b['tx_type'] ?? 'BUY'))) === 'SELL' ? 'SELL' : 'BUY';
        $market = Security::sanitizeText($b['market_code'] ?? 'INDIAN', 32) ?: 'INDIAN';
        $inst = strtoupper(Security::sanitizeText($b['instrument'] ?? '', 64));
        $qty = (float)($b['quantity'] ?? 0);
        $price = (float)($b['price'] ?? 0);
        $fee = max(0.0, (float)($b['fee'] ?? 0));
        $notes = Security::sanitizeText($b['notes'] ?? '', 255);

        if ($inst === '' || $qty <= 0 || $price <= 0) {
            Response::error('Instrument, positive Quantity, and positive Price are required.', 422);
        }

        $holding = Database::fetchOne(
            'SELECT * FROM portfolio_holdings WHERE user_id = ? AND market_code = ? AND instrument = ? LIMIT 1',
            [$uid, $market, $inst]
        );
        $holdingId = $holding ? (int)$holding['id'] : null;

        if ($txType === 'BUY') {
            if ($holding === null) {
                $holdingId = Database::insert(
                    'INSERT INTO portfolio_holdings (user_id, market_code, instrument, quantity, avg_buy_price, current_price, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$uid, $market, $inst, $qty, $price, $price, $notes ?: null]
                );
            } else {
                $oldQty = (float)$holding['quantity'];
                $oldAvg = (float)$holding['avg_buy_price'];
                $newQty = $oldQty + $qty;
                $newAvg = (($oldQty * $oldAvg) + ($qty * $price)) / max(0.000001, $newQty);
                Database::execute(
                    'UPDATE portfolio_holdings SET quantity = ?, avg_buy_price = ?, current_price = COALESCE(current_price, ?) WHERE id = ? AND user_id = ?',
                    [$newQty, $newAvg, $price, $holdingId, $uid]
                );
            }
        } else {
            if ($holding === null || (float)$holding['quantity'] < $qty) {
                Response::error('Cannot sell more quantity than currently held in this instrument.', 422, 'INSUFFICIENT_HOLDINGS');
            }
            $newQty = (float)$holding['quantity'] - $qty;
            if ($newQty <= 0.0000001) {
                Database::execute('UPDATE portfolio_holdings SET quantity = 0, current_price = ? WHERE id = ? AND user_id = ?', [$price, $holdingId, $uid]);
            } else {
                Database::execute('UPDATE portfolio_holdings SET quantity = ?, current_price = ? WHERE id = ? AND user_id = ?', [$newQty, $price, $holdingId, $uid]);
            }
        }

        $txId = Database::insert(
            'INSERT INTO portfolio_transactions (user_id, holding_id, tx_type, market_code, instrument, quantity, price, fee, notes, executed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [$uid, $holdingId, $txType, $market, $inst, $qty, $price, $fee, $notes ?: null]
        );
        Response::success(['tx_id' => $txId, 'holding_id' => $holdingId], 'Portfolio transaction recorded.', 201);
    }

    if (preg_match('#^portfolio/holdings/(\d+)$#', $route, $m) && ($method === 'PATCH' || $method === 'PUT')) {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensurePortfolioSchema();
        $b = Security::readJsonBody();
        $cur = isset($b['current_price']) && $b['current_price'] !== '' ? (float)$b['current_price'] : null;
        if ($cur === null || $cur <= 0) {
            Response::error('Provide a positive valuation price.', 422);
        }
        Database::execute(
            'UPDATE portfolio_holdings SET current_price = ?, notes = COALESCE(NULLIF(?, ""), notes) WHERE id = ? AND user_id = ?',
            [$cur, Security::sanitizeText($b['notes'] ?? '', 255), (int)$m[1], (int)$user['id']]
        );
        Response::success(null, 'Holding valuation updated.');
    }

    if (preg_match('#^portfolio/holdings/(\d+)$#', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensurePortfolioSchema();
        Database::execute('DELETE FROM portfolio_holdings WHERE id = ? AND user_id = ?', [(int)$m[1], (int)$user['id']]);
        Response::success(null, 'Holding removed.');
    }

    // --- Strategy Backtesting Simulator ---
    if ($route === 'backtesting' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureBacktestingSchema();
        $runs = Database::fetchAll('SELECT * FROM backtest_runs WHERE user_id = ? ORDER BY id DESC LIMIT 30', [(int)$user['id']]);
        foreach ($runs as &$r) {
            $r['equity_curve'] = json_decode((string)$r['equity_curve_json'], true) ?: [];
            unset($r['equity_curve_json']);
        }
        unset($r);
        Response::success($runs);
    }

    if ($route === 'backtesting/run' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureBacktestingSchema();
        $uid = (int)$user['id'];
        $b = Security::readJsonBody();

        $strategyName = Security::sanitizeText($b['strategy_name'] ?? 'SMC OB + FVG Expectancy', 120);
        $market = Security::sanitizeText($b['market_code'] ?? 'FOREX', 32) ?: 'FOREX';
        $inst = Security::sanitizeText($b['instrument'] ?? 'EURUSD', 64) ?: 'EURUSD';
        $tf = Security::sanitizeText($b['timeframe'] ?? '1H', 16) ?: '1H';
        $initCap = max(100.0, (float)($b['initial_capital'] ?? 10000));
        $riskPct = max(0.1, min(10.0, (float)($b['risk_per_trade_pct'] ?? 1.0)));
        $winRate = max(5.0, min(95.0, (float)($b['win_rate_assumption'] ?? 45.0)));
        $rr = max(0.2, min(20.0, (float)($b['rr_assumption'] ?? 2.2)));
        $trades = max(10, min(200, (int)($b['total_trades'] ?? 50)));
        $notes = Security::sanitizeText($b['notes'] ?? '', 255);

        $winCount = (int)round(($winRate / 100.0) * $trades);
        // Deterministic distributed win/loss sequence matching exact requested win rate
        $outcomes = [];
        for ($i = 1; $i <= $trades; $i++) {
            $targetWinsSoFar = (int)round(($i * $winCount) / $trades);
            $actualWinsSoFar = count(array_filter($outcomes, static fn($x) => $x === 1));
            $outcomes[] = ($actualWinsSoFar < $targetWinsSoFar) ? 1 : 0;
        }

        $equity = $initCap;
        $peak = $initCap;
        $maxDdPct = 0.0;
        $grossProfit = 0.0;
        $grossLoss = 0.0;
        $curve = [['trade' => 0, 'equity' => round($equity, 2), 'outcome' => 'START']];

        foreach ($outcomes as $idx => $isWin) {
            $riskAmt = $equity * ($riskPct / 100.0);
            $delta = $isWin ? ($riskAmt * $rr) : -$riskAmt;
            if ($delta >= 0) {
                $grossProfit += $delta;
            } else {
                $grossLoss += abs($delta);
            }
            $equity = max(0.0, $equity + $delta);
            if ($equity > $peak) {
                $peak = $equity;
            }
            $dd = $peak > 0 ? (($peak - $equity) / $peak) * 100.0 : 0.0;
            if ($dd > $maxDdPct) {
                $maxDdPct = $dd;
            }
            $curve[] = ['trade' => $idx + 1, 'equity' => round($equity, 2), 'outcome' => $isWin ? 'WIN' : 'LOSS'];
        }

        $netProfit = round($equity - $initCap, 2);
        $pf = $grossLoss > 0 ? round($grossProfit / $grossLoss, 2) : 99.0;
        $uuid = Security::uuidv4();
        $id = Database::insert(
            'INSERT INTO backtest_runs (uuid, user_id, strategy_name, market_code, instrument, timeframe, initial_capital, risk_per_trade_pct, win_rate_assumption, rr_assumption, total_trades, final_capital, net_profit, max_drawdown_pct, profit_factor, equity_curve_json, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$uuid, $uid, $strategyName, $market, $inst, $tf, $initCap, $riskPct, $winRate, $rr, $trades, round($equity, 2), $netProfit, round($maxDdPct, 2), $pf, json_encode($curve), $notes ?: null]
        );

        Response::success([
            'id' => $id,
            'uuid' => $uuid,
            'strategy_name' => $strategyName,
            'market_code' => $market,
            'instrument' => $inst,
            'timeframe' => $tf,
            'initial_capital' => $initCap,
            'risk_per_trade_pct' => $riskPct,
            'win_rate_assumption' => $winRate,
            'rr_assumption' => $rr,
            'total_trades' => $trades,
            'final_capital' => round($equity, 2),
            'net_profit' => $netProfit,
            'max_drawdown_pct' => round($maxDdPct, 2),
            'profit_factor' => $pf,
            'equity_curve' => $curve,
            'simulation_notice' => 'Mathematical expectancy simulation based on your input win rate and R:R assumptions (not live historical exchange ticks).',
        ], 'Backtest simulation saved.', 201);
    }

    if (preg_match('#^backtesting/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureBacktestingSchema();
        Database::execute('DELETE FROM backtest_runs WHERE uuid = ? AND user_id = ?', [$m[1], (int)$user['id']]);
        Response::success(null, 'Simulation removed.');
    }

    // --- Trading Academy & Learning Progress ---
    if ($route === 'academy' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureAcademySchema();
        $uid = (int)$user['id'];
        $curriculum = hv_academy_curriculum();
        $rows = Database::fetchAll('SELECT lesson_slug, category_slug, quiz_score, is_completed, completed_at FROM academy_progress WHERE user_id = ?', [$uid]);
        $doneMap = [];
        foreach ($rows as $r) {
            if ((int)$r['is_completed'] === 1) {
                $doneMap[$r['lesson_slug']] = $r;
            }
        }
        foreach ($curriculum as &$l) {
            $done = $doneMap[$l['slug']] ?? null;
            $l['is_completed'] = $done !== null;
            $l['quiz_score'] = $done ? (int)($done['quiz_score'] ?? 100) : null;
            $l['completed_at'] = $done ? $done['completed_at'] : null;
        }
        unset($l);

        $total = count($curriculum);
        $completed = count(array_filter($curriculum, static fn($x) => $x['is_completed']));
        Response::success([
            'lessons' => $curriculum,
            'summary' => [
                'completed_lessons' => $completed,
                'total_lessons' => $total,
                'pct' => $total > 0 ? (int)round(($completed / $total) * 100) : 0,
            ],
        ]);
    }

    if ($route === 'academy/complete' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureAcademySchema();
        $uid = (int)$user['id'];
        $b = Security::readJsonBody();
        $slug = Security::sanitizeText($b['lesson_slug'] ?? '', 96);
        $curriculum = hv_academy_curriculum();
        $match = null;
        foreach ($curriculum as $item) {
            if ($item['slug'] === $slug) {
                $match = $item;
                break;
            }
        }
        if ($match === null) {
            Response::error('Unknown academy lesson.', 404);
        }
        $isCompleted = array_key_exists('is_completed', $b) ? (!empty($b['is_completed']) ? 1 : 0) : 1;
        $quizScore = isset($b['quiz_score']) ? max(0, min(100, (int)$b['quiz_score'])) : 100;

        Database::execute(
            'INSERT INTO academy_progress (user_id, lesson_slug, category_slug, quiz_score, is_completed, completed_at)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE quiz_score = VALUES(quiz_score), is_completed = VALUES(is_completed), completed_at = NOW()',
            [$uid, $slug, $match['category_slug'], $quizScore, $isCompleted]
        );
        Response::success(null, $isCompleted ? 'Lesson marked completed.' : 'Lesson marked incomplete.');
    }

    // --- Calculator Usage Entitlement Check ---
    if ($route === 'tools/calculator-access' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $entitlement = AccessControlService::enforce($user, 'risk_calculator');
        EntitlementService::consumeAfterSuccess($user, $entitlement, 'risk_calculator');
        Response::success(['unlocked' => true, 'entitlement' => EntitlementService::evaluateFeatureAccess($user, 'risk_calculator')]);
    }

    // --- Notifications, Web Push Subscriptions & Profile ---
    if ($route === 'notifications' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureNotificationsSchema();
        $uid = (int)$user['id'];
        $rows = Database::fetchAll(
            'SELECT id, user_id, category, notification_type, title, message, destination_url, signal_uuid, is_read, created_at
             FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 60',
            [$uid]
        );
        $unreadCount = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0', [$uid])['c'] ?? 0);
        Response::success([
            'items' => $rows,
            'unread_count' => $unreadCount,
            'total' => count($rows),
        ]);
    }

    if ($route === 'notifications/unread-count' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureNotificationsSchema();
        $unreadCount = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0', [(int)$user['id']])['c'] ?? 0);
        Response::success(['unread_count' => $unreadCount]);
    }

    if (preg_match('#^notifications/(\d+)/read$#', $route, $m) && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureNotificationsSchema();
        $uid = (int)$user['id'];
        $nid = (int)$m[1];
        Database::execute('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', [$nid, $uid]);
        $unreadCount = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0', [$uid])['c'] ?? 0);
        Response::success(['unread_count' => $unreadCount], 'Notification marked as read.');
    }

    if ($route === 'notifications/read-all' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureNotificationsSchema();
        Database::execute('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [(int)$user['id']]);
        Response::success(['unread_count' => 0], 'All notifications marked as read.');
    }

    if ($route === 'push/vapid-public-key' && $method === 'GET') {
        Auth::requireUser();
        SchemaHelper::ensureNotificationsSchema();
        Response::success(WebPushService::getPublicStatus());
    }

    if ($route === 'push/status' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureNotificationsSchema();
        $subs = Database::fetchAll(
            'SELECT uuid, content_encoding, user_agent, is_active, failure_count, last_error, expires_at, last_success_at, created_at
             FROM push_subscriptions WHERE user_id = ? ORDER BY updated_at DESC LIMIT 10',
            [(int)$user['id']]
        );
        $activeCount = count(array_filter($subs, static fn(array $s): bool => !empty($s['is_active'])));
        Response::success([
            'vapid' => WebPushService::getPublicStatus(),
            'active_count' => $activeCount,
            'subscriptions' => $subs,
        ]);
    }

    if ($route === 'push/subscribe' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureNotificationsSchema();
        $b = Security::readJsonBody();
        $subInput = is_array($b['subscription'] ?? null) ? $b['subscription'] : $b;
        try {
            $norm = WebPushService::validateSubscriptionPayload($subInput);
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }

        $uid = (int)$user['id'];
        $ua = Security::sanitizeText((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 255);
        $uuid = Security::uuidv4();
        Database::execute(
            'INSERT INTO push_subscriptions (
                uuid, user_id, endpoint, endpoint_hash, p256dh, auth_key, content_encoding,
                user_agent, is_active, failure_count, last_error, expires_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 0, NULL, ?)
             ON DUPLICATE KEY UPDATE
                user_id = VALUES(user_id),
                p256dh = VALUES(p256dh),
                auth_key = VALUES(auth_key),
                content_encoding = VALUES(content_encoding),
                user_agent = VALUES(user_agent),
                is_active = 1,
                failure_count = 0,
                last_error = NULL,
                expires_at = VALUES(expires_at)',
            [
                $uuid,
                $uid,
                $norm['endpoint'],
                $norm['endpoint_hash'],
                $norm['p256dh'],
                $norm['auth_key'],
                $norm['content_encoding'],
                $ua,
                $norm['expires_at'],
            ]
        );
        Response::success(['subscribed' => true], 'Browser push subscription enabled.');
    }

    if ($route === 'push/unsubscribe' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureNotificationsSchema();
        $b = Security::readJsonBody();
        $uid = (int)$user['id'];
        $endpoint = trim((string)($b['endpoint'] ?? ''));
        if ($endpoint !== '') {
            Database::execute(
                "UPDATE push_subscriptions SET is_active = 0, last_error = 'Unsubscribed by user' WHERE user_id = ? AND endpoint_hash = ?",
                [$uid, hash('sha256', $endpoint)]
            );
        } else {
            Database::execute(
                "UPDATE push_subscriptions SET is_active = 0, last_error = 'Unsubscribed by user' WHERE user_id = ?",
                [$uid]
            );
        }
        Response::success(['subscribed' => false], 'Browser push notifications disabled.');
    }

    if ($route === 'profile' && $method === 'PATCH') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $b = Security::readJsonBody();
        // NOTE: role_id is strictly excluded so customers can never alter roles
        Database::execute(
            'UPDATE users SET full_name = ?, preferred_market = ?, preferred_timeframe = ?, notification_email = ?, notification_whatsapp = ? WHERE id = ?',
            [
                Security::sanitizeText($b['full_name'] ?? $user['full_name'], 120),
                Security::sanitizeText($b['preferred_market'] ?? 'FOREX', 32),
                Security::sanitizeText($b['preferred_timeframe'] ?? '1H', 16),
                !empty($b['notification_email']) ? 1 : 0,
                !empty($b['notification_whatsapp']) ? 1 : 0,
                (int)$user['id'],
            ]
        );
        Response::success(null, 'Profile settings updated.');
    }

    return false;
}

function compute_journal_stats(int $userId): array
{
    $rows = Database::fetchAll('SELECT result, rr_achieved, pnl_amount, pnl_percent, strategy, traded_at FROM trading_journals WHERE user_id = ? ORDER BY traded_at ASC', [$userId]);
    $total = count($rows);
    $wins = 0;
    $losses = 0;
    $breakeven = 0;
    $sumRr = 0.0;
    $rrCount = 0;
    $netPnl = 0.0;
    $peak = 0.0;
    $maxDd = 0.0;
    $equity = 0.0;
    $byStrategy = [];

    $equitySeries = [['trade' => 0, 'equity' => 0.0, 'date' => 'Start']];
    foreach ($rows as $idx => $r) {
        if ($r['result'] === 'WIN') {
            $wins++;
        } elseif ($r['result'] === 'LOSS') {
            $losses++;
        } elseif ($r['result'] === 'BREAKEVEN') {
            $breakeven++;
        }
        if ($r['rr_achieved'] !== null) {
            $sumRr += (float)$r['rr_achieved'];
            $rrCount++;
        }
        $pnl = (float)($r['pnl_amount'] ?? 0);
        $netPnl += $pnl;
        $equity += $pnl;
        $equitySeries[] = [
            'trade' => $idx + 1,
            'equity' => round($equity, 2),
            'date' => substr((string)($r['traded_at'] ?? ''), 0, 10),
        ];
        if ($equity > $peak) {
            $peak = $equity;
        }
        $dd = $peak - $equity;
        if ($dd > $maxDd) {
            $maxDd = $dd;
        }
        $st = $r['strategy'] ?: 'Other';
        if (!isset($byStrategy[$st])) {
            $byStrategy[$st] = ['trades' => 0, 'wins' => 0, 'net_pnl' => 0.0];
        }
        $byStrategy[$st]['trades']++;
        if ($r['result'] === 'WIN') {
            $byStrategy[$st]['wins']++;
        }
        $byStrategy[$st]['net_pnl'] += $pnl;
    }

    $closed = $wins + $losses + $breakeven;
    $grossProfit = 0.0;
    $grossLoss = 0.0;
    $byMonth = [];
    foreach ($rows as $r) {
        $pnl = (float)($r['pnl_amount'] ?? 0);
        if ($pnl > 0) {
            $grossProfit += $pnl;
        } elseif ($pnl < 0) {
            $grossLoss += abs($pnl);
        }
        $mo = substr((string)($r['traded_at'] ?? ''), 0, 7) ?: 'Unknown';
        if (!isset($byMonth[$mo])) {
            $byMonth[$mo] = ['trades' => 0, 'wins' => 0, 'net_pnl' => 0.0];
        }
        $byMonth[$mo]['trades']++;
        if ($r['result'] === 'WIN') {
            $byMonth[$mo]['wins']++;
        }
        $byMonth[$mo]['net_pnl'] += $pnl;
    }
    $profitFactor = $grossLoss > 0 ? round($grossProfit / $grossLoss, 2) : ($grossProfit > 0 ? 99.0 : 0.0);

    return [
        'total_trades' => $total,
        'winning_trades' => $wins,
        'losing_trades' => $losses,
        'breakeven_trades' => $breakeven,
        'open_trades' => max(0, $total - $closed),
        'win_rate' => $closed > 0 ? round(($wins / $closed) * 100, 2) : 0.0,
        'avg_rr' => $rrCount > 0 ? round($sumRr / $rrCount, 2) : 0.0,
        'gross_profit' => round($grossProfit, 2),
        'gross_loss' => round($grossLoss, 2),
        'profit_factor' => $profitFactor,
        'net_pnl' => round($netPnl, 2),
        'max_drawdown' => round($maxDd, 2),
        'equity_series' => $equitySeries,
        'strategy_breakdown' => $byStrategy,
        'monthly_breakdown' => $byMonth,
    ];
}

function hv_academy_curriculum(): array
{
    return [
        ['slug' => 'basics-sessions', 'category_slug' => 'trading-basics', 'category' => 'Trading Basics', 'title' => 'Global Trading Sessions & Liquidity Windows', 'summary' => 'Understand Asian consolidation, London Killzone expansion, New York overlap, and Indian NSE/BSE session timing.', 'quiz_q' => 'Which window typically exhibits the highest institutional FX volume overlap?', 'quiz_options' => ['London & New York Overlap (12:00-16:00 UTC)', 'Late Sydney Rollover', 'Weekend Settlement'], 'answer_idx' => 0],
        ['slug' => 'basics-risk-units', 'category_slug' => 'trading-basics', 'category' => 'Trading Basics', 'title' => 'Pips, Points, Spreads & Contract Sizing', 'summary' => 'Calculate exact exposure across Forex lots, Index points, Commodity contracts, and Equity share counts.', 'quiz_q' => 'What defines a valid position size?', 'quiz_options' => ['Fixed lot size regardless of SL', 'Account Risk $ divided by Stop Loss distance', 'Maximum available margin'], 'answer_idx' => 1],
        ['slug' => 'structure-swings', 'category_slug' => 'market-structure', 'category' => 'Market Structure', 'title' => 'Swing Highs, Lows & HH/HL/LH/LL Chains', 'summary' => 'Identify structural swing points cleanly across HTF and LTF charts without mistaking minor pullbacks for breaks.', 'quiz_q' => 'An uptrend is structurally intact while price prints:', 'quiz_options' => ['Higher Highs and Higher Lows', 'Equal Low sweeps only', 'Lower Highs on HTF'], 'answer_idx' => 0],
        ['slug' => 'structure-bos-choch', 'category_slug' => 'market-structure', 'category' => 'Market Structure', 'title' => 'BOS vs CHoCH (Candle Close Confirmation)', 'summary' => 'Break of Structure (BOS) confirms trend continuation via body close; Change of Character (CHoCH) flags potential shift after liquidity sweep.', 'quiz_q' => 'What distinguishes a valid BOS from a wick liquidity sweep?', 'quiz_options' => ['Candle body close beyond structural swing', 'Any 1-second tick breach', 'High RSI reading'], 'answer_idx' => 0],
        ['slug' => 'liq-bsl-ssl', 'category_slug' => 'liquidity', 'category' => 'Liquidity', 'title' => 'Buy-Side (BSL) & Sell-Side (SSL) Pools', 'summary' => 'Recognize stop clusters resting above old swing highs / EQH (BSL) and beneath old lows / EQL (SSL).', 'quiz_q' => 'Where does Sell-Side Liquidity (SSL) typically rest?', 'quiz_options' => ['Below prominent swing lows and Equal Lows', 'Above all-time highs', 'Inside equilibrium 50%'], 'answer_idx' => 0],
        ['slug' => 'liq-inducement', 'category_slug' => 'liquidity', 'category' => 'Liquidity', 'title' => 'Inducement Traps & Liquidity Sweeps', 'summary' => 'Learn why premature pullbacks attract early entries before smart money sweeps inducement into institutional zones.', 'quiz_q' => 'Why should traders wait for inducement sweep near a POI?', 'quiz_options' => ['Avoid becoming liquidity before true expansion', 'To double leverage size', 'To ignore stop losses'], 'answer_idx' => 0],
        ['slug' => 'ob-validity', 'category_slug' => 'order-blocks', 'category' => 'Order Blocks', 'title' => 'Institutional Order Block Validity Rules', 'summary' => 'A valid Order Block must precede impulsive displacement that breaks structure and leaves inefficiency (FVG).', 'quiz_q' => 'Which factor strengthens an Order Block?', 'quiz_options' => ['Imbalance (FVG) + BOS displacement away from zone', 'Random doji inside chop', 'Unconfirmed sideways range'], 'answer_idx' => 0],
        ['slug' => 'ob-breakers', 'category_slug' => 'order-blocks', 'category' => 'Order Blocks', 'title' => 'Breaker Blocks & Mitigation Zones', 'summary' => 'When an Order Block fails impulsively, the violated level flips polarity to serve as a Breaker Block on retest.', 'quiz_q' => 'How is a Bearish Breaker formed?', 'quiz_options' => ['Bullish OB fails after BSL sweep & closes down through it', 'Random pin bar at daily open', 'Flat moving average crossover'], 'answer_idx' => 0],
        ['slug' => 'fvg-mechanics', 'category_slug' => 'fair-value-gaps', 'category' => 'Fair Value Gaps', 'title' => '3-Candle Fair Value Gaps (FVG) & Consequent Encroachment', 'summary' => 'Spot 3-candle displacement imbalances where Candle 1 wick and Candle 3 wick fail to overlap, plus the 50% CE midpoint.', 'quiz_q' => 'What defines Consequent Encroachment (CE) of an FVG?', 'quiz_options' => ['The 50% equilibrium midpoint of the FVG', 'Candle 3 high only', '100% full fill invalidation'], 'answer_idx' => 0],
        ['slug' => 'fvg-ifvg', 'category_slug' => 'fair-value-gaps', 'category' => 'Fair Value Gaps', 'title' => 'Inverse Fair Value Gaps (IFVG)', 'summary' => 'Track disrespected FVGs that candle bodies close cleanly through, turning prior support imbalances into resistance.', 'quiz_q' => 'When does a bullish FVG become an Inverse FVG (IFVG)?', 'quiz_options' => ['When price closes decisively below the FVG range', 'When price taps 50% and bounces up', 'During weekend close'], 'answer_idx' => 0],
        ['slug' => 'smc-pd-arrays', 'category_slug' => 'smc-ict', 'category' => 'SMC & ICT Concepts', 'title' => 'Premium, Discount & Optimal Trade Entry (OTE)', 'summary' => 'Divide every dealing range by Equilibrium (50%). Seek longs in Discount (below 50%) and shorts in Premium (above 50%) around 0.618-0.786.', 'quiz_q' => 'In an established bullish impulse leg, where should high-probability longs originate?', 'quiz_options' => ['Discount zone (below 50% Equilibrium)', 'Extreme Premium near 10% retrace', 'Without measuring dealing range'], 'answer_idx' => 0],
        ['slug' => 'smc-htf-sync', 'category_slug' => 'smc-ict', 'category' => 'SMC & ICT Concepts', 'title' => 'Top-Down Multi-Timeframe Alignment', 'summary' => 'Anchor directional narrative on Monthly/Weekly/Daily before dropping to 1H/15M/5M for CHoCH execution.', 'quiz_q' => 'Why analyze Higher Timeframes before Lower Timeframes?', 'quiz_options' => ['HTF liquidity & POIs control structural draw on liquidity', 'LTF always overrides Weekly bias', 'Only 1M charts show trend'], 'answer_idx' => 0],
        ['slug' => 'risk-expectancy', 'category_slug' => 'risk-management', 'category' => 'Risk Management', 'title' => 'Fixed Fractional Risk, R:R & Profit Factor Math', 'summary' => 'Keep risk capped at 0.5%-1.5% per setup so losing streaks cannot breach survival thresholds.', 'quiz_q' => 'At a 1:3 Risk-to-Reward ratio, what is the breakeven win rate?', 'quiz_options' => ['25%', '50%', '75%'], 'answer_idx' => 0],
        ['slug' => 'risk-drawdown', 'category_slug' => 'risk-management', 'category' => 'Risk Management', 'title' => 'Asymmetric Drawdown Recovery & Daily Loss Limits', 'summary' => 'Understand why a 20% drawdown needs +25% gain to recover, and enforce strict max consecutive loss limits daily.', 'quiz_q' => 'How much gain is needed to recover from a 50% drawdown?', 'quiz_options' => ['+100%', '+50%', '+25%'], 'answer_idx' => 0],
        ['slug' => 'psych-discipline', 'category_slug' => 'psychology', 'category' => 'Trading Psychology', 'title' => 'Eliminating FOMO & Revenge Trading', 'summary' => 'Tag emotional state in every journal entry to reveal how impulsive entries degrade expectancy compared to A+ setups.', 'quiz_q' => 'What should follow an unexpected stop-out after hitting your daily max loss?', 'quiz_options' => ['Stop trading for the session and review in journal', 'Double position size immediately', 'Remove stop loss on next trade'], 'answer_idx' => 0],
        ['slug' => 'psych-process', 'category_slug' => 'psychology', 'category' => 'Trading Psychology', 'title' => 'Process-Oriented Execution & Probabilistic Thinking', 'summary' => 'Judge each trade by rule adherence (setup valid, SL defined, size calculated), not isolated single-trade outcomes.', 'quiz_q' => 'What drives long-term consistency across 100 trades?', 'quiz_options' => ['Repeatable ruleset + disciplined risk execution', 'Predicting every candle', 'Changing strategy after 2 losses'], 'answer_idx' => 0],
    ];
}
