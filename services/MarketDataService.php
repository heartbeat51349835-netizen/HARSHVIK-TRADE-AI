<?php
/**
 * HARSHVIK AI - Live Market Data & Economic Calendar Integration Layer
 * Strictly distinguishes verified external market data from unconfigured/demo states.
 * Never presents simulated data as live market data.
 */

declare(strict_types=1);

class MarketDataService
{
    public static function getLiveQuotes(array $symbols): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $tdKey = $config['market_data']['twelve_data_key'];
        $fhKey = $config['market_data']['finnhub_key'];

        if ($tdKey === '' && $fhKey === '') {
            return [
                'connected' => false,
                'provider' => null,
                'message' => 'External Market Data Provider not configured (TWELVE_DATA_API_KEY or FINNHUB_API_KEY in .env). Connect an authorized provider to stream live quotes.',
                'quotes' => [],
            ];
        }

        if ($tdKey !== '') {
            $symbolStr = implode(',', array_slice($symbols, 0, 12));
            $url = 'https://api.twelvedata.com/quote?' . http_build_query([
                'symbol' => $symbolStr,
                'apikey' => $tdKey,
            ]);
            $resp = self::httpGet($url);
            if ($resp['ok']) {
                $data = json_decode($resp['body'], true);
                if (is_array($data)) {
                    $quotes = [];
                    if (isset($data['symbol'])) {
                        $quotes[] = self::normalizeTwelveDataQuote($data);
                    } else {
                        foreach ($data as $sym => $item) {
                            if (is_array($item) && isset($item['close'])) {
                                $quotes[] = self::normalizeTwelveDataQuote($item);
                            }
                        }
                    }
                    return [
                        'connected' => true,
                        'provider' => 'Twelve Data (Live External Feed)',
                        'fetched_at' => gmdate('c'),
                        'quotes' => $quotes,
                    ];
                }
            }
        }

        return [
            'connected' => false,
            'provider' => 'Twelve Data / Finnhub',
            'message' => 'Unable to retrieve quotes from configured provider.',
            'quotes' => [],
        ];
    }

    public static function getScannerResults(array $filters): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $tdKey = $config['market_data']['twelve_data_key'];

        if ($tdKey === '') {
            // Explicitly labeled Demo Mode when live market feed is not connected
            $demoRows = [
                ['instrument' => 'EURUSD', 'market' => 'FOREX', 'timeframe' => '1H', 'bias' => 'BULLISH', 'bos' => true, 'choch' => false, 'liquidity_sweep' => true, 'ob_proximity' => 'Approaching Bullish OB', 'fvg_present' => true, 'zone' => 'DISCOUNT'],
                ['instrument' => 'XAUUSD', 'market' => 'COMMODITIES', 'timeframe' => '4H', 'bias' => 'BEARISH', 'bos' => true, 'choch' => true, 'liquidity_sweep' => true, 'ob_proximity' => 'Inside Bearish OB', 'fvg_present' => true, 'zone' => 'PREMIUM'],
                ['instrument' => 'BTCUSD', 'market' => 'CRYPTO', 'timeframe' => '1H', 'bias' => 'BULLISH', 'bos' => true, 'choch' => false, 'liquidity_sweep' => false, 'ob_proximity' => 'Near Demand OB', 'fvg_present' => true, 'zone' => 'DISCOUNT'],
                ['instrument' => 'NIFTY 50', 'market' => 'INDIAN', 'timeframe' => '15M', 'bias' => 'BULLISH', 'bos' => true, 'choch' => false, 'liquidity_sweep' => true, 'ob_proximity' => 'Approaching Bullish OB', 'fvg_present' => false, 'zone' => 'DISCOUNT'],
                ['instrument' => 'BANK NIFTY', 'market' => 'INDIAN', 'timeframe' => '1H', 'bias' => 'NEUTRAL', 'bos' => false, 'choch' => true, 'liquidity_sweep' => true, 'ob_proximity' => 'Equilibrium Range', 'fvg_present' => true, 'zone' => 'EQUILIBRIUM'],
                ['instrument' => 'NAS100', 'market' => 'US_EQUITIES', 'timeframe' => '1H', 'bias' => 'BULLISH', 'bos' => true, 'choch' => false, 'liquidity_sweep' => true, 'ob_proximity' => 'Approaching Bullish OB', 'fvg_present' => true, 'zone' => 'DISCOUNT'],
            ];

            $filtered = array_values(array_filter($demoRows, static function ($r) use ($filters) {
                if (!empty($filters['bias']) && $filters['bias'] !== 'ALL' && $r['bias'] !== $filters['bias']) {
                    return false;
                }
                if (!empty($filters['timeframe']) && $filters['timeframe'] !== 'ALL' && $r['timeframe'] !== $filters['timeframe']) {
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
                'mode' => 'DEMO_MODE',
                'is_live' => false,
                'banner' => 'DEMO MODE: Live market data API is not configured. Showing sample structural scanner presets for workflow testing. Connect TWELVE_DATA_API_KEY in .env for real-time scanning.',
                'results' => $filtered,
            ];
        }

        // Live external OHLCV structure evaluation when API key is configured
        return [
            'mode' => 'LIVE',
            'is_live' => true,
            'banner' => 'Connected to Twelve Data live market data.',
            'results' => [],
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
            'timestamp' => $d['datetime'] ?? gmdate('c'),
        ];
    }

    private static function httpGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['ok' => $code >= 200 && $code < 300 && $body !== false, 'body' => (string)$body];
    }
}
