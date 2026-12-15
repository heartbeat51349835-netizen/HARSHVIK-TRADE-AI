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

    /**
     * Complete 15-timeframe catalog supported consistently across TradingView & Market Engine.
     */
    public const SUPPORTED_TIMEFRAMES = [
        ['tf_code' => '1M',  'tf_label' => '1 Minute',   'tf_minutes' => 1,     'tv' => '1'],
        ['tf_code' => '3M',  'tf_label' => '3 Minutes',  'tf_minutes' => 3,     'tv' => '3'],
        ['tf_code' => '5M',  'tf_label' => '5 Minutes',  'tf_minutes' => 5,     'tv' => '5'],
        ['tf_code' => '15M', 'tf_label' => '15 Minutes', 'tf_minutes' => 15,    'tv' => '15'],
        ['tf_code' => '30M', 'tf_label' => '30 Minutes', 'tf_minutes' => 30,    'tv' => '30'],
        ['tf_code' => '45M', 'tf_label' => '45 Minutes', 'tf_minutes' => 45,    'tv' => '45'],
        ['tf_code' => '1H',  'tf_label' => '1 Hour',     'tf_minutes' => 60,    'tv' => '60'],
        ['tf_code' => '2H',  'tf_label' => '2 Hours',    'tf_minutes' => 120,   'tv' => '120'],
        ['tf_code' => '4H',  'tf_label' => '4 Hours',    'tf_minutes' => 240,   'tv' => '240'],
        ['tf_code' => '6H',  'tf_label' => '6 Hours',    'tf_minutes' => 360,   'tv' => '360'],
        ['tf_code' => '8H',  'tf_label' => '8 Hours',    'tf_minutes' => 480,   'tv' => '480'],
        ['tf_code' => '12H', 'tf_label' => '12 Hours',   'tf_minutes' => 720,   'tv' => '720'],
        ['tf_code' => 'D1',  'tf_label' => '1 Day',      'tf_minutes' => 1440,  'tv' => 'D'],
        ['tf_code' => 'W1',  'tf_label' => '1 Week',     'tf_minutes' => 10080, 'tv' => 'W'],
        ['tf_code' => 'MN',  'tf_label' => '1 Month',    'tf_minutes' => 43200, 'tv' => 'M'],
    ];

    public static function isSupportedTimeframe(string $tfCode): bool
    {
        $up = strtoupper(trim($tfCode));
        foreach (self::SUPPORTED_TIMEFRAMES as $t) {
            if ($t['tf_code'] === $up) {
                return true;
            }
        }
        return false;
    }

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
        if (!self::isSupportedTimeframe($tfNorm)) {
            return self::unavailableCandles($instrument, $tfNorm, "Unsupported timeframe '{$tfNorm}'. Select a supported interval from 1M to MN.");
        }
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
        [$tdInterval, $bucketSec, $fetchMult] = match ($tfNorm) {
            '1M' => ['1min', 0, 1],
            '3M' => ['1min', 180, 3],
            '5M' => ['5min', 0, 1],
            '15M' => ['15min', 0, 1],
            '30M' => ['30min', 0, 1],
            '45M' => ['45min', 0, 1],
            '1H' => ['1h', 0, 1],
            '2H' => ['2h', 0, 1],
            '4H' => ['4h', 0, 1],
            '6H' => ['1h', 21600, 6],
            '8H' => ['8h', 0, 1],
            '12H' => ['1h', 43200, 12],
            'D1' => ['1day', 0, 1],
            'W1' => ['1week', 0, 1],
            'MN' => ['1month', 0, 1],
            default => [null, 0, 1],
        };
        if ($tdInterval === null) {
            return null;
        }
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
            'outputsize' => min(500, $limit * $fetchMult),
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
        if ($bucketSec > 0) {
            $candles = self::resampleCandlesByBucket($candles, $bucketSec);
        }
        $candles = array_slice($candles, -$limit);
        return self::buildLiveCandleResult($symKey, $tdSym, $tfNorm, 'Twelve Data (API Feed)', $candles);
    }

    private static function fetchKrakenCandles(string $symKey, string $pair, string $tfNorm, int $limit): ?array
    {
        [$interval, $bucketSec, $monthly] = match ($tfNorm) {
            '1M' => [1, 0, false],
            '3M' => [1, 180, false],
            '5M' => [5, 0, false],
            '15M' => [15, 0, false],
            '30M' => [30, 0, false],
            '45M' => [15, 2700, false],
            '1H' => [60, 0, false],
            '2H' => [60, 7200, false],
            '4H' => [240, 0, false],
            '6H' => [60, 21600, false],
            '8H' => [60, 28800, false],
            '12H' => [60, 43200, false],
            'D1' => [1440, 0, false],
            'W1' => [10080, 0, false],
            'MN' => [1440, 0, true],
            default => [0, 0, false],
        };
        if ($interval <= 0) {
            return null;
        }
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
        $candles = [];
        foreach ($rows as $r) {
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
        if ($monthly) {
            $candles = self::resampleCandlesMonthly($candles);
        } elseif ($bucketSec > 0) {
            $candles = self::resampleCandlesByBucket($candles, $bucketSec);
        }
        $candles = array_slice($candles, -$limit);
        return self::buildLiveCandleResult($symKey, $resolvedPair, $tfNorm, "Kraken Public REST ({$resolvedPair})", $candles);
    }

    private static function fetchYahooCandles(string $symKey, string $yahooSym, string $tfNorm, int $limit): ?array
    {
        [$interval, $range, $bucketSec] = match ($tfNorm) {
            '1M' => ['1m', '5d', 0],
            '3M' => ['1m', '5d', 180],
            '5M' => ['5m', '5d', 0],
            '15M' => ['15m', '1mo', 0],
            '30M' => ['30m', '1mo', 0],
            '45M' => ['15m', '1mo', 2700],
            '1H' => ['1h', '1mo', 0],
            '2H' => ['1h', '3mo', 7200],
            '4H' => ['1h', '6mo', 14400],
            '6H' => ['1h', '6mo', 21600],
            '8H' => ['1h', '6mo', 28800],
            '12H' => ['1h', '6mo', 43200],
            'D1' => ['1d', '2y', 0],
            'W1' => ['1wk', '5y', 0],
            'MN' => ['1mo', '5y', 0],
            default => [null, '', 0],
        };
        if ($interval === null) {
            return null;
        }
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

        if ($bucketSec > 0) {
            $candles = self::resampleCandlesByBucket($candles, $bucketSec);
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

    private static function resampleCandlesByBucket(array $candles, int $bucketSec): array
    {
        if ($bucketSec <= 0 || empty($candles)) {
            return $candles;
        }
        $buckets = [];
        foreach ($candles as $c) {
            $b = intdiv((int)$c['time'], $bucketSec) * $bucketSec;
            if (!isset($buckets[$b])) {
                $buckets[$b] = [
                    'time' => $b,
                    'open' => (float)$c['open'],
                    'high' => (float)$c['high'],
                    'low' => (float)$c['low'],
                    'close' => (float)$c['close'],
                    'volume' => (float)($c['volume'] ?? 0.0),
                ];
            } else {
                $buckets[$b]['high'] = max($buckets[$b]['high'], (float)$c['high']);
                $buckets[$b]['low'] = min($buckets[$b]['low'], (float)$c['low']);
                $buckets[$b]['close'] = (float)$c['close'];
                $buckets[$b]['volume'] += (float)($c['volume'] ?? 0.0);
            }
        }
        return array_values($buckets);
    }

    private static function resampleCandlesMonthly(array $candles): array
    {
        if (empty($candles)) {
            return [];
        }
        $buckets = [];
        foreach ($candles as $c) {
            $key = gmdate('Y-m-01', (int)$c['time']);
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'time' => strtotime($key . ' 00:00:00 UTC') ?: (int)$c['time'],
                    'open' => (float)$c['open'],
                    'high' => (float)$c['high'],
                    'low' => (float)$c['low'],
                    'close' => (float)$c['close'],
                    'volume' => (float)($c['volume'] ?? 0.0),
                ];
            } else {
                $buckets[$key]['high'] = max($buckets[$key]['high'], (float)$c['high']);
                $buckets[$key]['low'] = min($buckets[$key]['low'], (float)$c['low']);
                $buckets[$key]['close'] = (float)$c['close'];
                $buckets[$key]['volume'] += (float)($c['volume'] ?? 0.0);
            }
        }
        return array_values($buckets);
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

        // Freshness thresholds by timeframe cadence (accounts for weekend close on intraday / open monthly candle)
        $maxAge = match ($tfNorm) {
            'MN' => 3456000,
            'W1' => 1209600,
            'D1' => 864000,
            default => 345600,
        };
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
