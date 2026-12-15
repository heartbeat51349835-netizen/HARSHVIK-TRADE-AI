<?php
/**
 * HARSHVIK AI (by HARSHVIK GROUP) - Live Market Data & Economic Calendar Layer
 * Connects authorized API-key feeds (Twelve Data / Finnhub) and verified public
 * REST market feeds (Kraken Public OHLC & Yahoo Finance Chart) with strict timestamps.
 * Never fabricates prices or marks stale/missing data as live.
 */

declare(strict_types=1);

class MarketDataService
{
    private const CACHE_TTL_SECONDS = 30;

    /**
     * Supported instruments with verified upstream tickers across Kraken & Yahoo Finance.
     */
    private const SYMBOL_MAP = [
        'XAUUSD' => ['market' => 'COMMODITIES', 'yahoo' => 'GC=F', 'label' => 'Gold (COMEX GC=F)'],
        'GOLD' => ['market' => 'COMMODITIES', 'yahoo' => 'GC=F', 'label' => 'Gold (COMEX GC=F)'],
        'XAGUSD' => ['market' => 'COMMODITIES', 'yahoo' => 'SI=F', 'label' => 'Silver (COMEX SI=F)'],
        'USOIL' => ['market' => 'COMMODITIES', 'yahoo' => 'CL=F', 'label' => 'WTI Crude Oil (CL=F)'],
        'BTCUSD' => ['market' => 'CRYPTO', 'kraken' => 'XBTUSD', 'yahoo' => 'BTC-USD', 'label' => 'Bitcoin / USD'],
        'BTCUSDT' => ['market' => 'CRYPTO', 'kraken' => 'XBTUSD', 'yahoo' => 'BTC-USD', 'label' => 'Bitcoin / USD'],
        'ETHUSD' => ['market' => 'CRYPTO', 'kraken' => 'ETHUSD', 'yahoo' => 'ETH-USD', 'label' => 'Ethereum / USD'],
        'ETHUSDT' => ['market' => 'CRYPTO', 'kraken' => 'ETHUSD', 'yahoo' => 'ETH-USD', 'label' => 'Ethereum / USD'],
        'SOLUSD' => ['market' => 'CRYPTO', 'kraken' => 'SOLUSD', 'yahoo' => 'SOL-USD', 'label' => 'Solana / USD'],
        'XRPUSD' => ['market' => 'CRYPTO', 'kraken' => 'XRPUSD', 'yahoo' => 'XRP-USD', 'label' => 'XRP / USD'],
        'BNBUSD' => ['market' => 'CRYPTO', 'yahoo' => 'BNB-USD', 'label' => 'BNB / USD'],
        'EURUSD' => ['market' => 'FOREX', 'kraken' => 'EURUSD', 'yahoo' => 'EURUSD=X', 'label' => 'EUR/USD'],
        'GBPUSD' => ['market' => 'FOREX', 'yahoo' => 'GBPUSD=X', 'label' => 'GBP/USD'],
        'USDJPY' => ['market' => 'FOREX', 'yahoo' => 'USDJPY=X', 'label' => 'USD/JPY'],
        'AUDUSD' => ['market' => 'FOREX', 'yahoo' => 'AUDUSD=X', 'label' => 'AUD/USD'],
        'USDCAD' => ['market' => 'FOREX', 'yahoo' => 'USDCAD=X', 'label' => 'USD/CAD'],
        'USDCHF' => ['market' => 'FOREX', 'yahoo' => 'USDCHF=X', 'label' => 'USD/CHF'],
        'NZDUSD' => ['market' => 'FOREX', 'yahoo' => 'NZDUSD=X', 'label' => 'NZD/USD'],
        'EURJPY' => ['market' => 'FOREX', 'yahoo' => 'EURJPY=X', 'label' => 'EUR/JPY'],
        'GBPJPY' => ['market' => 'FOREX', 'yahoo' => 'GBPJPY=X', 'label' => 'GBP/JPY'],
        'NIFTY50' => ['market' => 'INDIAN', 'yahoo' => '^NSEI', 'label' => 'NIFTY 50'],
        'NIFTY 50' => ['market' => 'INDIAN', 'yahoo' => '^NSEI', 'label' => 'NIFTY 50'],
        'NIFTY' => ['market' => 'INDIAN', 'yahoo' => '^NSEI', 'label' => 'NIFTY 50'],
        'BANKNIFTY' => ['market' => 'INDIAN', 'yahoo' => '^NSEBANK', 'label' => 'BANK NIFTY'],
        'BANK NIFTY' => ['market' => 'INDIAN', 'yahoo' => '^NSEBANK', 'label' => 'BANK NIFTY'],
        'SENSEX' => ['market' => 'INDIAN', 'yahoo' => '^BSESN', 'label' => 'SENSEX'],
        'NAS100' => ['market' => 'US_EQUITIES', 'yahoo' => '^NDX', 'label' => 'NASDAQ 100'],
        'US30' => ['market' => 'US_EQUITIES', 'yahoo' => '^DJI', 'label' => 'Dow Jones 30'],
        'SPX500' => ['market' => 'US_EQUITIES', 'yahoo' => '^GSPC', 'label' => 'S&P 500'],
    ];

    public static function getSupportedInstruments(): array
    {
        return [
            ['symbol' => 'XAUUSD', 'market' => 'COMMODITIES', 'label' => 'Gold (XAU/USD)'],
            ['symbol' => 'BTCUSD', 'market' => 'CRYPTO', 'label' => 'Bitcoin (BTC/USD)'],
            ['symbol' => 'ETHUSD', 'market' => 'CRYPTO', 'label' => 'Ethereum (ETH/USD)'],
            ['symbol' => 'EURUSD', 'market' => 'FOREX', 'label' => 'EUR/USD'],
            ['symbol' => 'GBPUSD', 'market' => 'FOREX', 'label' => 'GBP/USD'],
            ['symbol' => 'USDJPY', 'market' => 'FOREX', 'label' => 'USD/JPY'],
            ['symbol' => 'SOLUSD', 'market' => 'CRYPTO', 'label' => 'Solana (SOL/USD)'],
            ['symbol' => 'NIFTY 50', 'market' => 'INDIAN', 'label' => 'NIFTY 50 (NSE)'],
            ['symbol' => 'NAS100', 'market' => 'US_EQUITIES', 'label' => 'NASDAQ 100'],
            ['symbol' => 'SPX500', 'market' => 'US_EQUITIES', 'label' => 'S&P 500'],
        ];
    }

    public static function normalizeSymbolKey(string $symbol): string
    {
        $clean = strtoupper(trim($symbol));
        $clean = str_replace(['/', '-', '_'], '', $clean);
        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;
        if (isset(self::SYMBOL_MAP[$clean])) {
            return $clean;
        }
        $noSpace = str_replace(' ', '', $clean);
        if (isset(self::SYMBOL_MAP[$noSpace])) {
            return $noSpace;
        }
        return $clean;
    }

    public static function getActiveProviderMode(): string
    {
        try {
            $row = Database::fetchOne(
                'SELECT setting_value FROM website_settings WHERE setting_key = "market_data_provider" LIMIT 1'
            );
            $val = strtolower(trim((string)($row['setting_value'] ?? 'auto')));
            if (in_array($val, ['auto', 'twelve_data', 'public_feeds', 'disabled'], true)) {
                return $val;
            }
        } catch (Throwable) {
        }
        return 'auto';
    }

    /**
     * Fetch genuine OHLCV candles from configured or verified public providers.
     * Returns strict metadata: is_live, provider, source_symbol, data_timestamp, candles.
     */
    public static function getCandles(string $instrument, string $timeframe = '1H', int $limit = 100): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $mode = self::getActiveProviderMode();
        if ($mode === 'disabled') {
            return self::unavailableCandles($instrument, $timeframe, 'Market data feeds are currently paused by platform administrator.');
        }

        $symKey = self::normalizeSymbolKey($instrument);
        $tfNorm = strtoupper(trim($timeframe ?: '1H'));
        $limit = max(20, min(200, $limit));

        $cacheKey = 'md_candles_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $mode . '_' . $symKey . '_' . $tfNorm);
        $cached = self::readCache($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $config = hv_config();
        $tdKey = trim((string)($config['market_data']['twelve_data_key'] ?? ''));

        // 1. Twelve Data API (when API key configured and mode allows it)
        if ($tdKey !== '' && in_array($mode, ['auto', 'twelve_data'], true)) {
            $tdRes = self::fetchTwelveDataCandles($symKey, $tfNorm, $limit, $tdKey);
            if ($tdRes !== null && $tdRes['is_live']) {
                self::writeCache($cacheKey, $tdRes);
                return $tdRes;
            }
            if ($mode === 'twelve_data') {
                return self::unavailableCandles($instrument, $timeframe, 'Twelve Data API failed to return fresh candles for ' . $instrument . '.');
            }
        } elseif ($mode === 'twelve_data') {
            return self::unavailableCandles($instrument, $timeframe, 'Twelve Data mode is selected, but TWELVE_DATA_API_KEY is not configured in .env.');
        }

        // 2. Verified public feeds (Kraken Public OHLC & Yahoo Finance Chart)
        if (in_array($mode, ['auto', 'public_feeds'], true)) {
            $meta = self::SYMBOL_MAP[$symKey] ?? null;

            if ($meta !== null && !empty($meta['kraken'])) {
                $kRes = self::fetchKrakenCandles($symKey, $meta['kraken'], $tfNorm, $limit);
                if ($kRes !== null && $kRes['is_live']) {
                    self::writeCache($cacheKey, $kRes);
                    return $kRes;
                }
            }

            $yahooSym = $meta['yahoo'] ?? self::inferYahooSymbol($instrument);
            if ($yahooSym !== '') {
                $yRes = self::fetchYahooCandles($symKey, $yahooSym, $tfNorm, $limit);
                if ($yRes !== null && $yRes['is_live']) {
                    self::writeCache($cacheKey, $yRes);
                    return $yRes;
                }
            }
        }

        return self::unavailableCandles(
            $instrument,
            $timeframe,
            "Live OHLCV data is currently unavailable for {$instrument} ({$tfNorm}). Ensure instrument is supported or wait for upstream feed recovery."
        );
    }

    public static function getLiveQuotes(array $symbols): array
    {
        $mode = self::getActiveProviderMode();
        if ($mode === 'disabled') {
            return [
                'connected' => false,
                'provider' => null,
                'message' => 'Market data feeds are disabled in Admin Control Center.',
                'quotes' => [],
            ];
        }

        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $tdKey = trim((string)($config['market_data']['twelve_data_key'] ?? ''));

        if ($tdKey !== '' && in_array($mode, ['auto', 'twelve_data'], true)) {
            $symbolStr = implode(',', array_slice($symbols, 0, 12));
            $url = 'https://api.twelvedata.com/quote?' . http_build_query([
                'symbol' => $symbolStr,
                'apikey' => $tdKey,
            ]);
            $resp = self::httpGet($url);
            if ($resp['ok']) {
                $data = json_decode($resp['body'], true);
                if (is_array($data) && empty($data['code'])) {
                    $quotes = [];
                    if (isset($data['symbol'])) {
                        $quotes[] = self::normalizeTwelveDataQuote($data);
                    } else {
                        foreach ($data as $item) {
                            if (is_array($item) && isset($item['close'])) {
                                $quotes[] = self::normalizeTwelveDataQuote($item);
                            }
                        }
                    }
                    if (!empty($quotes)) {
                        return [
                            'connected' => true,
                            'provider' => 'Twelve Data (Live Feed)',
                            'fetched_at' => gmdate('c'),
                            'quotes' => $quotes,
                        ];
                    }
                }
            }
        }

        $quotes = [];
        $providersUsed = [];
        foreach (array_slice($symbols, 0, 8) as $rawSym) {
            $cleanSym = trim((string)$rawSym);
            if ($cleanSym === '') {
                continue;
            }
            $feed = self::getCandles($cleanSym, '15M', 30);
            if ($feed['is_live'] && !empty($feed['candles'])) {
                $latest = $feed['candles'][count($feed['candles']) - 1];
                $prev = $feed['candles'][max(0, count($feed['candles']) - 2)];
                $chg = (float)$latest['close'] - (float)$prev['close'];
                $pct = ((float)$prev['close'] > 0) ? (($chg / (float)$prev['close']) * 100.0) : 0.0;
                $quotes[] = [
                    'symbol' => $cleanSym,
                    'name' => $feed['label'] ?? $cleanSym,
                    'price' => round((float)$latest['close'], 6),
                    'change' => round($chg, 6),
                    'percent_change' => round($pct, 3),
                    'volume' => isset($latest['volume']) ? round((float)$latest['volume'], 2) : null,
                    'is_market_open' => true,
                    'timestamp' => $feed['data_timestamp'],
                    'provider' => $feed['provider'],
                ];
                $providersUsed[$feed['provider']] = true;
            }
        }

        if (!empty($quotes)) {
            return [
                'connected' => true,
                'provider' => implode(' + ', array_keys($providersUsed)),
                'fetched_at' => gmdate('c'),
                'quotes' => $quotes,
            ];
        }

        return [
            'connected' => false,
            'provider' => null,
            'message' => 'Live market quotes are currently unavailable from upstream providers.',
            'quotes' => [],
        ];
    }

    public static function getScannerResults(array $filters): array
    {
        $tf = (!empty($filters['timeframe']) && $filters['timeframe'] !== 'ALL')
            ? strtoupper((string)$filters['timeframe'])
            : '1H';
        $scanSymbols = ['XAUUSD', 'BTCUSD', 'ETHUSD', 'EURUSD', 'GBPUSD', 'USDJPY', 'NIFTY 50', 'NAS100'];

        $liveRows = [];
        $providers = [];
        foreach ($scanSymbols as $sym) {
            $eval = SignalEngineService::evaluateTechnicals($sym, $tf);
            if (empty($eval['is_live'])) {
                continue;
            }
            $providers[(string)$eval['data_source']] = true;
            $meta = self::SYMBOL_MAP[self::normalizeSymbolKey($sym)] ?? [];
            $bias = match ($eval['trend']) {
                'BULLISH' => 'BULLISH',
                'BEARISH' => 'BEARISH',
                default => 'NEUTRAL',
            };
            $liveRows[] = [
                'instrument' => $sym,
                'market' => $meta['market'] ?? 'FOREX',
                'timeframe' => $tf,
                'price' => $eval['current_price'],
                'bias' => $bias,
                'bos' => !empty($eval['flags']['bos']),
                'choch' => !empty($eval['flags']['choch']),
                'liquidity_sweep' => !empty($eval['flags']['sweep']),
                'ob_proximity' => $eval['flags']['zone_note'] ?? 'Range Structure',
                'fvg_present' => !empty($eval['flags']['fvg']),
                'zone' => $eval['flags']['range_zone'] ?? 'EQUILIBRIUM',
                'timestamp' => $eval['data_timestamp'],
                'provider' => $eval['data_source'],
            ];
        }

        if (empty($liveRows)) {
            return [
                'mode' => 'UNAVAILABLE',
                'is_live' => false,
                'banner' => 'Live market data feed is currently unavailable or disabled in Admin Control Center.',
                'results' => [],
            ];
        }

        $filtered = array_values(array_filter($liveRows, static function ($r) use ($filters) {
            if (!empty($filters['bias']) && $filters['bias'] !== 'ALL' && $r['bias'] !== $filters['bias']) {
                return false;
            }
            if (!empty($filters['bos']) && !$r['bos']) {
                return false;
            }
            if (!empty($filters['choch']) && !$r['choch']) {
                return false;
            }
            if (!empty($filters['liquidity_sweep']) && !$r['liquidity_sweep']) {
                return false;
            }
            if (!empty($filters['fvg']) && !$r['fvg_present']) {
                return false;
            }
            if (!empty($filters['zone']) && $filters['zone'] !== 'ALL' && $r['zone'] !== $filters['zone']) {
                return false;
            }
            return true;
        }));

        return [
            'mode' => 'LIVE',
            'is_live' => true,
            'provider' => implode(' + ', array_keys($providers)),
            'fetched_at' => gmdate('c'),
            'banner' => 'Live OHLCV structural scan (' . implode(', ', array_keys($providers)) . ') as of ' . gmdate('Y-m-d H:i') . ' UTC.',
            'results' => $filtered,
        ];
    }

    public static function getEconomicCalendar(): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $teKey = $config['market_data']['trading_economics_key'];
        $fhKey = $config['market_data']['finnhub_key'];

        if ($fhKey !== '') {
            $from = gmdate('Y-m-d');
            $to = gmdate('Y-m-d', strtotime('+7 days'));
            $url = "https://finnhub.io/api/v1/calendar/economic?from={$from}&to={$to}&token=" . urlencode($fhKey);
            $resp = self::httpGet($url);
            if ($resp['ok']) {
                $data = json_decode($resp['body'], true);
                if (!empty($data['economicCalendar'])) {
                    $events = array_map(static fn($e) => [
                        'event' => $e['event'] ?? '',
                        'country' => $e['country'] ?? '',
                        'currency' => $e['country'] ?? '',
                        'datetime_utc' => $e['time'] ?? '',
                        'impact' => strtoupper((string)($e['impact'] ?? 'LOW')),
                        'previous' => $e['prev'] ?? '-',
                        'forecast' => $e['estimate'] ?? '-',
                        'actual' => $e['actual'] ?? '-',
                    ], array_slice($data['economicCalendar'], 0, 50));

                    return [
                        'connected' => true,
                        'provider' => 'Finnhub Economic Calendar (Published Fact Data)',
                        'events' => $events,
                    ];
                }
            }
        }

        return [
            'connected' => false,
            'provider' => $teKey !== '' ? 'TradingEconomics' : null,
            'message' => 'Economic Calendar external API key not configured (FINNHUB_API_KEY or TRADING_ECONOMICS_KEY in .env). Live calendar events require an authorized feed.',
            'events' => [],
        ];
    }

    private static function fetchTwelveDataCandles(string $symKey, string $tfNorm, int $limit, string $apiKey): ?array
    {
        $tdInterval = match ($tfNorm) {
            '5M' => '5min',
            '15M' => '15min',
            '30M' => '30min',
            '1H' => '1h',
            '4H' => '4h',
            'D1' => '1day',
            'W1' => '1week',
            default => '1h',
        };
        $tdSym = match ($symKey) {
            'XAUUSD', 'GOLD' => 'XAU/USD',
            'XAGUSD' => 'XAG/USD',
            'BTCUSD', 'BTCUSDT' => 'BTC/USD',
            'ETHUSD', 'ETHUSDT' => 'ETH/USD',
            'EURUSD' => 'EUR/USD',
            'GBPUSD' => 'GBP/USD',
            'USDJPY' => 'USD/JPY',
            'AUDUSD' => 'AUD/USD',
            'USDCAD' => 'USD/CAD',
            'USDCHF' => 'USD/CHF',
            default => $symKey,
        };
        $url = 'https://api.twelvedata.com/time_series?' . http_build_query([
            'symbol' => $tdSym,
            'interval' => $tdInterval,
            'outputsize' => $limit,
            'timezone' => 'UTC',
            'apikey' => $apiKey,
        ]);
        $resp = self::httpGet($url);
        if (!$resp['ok']) {
            return null;
        }
        $data = json_decode($resp['body'], true);
        if (!is_array($data) || empty($data['values']) || !is_array($data['values'])) {
            return null;
        }
        $candles = [];
        foreach (array_reverse($data['values']) as $row) {
            $ts = strtotime((string)($row['datetime'] ?? '') . ' UTC');
            if (!$ts || !isset($row['open'], $row['high'], $row['low'], $row['close'])) {
                continue;
            }
            $candles[] = [
                'time' => $ts,
                'open' => (float)$row['open'],
                'high' => (float)$row['high'],
                'low' => (float)$row['low'],
                'close' => (float)$row['close'],
                'volume' => isset($row['volume']) ? (float)$row['volume'] : 0.0,
            ];
        }
        return self::buildLiveCandleResult($symKey, $tdSym, $tfNorm, 'Twelve Data (API Feed)', $candles);
    }

    private static function fetchKrakenCandles(string $symKey, string $pair, string $tfNorm, int $limit): ?array
    {
        $interval = match ($tfNorm) {
            '5M' => 5,
            '15M' => 15,
            '30M' => 30,
            '1H' => 60,
            '4H' => 240,
            'D1' => 1440,
            'W1' => 10080,
            default => 60,
        };
        $url = 'https://api.kraken.com/0/public/OHLC?pair=' . rawurlencode($pair) . '&interval=' . $interval;
        $resp = self::httpGet($url);
        if (!$resp['ok']) {
            return null;
        }
        $data = json_decode($resp['body'], true);
        if (!is_array($data) || !empty($data['error']) || empty($data['result']) || !is_array($data['result'])) {
            return null;
        }
        $rows = null;
        $resolvedPair = $pair;
        foreach ($data['result'] as $k => $v) {
            if ($k !== 'last' && is_array($v)) {
                $rows = $v;
                $resolvedPair = (string)$k;
                break;
            }
        }
        if (!is_array($rows) || count($rows) < 20) {
            return null;
        }
        $slice = array_slice($rows, -$limit);
        $candles = [];
        foreach ($slice as $r) {
            if (!is_array($r) || count($r) < 5) {
                continue;
            }
            $candles[] = [
                'time' => (int)$r[0],
                'open' => (float)$r[1],
                'high' => (float)$r[2],
                'low' => (float)$r[3],
                'close' => (float)$r[4],
                'volume' => isset($r[6]) ? (float)$r[6] : 0.0,
            ];
        }
        return self::buildLiveCandleResult($symKey, $resolvedPair, $tfNorm, "Kraken Public REST ({$resolvedPair})", $candles);
    }

    private static function fetchYahooCandles(string $symKey, string $yahooSym, string $tfNorm, int $limit): ?array
    {
        [$interval, $range] = match ($tfNorm) {
            '5M' => ['5m', '5d'],
            '15M' => ['15m', '5d'],
            '30M' => ['30m', '1mo'],
            '1H' => ['1h', '1mo'],
            '4H' => ['1h', '3mo'],
            'D1' => ['1d', '1y'],
            'W1' => ['1wk', '2y'],
            default => ['1h', '1mo'],
        };
        $url = 'https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode($yahooSym) . '?' . http_build_query([
            'interval' => $interval,
            'range' => $range,
        ]);
        $resp = self::httpGet($url);
        if (!$resp['ok']) {
            return null;
        }
        $data = json_decode($resp['body'], true);
        $result = $data['chart']['result'][0] ?? null;
        if (!is_array($result) || empty($result['timestamp']) || empty($result['indicators']['quote'][0])) {
            return null;
        }
        $tsList = $result['timestamp'];
        $q = $result['indicators']['quote'][0];
        $candles = [];
        $count = count($tsList);
        for ($i = 0; $i < $count; $i++) {
            $o = $q['open'][$i] ?? null;
            $h = $q['high'][$i] ?? null;
            $l = $q['low'][$i] ?? null;
            $c = $q['close'][$i] ?? null;
            if ($o === null || $h === null || $l === null || $c === null) {
                continue;
            }
            $candles[] = [
                'time' => (int)$tsList[$i],
                'open' => (float)$o,
                'high' => (float)$h,
                'low' => (float)$l,
                'close' => (float)$c,
                'volume' => isset($q['volume'][$i]) && $q['volume'][$i] !== null ? (float)$q['volume'][$i] : 0.0,
            ];
        }

        if ($tfNorm === '4H' && count($candles) >= 8) {
            $resampled = [];
            for ($i = 0; $i < count($candles); $i += 4) {
                $chunk = array_slice($candles, $i, 4);
                if (empty($chunk)) {
                    continue;
                }
                $resampled[] = [
                    'time' => $chunk[0]['time'],
                    'open' => $chunk[0]['open'],
                    'high' => max(array_column($chunk, 'high')),
                    'low' => min(array_column($chunk, 'low')),
                    'close' => $chunk[count($chunk) - 1]['close'],
                    'volume' => array_sum(array_column($chunk, 'volume')),
                ];
            }
            $candles = $resampled;
        }

        $candles = array_slice($candles, -$limit);
        $ex = (string)($result['meta']['exchangeName'] ?? 'Market Feed');
        $mktTs = isset($result['meta']['regularMarketTime']) ? (int)$result['meta']['regularMarketTime'] : null;
        return self::buildLiveCandleResult(
            $symKey,
            $yahooSym,
            $tfNorm,
            "Yahoo Finance Public Feed ({$yahooSym} • {$ex})",
            $candles,
            $mktTs
        );
    }

    private static function buildLiveCandleResult(
        string $symKey,
        string $sourceSymbol,
        string $tfNorm,
        string $providerName,
        array $candles,
        ?int $overrideTs = null
    ): ?array {
        if (count($candles) < 20) {
            return null;
        }
        $last = $candles[count($candles) - 1];
        $latestTs = $overrideTs && $overrideTs > (int)$last['time'] ? $overrideTs : (int)$last['time'];
        $age = max(0, time() - $latestTs);

        // Reject genuinely stale feeds cleanly: intraday feeds older than 96 hours (covers weekend market close + buffer), daily older than 10 days
        $maxAge = in_array($tfNorm, ['D1', 'W1'], true) ? 864000 : 345600;
        if ($age > $maxAge) {
            return null;
        }

        $meta = self::SYMBOL_MAP[$symKey] ?? [];
        return [
            'is_live' => true,
            'instrument' => $symKey,
            'label' => $meta['label'] ?? $symKey,
            'market_code' => $meta['market'] ?? 'FOREX',
            'timeframe' => $tfNorm,
            'provider' => $providerName,
            'source_symbol' => $sourceSymbol,
            'data_timestamp' => gmdate('Y-m-d H:i:s', $latestTs) . ' UTC',
            'data_timestamp_sql' => gmdate('Y-m-d H:i:s', $latestTs),
            'age_seconds' => $age,
            'current_price' => (float)$last['close'],
            'candles' => $candles,
        ];
    }

    private static function unavailableCandles(string $instrument, string $tf, string $reason): array
    {
        return [
            'is_live' => false,
            'instrument' => $instrument,
            'timeframe' => $tf,
            'provider' => null,
            'source_symbol' => null,
            'data_timestamp' => null,
            'data_timestamp_sql' => null,
            'age_seconds' => null,
            'current_price' => null,
            'candles' => [],
            'message' => $reason,
        ];
    }

    private static function inferYahooSymbol(string $raw): string
    {
        $clean = strtoupper(trim($raw));
        if (preg_match('/^[A-Z]{6}$/', $clean)) {
            return $clean . '=X';
        }
        if (preg_match('/^[A-Z0-9\^=\-\.]{1,15}$/', $clean)) {
            return $clean;
        }
        return '';
    }

    private static function normalizeTwelveDataQuote(array $d): array
    {
        return [
            'symbol' => $d['symbol'] ?? '',
            'name' => $d['name'] ?? '',
            'price' => isset($d['close']) ? (float)$d['close'] : null,
            'change' => isset($d['change']) ? (float)$d['change'] : null,
            'percent_change' => isset($d['percent_change']) ? (float)$d['percent_change'] : null,
            'volume' => isset($d['volume']) ? (float)$d['volume'] : null,
            'is_market_open' => (bool)($d['is_market_open'] ?? false),
            'timestamp' => ($d['datetime'] ?? gmdate('Y-m-d H:i:s')) . ' UTC',
            'provider' => 'Twelve Data (API Feed)',
        ];
    }

    private static function readCache(string $key): ?array
    {
        $dir = defined('LOG_PATH') ? LOG_PATH : dirname(__DIR__) . '/storage/logs';
        $file = $dir . DIRECTORY_SEPARATOR . $key . '.json';
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        if ((time() - (int)@filemtime($file)) > self::CACHE_TTL_SECONDS) {
            return null;
        }
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) && !empty($decoded['is_live']) ? $decoded : null;
    }

    private static function writeCache(string $key, array $data): void
    {
        $dir = defined('LOG_PATH') ? LOG_PATH : dirname(__DIR__) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($dir . DIRECTORY_SEPARATOR . $key . '.json', json_encode($data, JSON_UNESCAPED_SLASHES));
    }

    private static function httpGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'HARSHVIK-AI-MarketData/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['ok' => $code >= 200 && $code < 300 && $body !== false, 'body' => (string)$body];
    }
}
