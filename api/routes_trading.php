<?php
/**
 * HARSHVIK AI - Trading Tools, Journal, Watchlist, Alerts, Scanner, Calendar & Profile Routes
 */

declare(strict_types=1);

function handle_trading_routes(string $method, string $route): bool
{
    // --- Public Markets & Timeframes Config ---
    if ($route === 'config/trading' && $method === 'GET') {
        $markets = Database::fetchAll('SELECT market_code, market_name, instruments_json FROM market_configs WHERE is_enabled = 1 ORDER BY sort_order ASC');
        foreach ($markets as &$m) {
            $m['instruments'] = json_decode((string)$m['instruments_json'], true) ?: [];
            unset($m['instruments_json']);
        }
        $timeframes = Database::fetchAll('SELECT tf_code, tf_label, tf_minutes FROM timeframe_configs WHERE is_enabled = 1 ORDER BY sort_order ASC');
        $hasMn = false;
        foreach ($timeframes as $tf) {
            if (strtoupper((string)$tf['tf_code']) === 'MN') {
                $hasMn = true;
                break;
            }
        }
        if (!$hasMn) {
            $timeframes[] = ['tf_code' => 'MN', 'tf_label' => 'Monthly', 'tf_minutes' => 43200];
        }
        require_once dirname(__DIR__) . '/config/config.php';
        $maxUploadBytes = (int)(hv_config()['app']['max_upload_bytes'] ?? 8388608);
        $concepts = Database::fetchAll('SELECT concept_key, category, name, short_code, is_enabled, annotation_color FROM trading_concepts ORDER BY sort_order ASC');
        Response::success([
            'markets' => $markets,
            'timeframes' => $timeframes,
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

        $unreadNotifs = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0', [$uid])['c'] ?? 0);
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

        Response::success([
            'total_analyses' => $totalAnalyses,
            'recent_analyses' => $recentAnalyses,
            'recent_activity' => $activity,
            'watchlist' => $watchlist,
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
        Response::success(MarketDataService::getLiveQuotes($symbols));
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

    // --- Public & Authenticated Trading Signals ---
    if ($route === 'public/signals' && $method === 'GET') {
        SchemaHelper::ensureSignalsSchema();
        $limit = max(1, min(30, (int)($_GET['limit'] ?? 12)));
        $rows = Database::fetchAll(
            "SELECT uuid, market_code, instrument, timeframe, direction, entry_price, stop_loss, take_profit_1, take_profit_2, take_profit_3, risk_note, formatted_message, trade_status, published_at, created_at
             FROM trading_signals
             WHERE status = 'approved'
             ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT {$limit}"
        );
        Response::success($rows);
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
            $where[] = 'direction = ?';
            $params[] = strtoupper($dir);
        }
        $st = trim((string)($_GET['trade_status'] ?? ''));
        if ($st !== '' && strtoupper($st) !== 'ALL') {
            $where[] = 'trade_status = ?';
            $params[] = strtolower($st);
        }
        $sqlWhere = implode(' AND ', $where);
        $rows = Database::fetchAll(
            "SELECT uuid, source, source_channel, market_code, instrument, timeframe, direction, entry_price, stop_loss, take_profit_1, take_profit_2, take_profit_3, risk_note, raw_message, formatted_message, trade_status, published_at, created_at
             FROM trading_signals
             WHERE {$sqlWhere}
             ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT 100",
            $params
        );
        Response::success($rows);
    }

    // --- Calculator Usage Entitlement Check ---
    if ($route === 'tools/calculator-access' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $entitlement = AccessControlService::enforce($user, 'risk_calculator');
        EntitlementService::consumeAfterSuccess($user, $entitlement, 'risk_calculator');
        Response::success(['unlocked' => true, 'entitlement' => EntitlementService::evaluateFeatureAccess($user, 'risk_calculator')]);
    }

    // --- Notifications & Profile ---
    if ($route === 'notifications' && $method === 'GET') {
        $user = Auth::requireUser();
        $rows = Database::fetchAll('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 40', [(int)$user['id']]);
        Response::success($rows);
    }

    if ($route === 'notifications/read-all' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        Database::execute('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [(int)$user['id']]);
        Response::success(null, 'All notifications marked as read.');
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

    foreach ($rows as $r) {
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
        'win_rate' => $closed > 0 ? round(($wins / $closed) * 100, 2) : 0.0,
        'avg_rr' => $rrCount > 0 ? round($sumRr / $rrCount, 2) : 0.0,
        'gross_profit' => round($grossProfit, 2),
        'gross_loss' => round($grossLoss, 2),
        'profit_factor' => $profitFactor,
        'net_pnl' => round($netPnl, 2),
        'max_drawdown' => round($maxDd, 2),
        'strategy_breakdown' => $byStrategy,
        'monthly_breakdown' => $byMonth,
    ];
}
