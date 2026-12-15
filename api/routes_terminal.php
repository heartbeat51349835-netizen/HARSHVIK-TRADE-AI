<?php
/**
 * HARSHVIK GROUP - Demo Trading Terminal, Demo Accounts & Future Broker Connection Routes
 */

declare(strict_types=1);

function handle_terminal_routes(string $method, string $route): bool
{
    $prefixes = ['demo-accounts', 'terminal/', 'broker-connections'];
    $matched = false;
    foreach ($prefixes as $p) {
        if ($route === rtrim($p, '/') || str_starts_with($route, $p)) {
            $matched = true;
            break;
        }
    }
    if (!$matched) {
        return false;
    }

    // --- Demo Accounts Management ---
    if ($route === 'demo-accounts' && $method === 'GET') {
        $user = Auth::requireUser();
        $uid = (int)$user['id'];
        DemoTradingService::ensureDefaultDemoAccount($uid);
        $accounts = Database::fetchAll(
            "SELECT * FROM trading_accounts WHERE user_id = ? AND status = 'active' ORDER BY is_default DESC, id ASC",
            [$uid]
        );
        $ledger = Database::fetchAll(
            'SELECT l.*, a.account_number FROM account_ledger l INNER JOIN trading_accounts a ON a.id = l.account_id WHERE l.user_id = ? ORDER BY l.id DESC LIMIT 25',
            [$uid]
        );
        Response::success([
            'accounts' => $accounts,
            'ledger' => $ledger,
        ]);
    }

    if ($route === 'demo-accounts' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $b = Security::readJsonBody();
        $cnt = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM trading_accounts WHERE user_id = ? AND status = 'active'", [(int)$user['id']])['c'] ?? 0);
        if ($cnt >= 5) {
            Response::error('Maximum 5 active Demo Accounts per user allowed.', 422);
        }
        $acc = DemoTradingService::createDemoAccount(
            (int)$user['id'],
            (string)($b['account_name'] ?? 'Demo Trading Account'),
            (float)($b['balance'] ?? 10000),
            (int)($b['leverage'] ?? 100),
            !empty($b['is_default'])
        );
        Response::success($acc, 'Virtual Demo Account created.', 201);
    }

    if (preg_match('#^demo-accounts/([a-f0-9\-]{36})/action$#i', $route, $m) && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $b = Security::readJsonBody();
        $action = (string)($b['action'] ?? '');
        if (!in_array($action, ['reset', 'topup', 'set_default'], true)) {
            Response::error('Unsupported account action.', 422);
        }
        try {
            $acc = DemoTradingService::resetOrTopUpDemoAccount((int)$user['id'], $m[1], $action, (float)($b['amount'] ?? 10000));
            Response::success($acc, 'Demo account updated.');
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    // --- Live Terminal Quotes & Full Workspace Snapshot ---
    if ($route === 'terminal/quotes' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureTerminalSchema();
        $rawSyms = trim((string)($_GET['symbols'] ?? ''));
        $syms = $rawSyms !== '' ? explode(',', $rawSyms) : DemoTradingService::DEFAULT_TERMINAL_SYMBOLS;
        Response::success(DemoTradingService::getTerminalQuotesMap($syms));
    }

    if ($route === 'terminal/workspace' && $method === 'GET') {
        $user = Auth::requireUser();
        $uid = (int)$user['id'];
        $defaultAcc = DemoTradingService::ensureDefaultDemoAccount($uid);
        $accounts = Database::fetchAll(
            "SELECT * FROM trading_accounts WHERE user_id = ? AND status = 'active' ORDER BY is_default DESC, id ASC",
            [$uid]
        );
        $accUuid = trim((string)($_GET['account_uuid'] ?? ''));
        $activeAcc = $defaultAcc;
        foreach ($accounts as $a) {
            if ($accUuid !== '' && $a['uuid'] === $accUuid) {
                $activeAcc = $a;
                break;
            }
        }

        $accId = (int)$activeAcc['id'];
        $watchRows = Database::fetchAll('SELECT instrument FROM watchlists WHERE user_id = ? ORDER BY is_favourite DESC, id DESC LIMIT 8', [$uid]);
        $extraSyms = array_merge(DemoTradingService::DEFAULT_TERMINAL_SYMBOLS, array_column($watchRows, 'instrument'));
        $allSyms = DemoTradingService::getAccountSymbols($accId, $extraSyms);
        $qFeed = DemoTradingService::getTerminalQuotesMap($allSyms);

        $triggered = [];
        if ($qFeed['connected']) {
            $triggered = DemoTradingService::evaluateAccountEvents($activeAcc, $qFeed['quotes']);
            $activeAcc = Database::fetchOne('SELECT * FROM trading_accounts WHERE id = ? LIMIT 1', [$accId]) ?: $activeAcc;
        }

        $summary = DemoTradingService::computeAccountSummary($activeAcc, $qFeed['quotes']);
        $pendingOrders = Database::fetchAll(
            "SELECT * FROM trading_orders WHERE account_id = ? AND status = 'PENDING' ORDER BY id DESC LIMIT 30",
            [$accId]
        );
        $closedPositions = Database::fetchAll(
            "SELECT * FROM trading_positions WHERE account_id = ? AND status = 'CLOSED' ORDER BY closed_at DESC, id DESC LIMIT 30",
            [$accId]
        );

        Response::success([
            'accounts' => $accounts,
            'active_account' => $summary['account'],
            'metrics' => [
                'balance' => $summary['balance'],
                'equity' => $summary['equity'],
                'used_margin' => $summary['used_margin'],
                'free_margin' => $summary['free_margin'],
                'unrealized_pnl' => $summary['unrealized_pnl'],
                'margin_level_pct' => $summary['margin_level_pct'],
            ],
            'quotes' => $qFeed,
            'triggered_events' => $triggered,
            'open_positions' => $summary['open_positions'],
            'pending_orders' => $pendingOrders,
            'closed_positions' => $closedPositions,
            'specs' => DemoTradingService::SYMBOL_SPECS,
        ]);
    }

    // --- Place Market or Pending Order ---
    if ($route === 'terminal/orders' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureTerminalSchema();
        $b = Security::readJsonBody();
        $uid = (int)$user['id'];
        $accUuid = trim((string)($b['account_uuid'] ?? ''));

        $account = $accUuid !== ''
            ? Database::fetchOne("SELECT * FROM trading_accounts WHERE uuid = ? AND user_id = ? AND status = 'active' LIMIT 1", [$accUuid, $uid])
            : DemoTradingService::ensureDefaultDemoAccount($uid);
        if ($account === null) {
            Response::error('Trading account not found.', 404);
        }

        try {
            $adapter = DemoTradingService::getAdapterForAccount($account);
            $res = $adapter->placeOrder($account, $b);
            AuditLogger::log($uid, $user['role_slug'], 'demo_order_placed', 'trading_order', (string)$res['order_uuid'], [
                'symbol' => $b['symbol'] ?? '',
                'order_type' => $b['order_type'] ?? 'MARKET',
                'lots' => $b['volume_lots'] ?? 0,
            ]);
            Response::success($res, $res['status'] === 'FILLED' ? 'Demo order executed.' : 'Pending limit/stop order placed.', 201);
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 503, 'LIVE_MARKET_DATA_UNAVAILABLE');
        }
    }

    // --- Modify Open Position SL / TP ---
    if (preg_match('#^terminal/positions/([a-f0-9\-]{36})$#i', $route, $m) && in_array($method, ['PATCH', 'PUT'], true)) {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $b = Security::readJsonBody();
        $pos = Database::fetchOne('SELECT account_id FROM trading_positions WHERE uuid = ? AND user_id = ? LIMIT 1', [$m[1], (int)$user['id']]);
        if ($pos === null) {
            Response::error('Position not found.', 404);
        }
        $account = Database::fetchOne('SELECT * FROM trading_accounts WHERE id = ? LIMIT 1', [(int)$pos['account_id']]);
        $sl = isset($b['stop_loss']) && $b['stop_loss'] !== '' && $b['stop_loss'] !== null ? (float)$b['stop_loss'] : null;
        $tp = isset($b['take_profit']) && $b['take_profit'] !== '' && $b['take_profit'] !== null ? (float)$b['take_profit'] : null;
        try {
            $updated = DemoTradingService::getAdapterForAccount($account ?: [])->modifyPosition($account ?: [], $m[1], $sl, $tp);
            Response::success($updated, 'Stop Loss / Take Profit updated.');
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    // --- Close Open Position ---
    if (preg_match('#^terminal/positions/([a-f0-9\-]{36})/close$#i', $route, $m) && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $pos = Database::fetchOne('SELECT account_id FROM trading_positions WHERE uuid = ? AND user_id = ? LIMIT 1', [$m[1], (int)$user['id']]);
        if ($pos === null) {
            Response::error('Open position not found.', 404);
        }
        $account = Database::fetchOne('SELECT * FROM trading_accounts WHERE id = ? LIMIT 1', [(int)$pos['account_id']]);
        try {
            $res = DemoTradingService::getAdapterForAccount($account ?: [])->closePosition($account ?: [], $m[1], 'MANUAL');
            Response::success($res, 'Demo position closed and synced to Trading Journal.');
        } catch (RuntimeException $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    // --- Cancel Pending Order ---
    if (preg_match('#^terminal/orders/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $ord = Database::fetchOne('SELECT account_id FROM trading_orders WHERE uuid = ? AND user_id = ? LIMIT 1', [$m[1], (int)$user['id']]);
        if ($ord === null) {
            Response::error('Order not found.', 404);
        }
        $account = Database::fetchOne('SELECT * FROM trading_accounts WHERE id = ? LIMIT 1', [(int)$ord['account_id']]);
        try {
            DemoTradingService::getAdapterForAccount($account ?: [])->cancelOrder($account ?: [], $m[1]);
            Response::success(null, 'Pending order cancelled.');
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    // --- Direct HARSHVIK AI Terminal Copilot (Live Market Structure + Optional Screenshot) ---
    if ($route === 'terminal/ai-copilot' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        AccessControlService::enforce($user, 'ai_chart_analysis');

        $b = Security::readJsonBody();
        $symbol = DemoTradingService::normalizeSymbol((string)($b['symbol'] ?? 'EURUSD'));
        $tf = strtoupper(Security::sanitizeText((string)($b['timeframe'] ?? '1H'), 16) ?: '1H');

        $tech = SignalEngineService::evaluateTechnicals($symbol, $tf);
        if (empty($tech['is_live'])) {
            Response::error((string)($tech['message'] ?? "Live OHLCV data unavailable for {$symbol} ({$tf}). Upload a screenshot in Chart Intelligence for image analysis."), 503, 'LIVE_MARKET_DATA_UNAVAILABLE');
        }

        $sideSuggestion = match ($tech['classification'] ?? 'WAIT') {
            'BUY' => 'BUY',
            'SELL' => 'SELL',
            default => 'WAIT',
        };
        Response::success([
            'symbol' => $symbol,
            'timeframe' => $tf,
            'bias' => $sideSuggestion,
            'trend' => $tech['trend'] ?? 'SIDEWAYS',
            'current_price' => $tech['current_price'],
            'entry_price' => $tech['entry_price'],
            'stop_loss' => $tech['stop_loss'],
            'take_profit' => $tech['take_profit_1'],
            'risk_reward' => $tech['risk_reward'],
            'rationale' => $tech['rationale'],
            'flags' => $tech['flags'] ?? [],
            'data_source' => $tech['data_source'],
            'data_timestamp' => $tech['data_timestamp'],
        ]);
    }

    // --- Future Broker Connections Vault ---
    if ($route === 'broker-connections' && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureTerminalSchema();
        $rows = Database::fetchAll(
            'SELECT uuid, provider_code, label, account_type, server_name, external_account_id, connection_status, last_error, last_synced_at, created_at
             FROM broker_connections WHERE user_id = ? ORDER BY id DESC',
            [(int)$user['id']]
        );
        Response::success([
            'supported_providers' => DemoTradingService::SUPPORTED_EXTERNAL_BROKERS,
            'connections' => $rows,
        ]);
    }

    if ($route === 'broker-connections' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureTerminalSchema();
        $b = Security::readJsonBody();
        $provider = strtolower(trim((string)($b['provider_code'] ?? '')));
        $validCodes = array_column(DemoTradingService::SUPPORTED_EXTERNAL_BROKERS, 'code');
        if (!in_array($provider, $validCodes, true)) {
            Response::error('Unsupported broker provider.', 422);
        }
        $label = Security::sanitizeText((string)($b['label'] ?? strtoupper($provider)), 80);
        $accType = ($b['account_type'] ?? 'demo') === 'live' ? 'live' : 'demo';
        $server = Security::sanitizeText((string)($b['server_name'] ?? ''), 120);
        $extAccId = Security::sanitizeText((string)($b['external_account_id'] ?? ''), 64);
        $apiKey = trim((string)($b['api_key'] ?? ''));
        $apiSecret = trim((string)($b['api_secret'] ?? ''));

        if ($label === '' || $extAccId === '' || $apiKey === '') {
            Response::error('Broker label, external account ID, and API token/key are required.', 422);
        }

        $enc = DemoTradingService::encryptBrokerCredentials([
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'server_name' => $server,
        ]);
        $uuid = Security::uuidv4();
        Database::insert(
            "INSERT INTO broker_connections (uuid, user_id, provider_code, label, account_type, server_name, external_account_id, encrypted_credentials_json, connection_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'configured')",
            [$uuid, (int)$user['id'], $provider, $label, $accType, $server ?: null, $extAccId, $enc]
        );
        AuditLogger::log((int)$user['id'], $user['role_slug'], 'broker_connection_saved', 'broker_connection', $uuid, ['provider' => $provider, 'account_type' => $accType]);
        Response::success(['uuid' => $uuid, 'connection_status' => 'configured'], 'Broker API profile stored securely (AES-256-GCM encrypted). Direct external order routing activates when live bridge adapter is enabled.', 201);
    }

    if (preg_match('#^broker-connections/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        Database::execute('DELETE FROM broker_connections WHERE uuid = ? AND user_id = ?', [$m[1], (int)$user['id']]);
        Response::success(null, 'Broker connection removed.');
    }

    return false;
}
