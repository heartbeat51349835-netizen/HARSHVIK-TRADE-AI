<?php
/**
 * HARSHVIK GROUP - Demo Trading Engine, Margin Accounting & Broker Registry
 * Enforces realistic virtual margin, bid/ask spread, SL/TP & pending triggers, and auto-journal sync.
 */

declare(strict_types=1);

class DemoTradingService
{
    public const DEFAULT_TERMINAL_SYMBOLS = ['EURUSD', 'GBPUSD', 'USDJPY', 'XAUUSD', 'BTCUSD', 'ETHUSD', 'USOIL', 'NAS100', 'NIFTY 50'];

    public const SYMBOL_SPECS = [
        'EURUSD'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.00012, 'digits' => 5, 'quote_usd' => true],
        'GBPUSD'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.00016, 'digits' => 5, 'quote_usd' => true],
        'AUDUSD'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.00015, 'digits' => 5, 'quote_usd' => true],
        'NZDUSD'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.00018, 'digits' => 5, 'quote_usd' => true],
        'USDJPY'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.015,   'digits' => 3, 'quote_jpy' => true, 'base_usd' => true],
        'USDCAD'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.00018, 'digits' => 5, 'quote_base_div' => true, 'base_usd' => true],
        'USDCHF'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.00018, 'digits' => 5, 'quote_base_div' => true, 'base_usd' => true],
        'EURJPY'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.022,   'digits' => 3, 'quote_jpy' => true],
        'GBPJPY'   => ['market' => 'FOREX',       'contract' => 100000.0, 'spread' => 0.028,   'digits' => 3, 'quote_jpy' => true],
        'XAUUSD'   => ['market' => 'COMMODITIES', 'contract' => 100.0,    'spread' => 0.28,    'digits' => 2, 'quote_usd' => true],
        'XAGUSD'   => ['market' => 'COMMODITIES', 'contract' => 5000.0,   'spread' => 0.025,   'digits' => 3, 'quote_usd' => true],
        'USOIL'    => ['market' => 'COMMODITIES', 'contract' => 1000.0,   'spread' => 0.03,    'digits' => 2, 'quote_usd' => true],
        'BTCUSD'   => ['market' => 'CRYPTO',      'contract' => 1.0,      'spread_bps' => 6.0, 'digits' => 2, 'quote_usd' => true],
        'ETHUSD'   => ['market' => 'CRYPTO',      'contract' => 1.0,      'spread_bps' => 8.0, 'digits' => 2, 'quote_usd' => true],
        'SOLUSD'   => ['market' => 'CRYPTO',      'contract' => 1.0,      'spread_bps' => 12.0,'digits' => 2, 'quote_usd' => true],
        'XRPUSD'   => ['market' => 'CRYPTO',      'contract' => 100.0,    'spread_bps' => 12.0,'digits' => 4, 'quote_usd' => true],
        'NAS100'   => ['market' => 'US_EQUITIES', 'contract' => 1.0,      'spread' => 1.80,    'digits' => 2, 'quote_usd' => true],
        'US30'     => ['market' => 'US_EQUITIES', 'contract' => 1.0,      'spread' => 2.50,    'digits' => 2, 'quote_usd' => true],
        'SPX500'   => ['market' => 'US_EQUITIES', 'contract' => 1.0,      'spread' => 0.60,    'digits' => 2, 'quote_usd' => true],
        'NIFTY 50' => ['market' => 'INDIAN',      'contract' => 1.0,      'spread' => 4.0,     'digits' => 2, 'quote_inr' => true],
        'BANK NIFTY' => ['market' => 'INDIAN',    'contract' => 1.0,      'spread' => 8.0,     'digits' => 2, 'quote_inr' => true],
    ];

    public const SUPPORTED_EXTERNAL_BROKERS = [
        ['code' => 'mt5',         'name' => 'MetaTrader 5 Bridge', 'markets' => 'Forex, Metals, Indices, Crypto', 'status' => 'READY_FOR_CREDENTIALS'],
        ['code' => 'ctrader',     'name' => 'cTrader Open API',    'markets' => 'Forex, Metals, Indices',         'status' => 'READY_FOR_CREDENTIALS'],
        ['code' => 'oanda',       'name' => 'OANDA v20 REST',      'markets' => 'Forex, Metals, CFDs',            'status' => 'READY_FOR_CREDENTIALS'],
        ['code' => 'zerodha_kite','name' => 'Zerodha Kite Connect','markets' => 'Indian Equities & Derivatives',  'status' => 'READY_FOR_CREDENTIALS'],
        ['code' => 'dhan',        'name' => 'Dhan HQ API',         'markets' => 'Indian Equities & Options',      'status' => 'READY_FOR_CREDENTIALS'],
    ];

    public static function getAdapterForAccount(array $account): BrokerAdapterInterface
    {
        if (($account['account_mode'] ?? 'demo') === 'demo') {
            return new InternalDemoBrokerAdapter();
        }
        throw new RuntimeException('External live broker execution requires configuring verified broker API credentials.');
    }

    /**
     * Ensure the authenticated user has at least one active Default Demo Account ($10,000 USD, 1:100).
     */
    public static function ensureDefaultDemoAccount(int $userId): array
    {
        SchemaHelper::ensureTerminalSchema();
        $acc = Database::fetchOne(
            "SELECT * FROM trading_accounts WHERE user_id = ? AND status = 'active' ORDER BY is_default DESC, id ASC LIMIT 1",
            [$userId]
        );
        if ($acc !== null) {
            return $acc;
        }
        return self::createDemoAccount($userId, 'Standard Demo #1', 10000.00, 100, true);
    }

    public static function createDemoAccount(int $userId, string $name = 'Demo Account', float $balance = 10000.00, int $leverage = 100, bool $makeDefault = false): array
    {
        SchemaHelper::ensureTerminalSchema();
        $cleanName = Security::sanitizeText($name, 80) ?: 'Standard Demo Account';
        $safeBal = max(100.0, min(1000000.0, round($balance, 2)));
        $allowedLev = [20, 50, 100, 200, 500];
        if (!in_array($leverage, $allowedLev, true)) {
            $leverage = 100;
        }

        if ($makeDefault) {
            Database::execute('UPDATE trading_accounts SET is_default = 0 WHERE user_id = ?', [$userId]);
        }

        $uuid = Security::uuidv4();
        $accNum = 'HVD-' . str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $id = Database::insert(
            "INSERT INTO trading_accounts (uuid, user_id, account_number, account_name, account_mode, currency, leverage, balance, initial_balance, is_default, status)
             VALUES (?, ?, ?, ?, 'demo', 'USD', ?, ?, ?, ?, 'active')",
            [$uuid, $userId, $accNum, $cleanName, $leverage, $safeBal, $safeBal, $makeDefault ? 1 : 0]
        );

        Database::insert(
            "INSERT INTO account_ledger (uuid, account_id, user_id, entry_type, amount, balance_after, note, ref_uuid)
             VALUES (?, ?, ?, 'INITIAL_DEPOSIT', ?, ?, 'Virtual demo account created', ?)",
            [Security::uuidv4(), $id, $userId, $safeBal, $safeBal, $uuid]
        );

        return Database::fetchOne('SELECT * FROM trading_accounts WHERE id = ? LIMIT 1', [$id]) ?: ['id' => $id, 'uuid' => $uuid];
    }

    public static function resetOrTopUpDemoAccount(int $userId, string $accountUuid, string $action, float $amount = 10000.0): array
    {
        SchemaHelper::ensureTerminalSchema();
        $acc = Database::fetchOne(
            "SELECT * FROM trading_accounts WHERE uuid = ? AND user_id = ? AND account_mode = 'demo' AND status = 'active' LIMIT 1",
            [$accountUuid, $userId]
        );
        if ($acc === null) {
            throw new InvalidArgumentException('Demo account not found.');
        }

        $accId = (int)$acc['id'];
        if ($action === 'reset') {
            $openCnt = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM trading_positions WHERE account_id = ? AND status = 'OPEN'", [$accId])['c'] ?? 0);
            if ($openCnt > 0) {
                throw new InvalidArgumentException('Close all open demo positions before resetting account balance.');
            }
            $newBal = max(100.0, min(1000000.0, round($amount > 0 ? $amount : (float)$acc['initial_balance'], 2)));
            Database::execute("UPDATE trading_orders SET status = 'CANCELLED', cancelled_at = UTC_TIMESTAMP() WHERE account_id = ? AND status = 'PENDING'", [$accId]);
            Database::execute('UPDATE trading_accounts SET balance = ?, initial_balance = ? WHERE id = ?', [$newBal, $newBal, $accId]);
            Database::insert(
                "INSERT INTO account_ledger (uuid, account_id, user_id, entry_type, amount, balance_after, note, ref_uuid)
                 VALUES (?, ?, ?, 'RESET', ?, ?, 'Demo account balance reset', ?)",
                [Security::uuidv4(), $accId, $userId, $newBal, $newBal, $accountUuid]
            );
        } elseif ($action === 'topup') {
            $add = max(100.0, min(500000.0, round($amount, 2)));
            $newBal = round((float)$acc['balance'] + $add, 2);
            Database::execute('UPDATE trading_accounts SET balance = ? WHERE id = ?', [$newBal, $accId]);
            Database::insert(
                "INSERT INTO account_ledger (uuid, account_id, user_id, entry_type, amount, balance_after, note, ref_uuid)
                 VALUES (?, ?, ?, 'TOP_UP', ?, ?, 'Virtual demo top-up', ?)",
                [Security::uuidv4(), $accId, $userId, $add, $newBal, $accountUuid]
            );
        } elseif ($action === 'set_default') {
            Database::execute('UPDATE trading_accounts SET is_default = 0 WHERE user_id = ?', [$userId]);
            Database::execute('UPDATE trading_accounts SET is_default = 1 WHERE id = ?', [$accId]);
        }

        return Database::fetchOne('SELECT * FROM trading_accounts WHERE id = ? LIMIT 1', [$accId]) ?: $acc;
    }

    public static function normalizeSymbol(string $symbol): string
    {
        $clean = strtoupper(trim($symbol));
        return str_replace(['/', '-', '_'], '', $clean) === 'NIFTY50' ? 'NIFTY 50' : str_replace(['/', '-', '_'], '', $clean);
    }

    public static function getSpec(string $symbol): array
    {
        $key = self::normalizeSymbol($symbol);
        return self::SYMBOL_SPECS[$key] ?? [
            'market' => 'FOREX',
            'contract' => 1.0,
            'spread_bps' => 10.0,
            'digits' => 4,
            'quote_usd' => true,
        ];
    }

    /**
     * Fetch genuine live market quotes with computed bid/ask spreads. Never fabricates offline prices.
     */
    public static function getTerminalQuotesMap(array $symbols): array
    {
        $normSyms = array_values(array_unique(array_map([self::class, 'normalizeSymbol'], $symbols)));
        $qRes = MarketDataService::getLiveQuotes($normSyms);
        $rawQuotes = $qRes['quotes'] ?? [];
        $map = [];

        foreach ($rawQuotes as $q) {
            $sym = self::normalizeSymbol((string)($q['symbol'] ?? ''));
            $mid = (float)($q['price'] ?? 0);
            if ($sym === '' || $mid <= 0) {
                continue;
            }
            $spec = self::getSpec($sym);
            $spread = isset($spec['spread'])
                ? (float)$spec['spread']
                : ($mid * ((float)($spec['spread_bps'] ?? 8.0) / 10000.0));
            $half = $spread / 2.0;
            $digits = (int)($spec['digits'] ?? 4);
            $bid = round($mid - $half, $digits);
            $ask = round($mid + $half, $digits);

            $map[$sym] = [
                'symbol' => $sym,
                'market_code' => $spec['market'],
                'mid' => round($mid, $digits),
                'bid' => $bid,
                'ask' => $ask,
                'spread_display' => round($ask - $bid, $digits),
                'digits' => $digits,
                'contract_size' => (float)$spec['contract'],
                'percent_change' => $q['percent_change'] ?? null,
                'provider' => (string)($q['provider'] ?? ($qRes['provider'] ?? 'Market Feed')),
                'timestamp_utc' => (string)($q['timestamp'] ?? ($qRes['fetched_at'] ?? gmdate('c'))),
            ];
        }

        return [
            'connected' => count($map) > 0,
            'provider' => $qRes['provider'] ?? null,
            'fetched_at' => gmdate('c'),
            'quotes' => $map,
        ];
    }

    public static function computeRequiredMarginUsd(string $symbol, float $lots, float $price, int $leverage): float
    {
        $spec = self::getSpec($symbol);
        $contract = (float)$spec['contract'];
        if (!empty($spec['base_usd'])) {
            $notionalUsd = $lots * $contract;
        } elseif (!empty($spec['quote_inr'])) {
            $notionalUsd = ($lots * $contract * $price) / 84.0;
        } else {
            $notionalUsd = $lots * $contract * $price;
        }
        return round($notionalUsd / max(1, $leverage), 2);
    }

    public static function computeUnrealizedPnlUsd(array $pos, array $quote): float
    {
        $symbol = (string)$pos['symbol'];
        $spec = self::getSpec($symbol);
        $contract = (float)($pos['contract_size'] ?: $spec['contract']);
        $lots = (float)$pos['volume_lots'];
        $open = (float)$pos['open_price'];
        $side = strtoupper((string)$pos['side']);
        $closeMark = $side === 'BUY' ? (float)$quote['bid'] : (float)$quote['ask'];
        $diff = $side === 'BUY' ? ($closeMark - $open) : ($open - $closeMark);

        if (!empty($spec['quote_jpy']) || !empty($spec['quote_base_div'])) {
            return round(($diff * $lots * $contract) / max(0.0001, $closeMark), 2);
        }
        if (!empty($spec['quote_inr'])) {
            return round(($diff * $lots * $contract) / 84.0, 2);
        }
        return round($diff * $lots * $contract, 2);
    }

    /**
     * Evaluate pending Limit/Stop orders and open SL/TP triggers against current live quotes.
     */
    public static function evaluateAccountEvents(array $account, array $quotesMap): array
    {
        $accId = (int)$account['id'];
        $userId = (int)$account['user_id'];
        $triggeredEvents = [];

        // 1. Evaluate open positions for SL / TP hits
        $openPositions = Database::fetchAll(
            "SELECT * FROM trading_positions WHERE account_id = ? AND status = 'OPEN' ORDER BY id ASC",
            [$accId]
        );
        foreach ($openPositions as $pos) {
            $sym = self::normalizeSymbol((string)$pos['symbol']);
            $q = $quotesMap[$sym] ?? null;
            if ($q === null) {
                continue;
            }
            $side = strtoupper((string)$pos['side']);
            $mark = $side === 'BUY' ? (float)$q['bid'] : (float)$q['ask'];
            $sl = $pos['stop_loss'] !== null ? (float)$pos['stop_loss'] : null;
            $tp = $pos['take_profit'] !== null ? (float)$pos['take_profit'] : null;

            $hitReason = null;
            $execPrice = $mark;
            if ($side === 'BUY') {
                if ($sl !== null && $mark <= $sl) {
                    $hitReason = 'STOP_LOSS';
                    $execPrice = $mark;
                } elseif ($tp !== null && $mark >= $tp) {
                    $hitReason = 'TAKE_PROFIT';
                    $execPrice = $mark;
                }
            } else {
                if ($sl !== null && $mark >= $sl) {
                    $hitReason = 'STOP_LOSS';
                    $execPrice = $mark;
                } elseif ($tp !== null && $mark <= $tp) {
                    $hitReason = 'TAKE_PROFIT';
                    $execPrice = $mark;
                }
            }

            if ($hitReason !== null) {
                $closed = self::finalizePositionClose($account, $pos, $execPrice, $hitReason);
                $triggeredEvents[] = $closed;
                $account = Database::fetchOne('SELECT * FROM trading_accounts WHERE id = ? LIMIT 1', [$accId]) ?: $account;
            }
        }

        // 2. Evaluate pending Limit / Stop orders
        $pendingOrders = Database::fetchAll(
            "SELECT * FROM trading_orders WHERE account_id = ? AND status = 'PENDING' ORDER BY id ASC",
            [$accId]
        );
        foreach ($pendingOrders as $ord) {
            $sym = self::normalizeSymbol((string)$ord['symbol']);
            $q = $quotesMap[$sym] ?? null;
            if ($q === null || $ord['requested_price'] === null) {
                continue;
            }
            $req = (float)$ord['requested_price'];
            $oType = (string)$ord['order_type'];
            $bid = (float)$q['bid'];
            $ask = (float)$q['ask'];

            $shouldTrigger = match ($oType) {
                'BUY_LIMIT' => $ask <= $req,
                'BUY_STOP' => $ask >= $req,
                'SELL_LIMIT' => $bid >= $req,
                'SELL_STOP' => $bid <= $req,
                default => false,
            };
            if (!$shouldTrigger) {
                continue;
            }

            $fillPrice = str_starts_with($oType, 'BUY') ? $ask : $bid;
            $summary = self::computeAccountSummary($account, $quotesMap);
            $neededMargin = self::computeRequiredMarginUsd($sym, (float)$ord['volume_lots'], $fillPrice, (int)$account['leverage']);

            if ($summary['free_margin'] < $neededMargin) {
                Database::execute(
                    "UPDATE trading_orders SET status = 'REJECTED', reject_reason = 'Insufficient free margin at trigger price' WHERE id = ?",
                    [(int)$ord['id']]
                );
                continue;
            }

            Database::execute(
                "UPDATE trading_orders SET status = 'FILLED', executed_price = ?, filled_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'PENDING'",
                [$fillPrice, (int)$ord['id']]
            );
            $spec = self::getSpec($sym);
            Database::insert(
                "INSERT INTO trading_positions (uuid, account_id, user_id, order_id, symbol, market_code, side, volume_lots, contract_size, open_price, stop_loss, take_profit, margin_used, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'OPEN')",
                [
                    Security::uuidv4(),
                    $accId,
                    $userId,
                    (int)$ord['id'],
                    $sym,
                    $ord['market_code'],
                    $ord['side'],
                    (float)$ord['volume_lots'],
                    (float)$spec['contract'],
                    $fillPrice,
                    $ord['stop_loss'],
                    $ord['take_profit'],
                    $neededMargin,
                ]
            );
            $triggeredEvents[] = ['type' => 'ORDER_FILLED', 'symbol' => $sym, 'price' => $fillPrice];
        }

        return $triggeredEvents;
    }

    public static function placeOrder(array $account, array $req): array
    {
        SchemaHelper::ensureTerminalSchema();
        $accId = (int)$account['id'];
        $userId = (int)$account['user_id'];
        $symbol = self::normalizeSymbol((string)($req['symbol'] ?? ''));
        if ($symbol === '') {
            throw new InvalidArgumentException('Trading instrument is required.');
        }

        $spec = self::getSpec($symbol);
        $marketCode = Security::sanitizeText((string)($req['market_code'] ?? $spec['market']), 32) ?: $spec['market'];
        $orderType = strtoupper(trim((string)($req['order_type'] ?? 'MARKET')));
        $side = strtoupper(trim((string)($req['side'] ?? 'BUY')));
        if (!in_array($orderType, ['MARKET', 'BUY_LIMIT', 'SELL_LIMIT', 'BUY_STOP', 'SELL_STOP'], true)) {
            throw new InvalidArgumentException('Unsupported order type.');
        }
        if (!in_array($side, ['BUY', 'SELL'], true)) {
            $side = str_starts_with($orderType, 'SELL') ? 'SELL' : 'BUY';
        }

        $lots = round((float)($req['volume_lots'] ?? 0), 4);
        if ($lots < 0.01 || $lots > 100.0) {
            throw new InvalidArgumentException('Volume must be between 0.01 and 100.00 lots.');
        }

        $sl = isset($req['stop_loss']) && $req['stop_loss'] !== '' && $req['stop_loss'] !== null ? round((float)$req['stop_loss'], (int)$spec['digits']) : null;
        $tp = isset($req['take_profit']) && $req['take_profit'] !== '' && $req['take_profit'] !== null ? round((float)$req['take_profit'], (int)$spec['digits']) : null;
        $reqPrice = isset($req['requested_price']) && $req['requested_price'] !== '' && $req['requested_price'] !== null ? round((float)$req['requested_price'], (int)$spec['digits']) : null;
        $aiUuid = !empty($req['ai_analysis_uuid']) ? Security::sanitizeText((string)$req['ai_analysis_uuid'], 36) : null;

        $qFeed = self::getTerminalQuotesMap([$symbol]);
        $quote = $qFeed['quotes'][$symbol] ?? null;
        if ($quote === null) {
            throw new RuntimeException("Live market quote is currently unavailable for {$symbol}. Market order rejected to protect simulation integrity.");
        }

        $refPrice = $orderType === 'MARKET'
            ? ($side === 'BUY' ? (float)$quote['ask'] : (float)$quote['bid'])
            : ($reqPrice ?? 0.0);
        if ($refPrice <= 0) {
            throw new InvalidArgumentException('Pending orders require a valid requested trigger price.');
        }

        if ($sl !== null) {
            if ($side === 'BUY' && $sl >= $refPrice) {
                throw new InvalidArgumentException('For BUY orders, Stop Loss must be below entry price.');
            }
            if ($side === 'SELL' && $sl <= $refPrice) {
                throw new InvalidArgumentException('For SELL orders, Stop Loss must be above entry price.');
            }
        }
        if ($tp !== null) {
            if ($side === 'BUY' && $tp <= $refPrice) {
                throw new InvalidArgumentException('For BUY orders, Take Profit must be above entry price.');
            }
            if ($side === 'SELL' && $tp >= $refPrice) {
                throw new InvalidArgumentException('For SELL orders, Take Profit must be below entry price.');
            }
        }

        $allSyms = self::getAccountSymbols($accId, [$symbol]);
        $quotesMap = count($allSyms) === 1 ? $qFeed['quotes'] : (self::getTerminalQuotesMap($allSyms)['quotes'] ?? []);
        $summary = self::computeAccountSummary($account, $quotesMap);
        $requiredMargin = self::computeRequiredMarginUsd($symbol, $lots, $refPrice, (int)$account['leverage']);

        if ($summary['free_margin'] < $requiredMargin) {
            throw new InvalidArgumentException(sprintf(
                'Insufficient free margin ($%.2f available, $%.2f required). Reduce lot size or top up demo balance.',
                $summary['free_margin'],
                $requiredMargin
            ));
        }

        $orderUuid = Security::uuidv4();
        $isMarket = ($orderType === 'MARKET');
        $orderId = Database::insert(
            'INSERT INTO trading_orders (uuid, account_id, user_id, symbol, market_code, order_type, side, volume_lots, requested_price, executed_price, stop_loss, take_profit, status, ai_analysis_uuid, filled_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $orderUuid,
                $accId,
                $userId,
                $symbol,
                $marketCode,
                $orderType,
                $side,
                $lots,
                $isMarket ? null : $reqPrice,
                $isMarket ? $refPrice : null,
                $sl,
                $tp,
                $isMarket ? 'FILLED' : 'PENDING',
                $aiUuid,
                $isMarket ? gmdate('Y-m-d H:i:s') : null,
            ]
        );

        $posUuid = null;
        if ($isMarket) {
            $posUuid = Security::uuidv4();
            Database::insert(
                "INSERT INTO trading_positions (uuid, account_id, user_id, order_id, symbol, market_code, side, volume_lots, contract_size, open_price, stop_loss, take_profit, margin_used, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'OPEN')",
                [
                    $posUuid,
                    $accId,
                    $userId,
                    $orderId,
                    $symbol,
                    $marketCode,
                    $side,
                    $lots,
                    (float)$spec['contract'],
                    $refPrice,
                    $sl,
                    $tp,
                    $requiredMargin,
                ]
            );
        }

        return [
            'order_uuid' => $orderUuid,
            'position_uuid' => $posUuid,
            'status' => $isMarket ? 'FILLED' : 'PENDING',
            'executed_price' => $isMarket ? $refPrice : null,
            'margin_required' => $requiredMargin,
        ];
    }

    public static function modifyPosition(array $account, string $posUuid, ?float $sl, ?float $tp): array
    {
        $pos = Database::fetchOne(
            "SELECT * FROM trading_positions WHERE uuid = ? AND account_id = ? AND user_id = ? AND status = 'OPEN' LIMIT 1",
            [$posUuid, (int)$account['id'], (int)$account['user_id']]
        );
        if ($pos === null) {
            throw new InvalidArgumentException('Open position not found.');
        }
        $side = strtoupper((string)$pos['side']);
        $sym = self::normalizeSymbol((string)$pos['symbol']);
        $qFeed = self::getTerminalQuotesMap([$sym]);
        $quote = $qFeed['quotes'][$sym] ?? null;
        if ($quote !== null) {
            $mark = $side === 'BUY' ? (float)$quote['bid'] : (float)$quote['ask'];
            if ($sl !== null && (($side === 'BUY' && $sl >= $mark) || ($side === 'SELL' && $sl <= $mark))) {
                throw new InvalidArgumentException('Stop Loss must sit safely on the losing side of the current market price.');
            }
            if ($tp !== null && (($side === 'BUY' && $tp <= $mark) || ($side === 'SELL' && $tp >= $mark))) {
                throw new InvalidArgumentException('Take Profit must sit on the profit side of the current market price.');
            }
        }
        Database::execute(
            'UPDATE trading_positions SET stop_loss = ?, take_profit = ? WHERE id = ?',
            [$sl, $tp, (int)$pos['id']]
        );
        return Database::fetchOne('SELECT * FROM trading_positions WHERE id = ? LIMIT 1', [(int)$pos['id']]) ?: $pos;
    }

    public static function closePosition(array $account, string $posUuid, string $reason = 'MANUAL'): array
    {
        $pos = Database::fetchOne(
            "SELECT * FROM trading_positions WHERE uuid = ? AND account_id = ? AND user_id = ? AND status = 'OPEN' LIMIT 1",
            [$posUuid, (int)$account['id'], (int)$account['user_id']]
        );
        if ($pos === null) {
            throw new InvalidArgumentException('Open position not found.');
        }

        $sym = self::normalizeSymbol((string)$pos['symbol']);
        $qFeed = self::getTerminalQuotesMap([$sym]);
        $quote = $qFeed['quotes'][$sym] ?? null;
        if ($quote === null) {
            throw new RuntimeException("Live quote unavailable to close {$sym}.");
        }
        $closePrice = strtoupper((string)$pos['side']) === 'BUY' ? (float)$quote['bid'] : (float)$quote['ask'];
        return self::finalizePositionClose($account, $pos, $closePrice, $reason);
    }

    public static function cancelOrder(array $account, string $orderUuid): void
    {
        $affected = Database::execute(
            "UPDATE trading_orders SET status = 'CANCELLED', cancelled_at = UTC_TIMESTAMP()
             WHERE uuid = ? AND account_id = ? AND user_id = ? AND status = 'PENDING'",
            [$orderUuid, (int)$account['id'], (int)$account['user_id']]
        );
        if ($affected === 0) {
            throw new InvalidArgumentException('Pending order not found.');
        }
    }

    public static function getAccountSymbols(int $accId, array $extra = []): array
    {
        $rows1 = Database::fetchAll("SELECT DISTINCT symbol FROM trading_positions WHERE account_id = ? AND status = 'OPEN'", [$accId]);
        $rows2 = Database::fetchAll("SELECT DISTINCT symbol FROM trading_orders WHERE account_id = ? AND status = 'PENDING'", [$accId]);
        $syms = $extra;
        foreach (array_merge($rows1, $rows2) as $r) {
            $syms[] = (string)$r['symbol'];
        }
        return array_values(array_unique(array_filter(array_map([self::class, 'normalizeSymbol'], $syms))));
    }

    public static function computeAccountSummary(array $account, array $quotesMap): array
    {
        $accId = (int)$account['id'];
        $balance = round((float)$account['balance'], 2);
        $openRows = Database::fetchAll(
            "SELECT * FROM trading_positions WHERE account_id = ? AND status = 'OPEN' ORDER BY id DESC",
            [$accId]
        );

        $usedMargin = 0.0;
        $floatingPnl = 0.0;
        $enrichedPositions = [];

        foreach ($openRows as $p) {
            $sym = self::normalizeSymbol((string)$p['symbol']);
            $q = $quotesMap[$sym] ?? null;
            $pnl = $q !== null ? self::computeUnrealizedPnlUsd($p, $q) : 0.0;
            $mark = $q !== null ? (strtoupper((string)$p['side']) === 'BUY' ? $q['bid'] : $q['ask']) : null;
            $usedMargin += (float)$p['margin_used'];
            $floatingPnl += $pnl;
            $enrichedPositions[] = array_merge($p, [
                'current_price' => $mark,
                'unrealized_pnl' => $pnl,
            ]);
        }

        $equity = round($balance + $floatingPnl, 2);
        $usedMargin = round($usedMargin, 2);
        $freeMargin = round($equity - $usedMargin, 2);
        $marginLevel = $usedMargin > 0 ? round(($equity / $usedMargin) * 100, 2) : null;

        return [
            'account' => $account,
            'balance' => $balance,
            'equity' => $equity,
            'used_margin' => $usedMargin,
            'free_margin' => $freeMargin,
            'unrealized_pnl' => round($floatingPnl, 2),
            'margin_level_pct' => $marginLevel,
            'open_positions' => $enrichedPositions,
        ];
    }

    private static function finalizePositionClose(array $account, array $pos, float $closePrice, string $reason): array
    {
        $accId = (int)$account['id'];
        $userId = (int)$account['user_id'];
        $posId = (int)$pos['id'];
        $symbol = self::normalizeSymbol((string)$pos['symbol']);
        $spec = self::getSpec($symbol);
        $contract = (float)($pos['contract_size'] ?: $spec['contract']);
        $lots = (float)$pos['volume_lots'];
        $open = (float)$pos['open_price'];
        $side = strtoupper((string)$pos['side']);
        $diff = $side === 'BUY' ? ($closePrice - $open) : ($open - $closePrice);

        if (!empty($spec['quote_jpy']) || !empty($spec['quote_base_div'])) {
            $realized = round(($diff * $lots * $contract) / max(0.0001, $closePrice), 2);
        } elseif (!empty($spec['quote_inr'])) {
            $realized = round(($diff * $lots * $contract) / 84.0, 2);
        } else {
            $realized = round($diff * $lots * $contract, 2);
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $updatedRows = Database::execute(
                "UPDATE trading_positions SET close_price = ?, realized_pnl = ?, status = 'CLOSED', close_reason = ?, closed_at = UTC_TIMESTAMP()
                 WHERE id = ? AND status = 'OPEN'",
                [$closePrice, $realized, $reason, $posId]
            );
            if ($updatedRows === 0) {
                $pdo->rollBack();
                throw new RuntimeException('Position was already closed.');
            }

            $freshAcc = Database::fetchOne('SELECT balance FROM trading_accounts WHERE id = ? FOR UPDATE', [$accId]);
            $newBalance = round((float)($freshAcc['balance'] ?? $account['balance']) + $realized, 2);
            Database::execute('UPDATE trading_accounts SET balance = ? WHERE id = ?', [$newBalance, $accId]);

            Database::insert(
                "INSERT INTO account_ledger (uuid, account_id, user_id, entry_type, amount, balance_after, note, ref_uuid)
                 VALUES (?, ?, ?, 'TRADE_PNL', ?, ?, ?, ?)",
                [
                    Security::uuidv4(),
                    $accId,
                    $userId,
                    $realized,
                    $newBalance,
                    "{$side} {$lots} {$symbol} closed ({$reason})",
                    $pos['uuid'],
                ]
            );

            // Auto-sync closed demo trade into Trading Journal
            $jDir = $side === 'BUY' ? 'LONG' : 'SHORT';
            $jResult = $realized > 0 ? 'WIN' : ($realized < 0 ? 'LOSS' : 'BREAKEVEN');
            Database::insert(
                'INSERT INTO trading_journals (user_id, market_code, instrument, direction, timeframe, entry_price, stop_loss, take_profit, exit_price, lot_size, risk_percent, pnl_amount, result, strategy, notes, traded_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $userId,
                    (string)$pos['market_code'],
                    $symbol,
                    $jDir,
                    '15M',
                    $open,
                    $pos['stop_loss'] ?? $open,
                    $pos['take_profit'],
                    $closePrice,
                    $lots,
                    1.00,
                    $realized,
                    $jResult,
                    'Demo Terminal Execution',
                    "Auto-logged from Demo Account ({$reason})",
                    (string)$pos['opened_at'],
                ]
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'position_uuid' => $pos['uuid'],
            'symbol' => $symbol,
            'close_price' => $closePrice,
            'realized_pnl' => $realized,
            'close_reason' => $reason,
        ];
    }

    /**
     * Encrypt external broker API credentials with AES-256-GCM keyed from APP_KEY.
     */
    public static function encryptBrokerCredentials(array $creds): string
    {
        $json = json_encode($creds, JSON_UNESCAPED_SLASHES);
        $key = hash('sha256', (string)(hv_config()['app']['key'] ?? 'harshvik-broker-vault'), true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt((string)$json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('Unable to encrypt broker credentials.');
        }
        return base64_encode($iv . $tag . $cipher);
    }
}
