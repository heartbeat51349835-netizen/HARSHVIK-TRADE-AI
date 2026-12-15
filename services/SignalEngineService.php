<?php
/**
 * HARSHVIK AI (by HARSHVIK GROUP) - Quantitative Market Structure & Signal Engine
 * Derives technical BUY, SELL, or WAIT / NO TRADE evaluations strictly from verified
 * real-time OHLCV candles returned by MarketDataService. Never fabricates prices or
 * marks stale/missing data as LIVE.
 */

declare(strict_types=1);

class SignalEngineService
{
    /**
     * Evaluate genuine OHLCV candles technically (shared between Signals & Live Scanner).
     */
    public static function evaluateTechnicals(string $instrument, string $timeframe = '1H'): array
    {
        $feed = MarketDataService::getCandles($instrument, $timeframe, 120);
        if (empty($feed['is_live']) || empty($feed['candles'])) {
            return [
                'is_live' => false,
                'instrument' => $instrument,
                'timeframe' => $timeframe,
                'message' => $feed['message'] ?? 'Live market data is currently unavailable.',
            ];
        }

        $candles = $feed['candles'];
        $n = count($candles);
        $closes = array_column($candles, 'close');
        $highs = array_column($candles, 'high');
        $lows = array_column($candles, 'low');

        $currentPrice = (float)$closes[$n - 1];
        $ema20 = self::calcEma($closes, 20);
        $ema50 = self::calcEma($closes, 50);
        $rsi14 = self::calcRsi($closes, 14);
        $atr14 = self::calcAtr($candles, 14);

        $recentSliceHighs = array_slice($highs, max(0, $n - 32));
        $recentSliceLows = array_slice($lows, max(0, $n - 32));
        $rangeHigh = max($recentSliceHighs);
        $rangeLow = min($recentSliceLows);
        $rangeSpan = max(1e-9, $rangeHigh - $rangeLow);
        $rangePosPct = (($currentPrice - $rangeLow) / $rangeSpan) * 100.0;
        $rangeZone = $rangePosPct >= 62.0 ? 'PREMIUM' : ($rangePosPct <= 38.0 ? 'DISCOUNT' : 'EQUILIBRIUM');

        // Detect Swing Highs/Lows (2-bar fractal pivots)
        $swingHigh = null;
        $swingLow = null;
        for ($i = $n - 4; $i >= 2; $i--) {
            if ($swingHigh === null && $highs[$i] > $highs[$i - 1] && $highs[$i] > $highs[$i - 2] && $highs[$i] >= $highs[$i + 1] && $highs[$i] >= $highs[$i + 2]) {
                $swingHigh = (float)$highs[$i];
            }
            if ($swingLow === null && $lows[$i] < $lows[$i - 1] && $lows[$i] < $lows[$i - 2] && $lows[$i] <= $lows[$i + 1] && $lows[$i] <= $lows[$i + 2]) {
                $swingLow = (float)$lows[$i];
            }
            if ($swingHigh !== null && $swingLow !== null) {
                break;
            }
        }
        $swingHigh ??= $rangeHigh;
        $swingLow ??= $rangeLow;

        // Detect recent Break of Structure (BOS) / Sweep / Fair Value Gap across last 6 bars
        $prevHigh = max(array_slice($highs, max(0, $n - 16), 12));
        $prevLow = min(array_slice($lows, max(0, $n - 16), 12));
        $bosBull = $currentPrice > $prevHigh;
        $bosBear = $currentPrice < $prevLow;

        $lastBar = $candles[$n - 1];
        $sweepBull = ((float)$lastBar['low'] < $prevLow && (float)$lastBar['close'] > $prevLow);
        $sweepBear = ((float)$lastBar['high'] > $prevHigh && (float)$lastBar['close'] < $prevHigh);

        $fvgPresent = false;
        for ($i = max(2, $n - 6); $i < $n; $i++) {
            if ($lows[$i] > $highs[$i - 2] || $highs[$i] < $lows[$i - 2]) {
                $fvgPresent = true;
                break;
            }
        }

        // Trend & CHoCH classification
        $bullTrend = ($ema20 > $ema50) && ($currentPrice >= $ema20);
        $bearTrend = ($ema20 < $ema50) && ($currentPrice <= $ema20);
        $trend = $bullTrend ? 'BULLISH' : ($bearTrend ? 'BEARISH' : 'NEUTRAL');
        $choch = ($ema20 > $ema50 && $currentPrice < $ema20 && $sweepBear) || ($ema20 < $ema50 && $currentPrice > $ema20 && $sweepBull);

        $decimals = self::priceDecimals($currentPrice, (string)$feed['instrument']);
        $conditions = [];
        $bullScore = 0;
        $bearScore = 0;

        if ($ema20 > $ema50) {
            $bullScore += 2;
            $conditions[] = sprintf('EMA 20 (%s) above EMA 50 (%s) — Bullish trend slope', number_format($ema20, $decimals, '.', ''), number_format($ema50, $decimals, '.', ''));
        } elseif ($ema20 < $ema50) {
            $bearScore += 2;
            $conditions[] = sprintf('EMA 20 (%s) below EMA 50 (%s) — Bearish trend slope', number_format($ema20, $decimals, '.', ''), number_format($ema50, $decimals, '.', ''));
        }

        if ($currentPrice > $ema20) {
            $bullScore += 1;
            $conditions[] = sprintf('Spot price (%s) trading above EMA 20', number_format($currentPrice, $decimals, '.', ''));
        } elseif ($currentPrice < $ema20) {
            $bearScore += 1;
            $conditions[] = sprintf('Spot price (%s) trading below EMA 20', number_format($currentPrice, $decimals, '.', ''));
        }

        if ($rsi14 >= 52.0 && $rsi14 <= 70.0) {
            $bullScore += 1;
            $conditions[] = sprintf('RSI(14) = %.1f — Constructive bullish momentum', $rsi14);
        } elseif ($rsi14 <= 48.0 && $rsi14 >= 30.0) {
            $bearScore += 1;
            $conditions[] = sprintf('RSI(14) = %.1f — Constructive bearish momentum', $rsi14);
        } elseif ($rsi14 > 72.0) {
            $conditions[] = sprintf('RSI(14) = %.1f — Overbought extension (avoid chasing highs)', $rsi14);
        } elseif ($rsi14 < 28.0) {
            $conditions[] = sprintf('RSI(14) = %.1f — Oversold extension (avoid chasing lows)', $rsi14);
        } else {
            $conditions[] = sprintf('RSI(14) = %.1f — Neutral momentum equilibrium', $rsi14);
        }

        if ($bosBull) {
            $bullScore += 1;
            $conditions[] = sprintf('Bullish Break of Structure above %s', number_format($prevHigh, $decimals, '.', ''));
        } elseif ($bosBear) {
            $bearScore += 1;
            $conditions[] = sprintf('Bearish Break of Structure below %s', number_format($prevLow, $decimals, '.', ''));
        }

        if ($sweepBull) {
            $bullScore += 2;
            $conditions[] = 'Bullish Sell-Side Liquidity sweep + rejection close detected';
        } elseif ($sweepBear) {
            $bearScore += 2;
            $conditions[] = 'Bearish Buy-Side Liquidity sweep + rejection close detected';
        }

        $conditions[] = sprintf('Dealing Range Position: %.0f%% (%s zone between %s and %s)', $rangePosPct, $rangeZone, number_format($rangeLow, $decimals, '.', ''), number_format($rangeHigh, $decimals, '.', ''));

        $classification = 'WAIT';
        if ($bullScore >= 4 && ($bullScore - $bearScore) >= 2 && $rsi14 <= 72.0) {
            $classification = 'BUY';
        } elseif ($bearScore >= 4 && ($bearScore - $bullScore) >= 2 && $rsi14 >= 28.0) {
            $classification = 'SELL';
        }

        $safeAtr = max($atr14, $currentPrice * 0.0012);
        $entryPriceStr = number_format($currentPrice, $decimals, '.', '');
        $entryZone = number_format($currentPrice - 0.15 * $safeAtr, $decimals, '.', '') . ' - ' . number_format($currentPrice + 0.15 * $safeAtr, $decimals, '.', '');
        $slStr = '';
        $tp1Str = '';
        $tp2Str = '';
        $tp3Str = '';
        $rrRatio = '';

        if ($classification === 'BUY') {
            $rawSl = min($swingLow - 0.25 * $safeAtr, $currentPrice - 1.15 * $safeAtr);
            $riskDist = max($safeAtr * 0.8, min($safeAtr * 2.4, $currentPrice - $rawSl));
            $slVal = $currentPrice - $riskDist;
            $tp1Val = $currentPrice + ($riskDist * 1.8);
            $tp2Val = $currentPrice + ($riskDist * 2.6);
            $tp3Val = $currentPrice + ($riskDist * 3.5);
            $slStr = number_format($slVal, $decimals, '.', '');
            $tp1Str = number_format($tp1Val, $decimals, '.', '');
            $tp2Str = number_format($tp2Val, $decimals, '.', '');
            $tp3Str = number_format($tp3Val, $decimals, '.', '');
            $rrRatio = '1 : ' . number_format(($tp1Val - $currentPrice) / max(1e-9, $riskDist), 2);
        } elseif ($classification === 'SELL') {
            $rawSl = max($swingHigh + 0.25 * $safeAtr, $currentPrice + 1.15 * $safeAtr);
            $riskDist = max($safeAtr * 0.8, min($safeAtr * 2.4, $rawSl - $currentPrice));
            $slVal = $currentPrice + $riskDist;
            $tp1Val = $currentPrice - ($riskDist * 1.8);
            $tp2Val = $currentPrice - ($riskDist * 2.6);
            $tp3Val = $currentPrice - ($riskDist * 3.5);
            $slStr = number_format($slVal, $decimals, '.', '');
            $tp1Str = number_format($tp1Val, $decimals, '.', '');
            $tp2Str = number_format($tp2Val, $decimals, '.', '');
            $tp3Str = number_format($tp3Val, $decimals, '.', '');
            $rrRatio = '1 : ' . number_format(($currentPrice - $tp1Val) / max(1e-9, $riskDist), 2);
        } else {
            $rrRatio = 'WAIT / No Setup';
        }

        $zoneNote = $fvgPresent ? "Near {$rangeZone} FVG/Structure" : "{$rangeZone} Dealing Range";

        return [
            'is_live' => true,
            'instrument' => $feed['instrument'],
            'label' => $feed['label'],
            'market_code' => $feed['market_code'],
            'timeframe' => $feed['timeframe'],
            'data_source' => $feed['provider'],
            'data_timestamp' => $feed['data_timestamp'],
            'data_timestamp_sql' => $feed['data_timestamp_sql'],
            'age_seconds' => $feed['age_seconds'],
            'current_price' => $currentPrice,
            'trend' => $trend,
            'classification' => $classification,
            'entry_price' => $entryPriceStr,
            'entry_zone' => $entryZone,
            'stop_loss' => $slStr,
            'take_profit_1' => $tp1Str,
            'take_profit_2' => $tp2Str,
            'take_profit_3' => $tp3Str,
            'risk_reward_ratio' => $rrRatio,
            'indicators' => [
                'ema20' => round($ema20, $decimals),
                'ema50' => round($ema50, $decimals),
                'rsi14' => round($rsi14, 1),
                'atr14' => round($safeAtr, $decimals),
                'range_high' => round($rangeHigh, $decimals),
                'range_low' => round($rangeLow, $decimals),
            ],
            'conditions' => $conditions,
            'flags' => [
                'bos' => $bosBull || $bosBear,
                'choch' => $choch,
                'sweep' => $sweepBull || $sweepBear,
                'fvg' => $fvgPresent,
                'range_zone' => $rangeZone,
                'zone_note' => $zoneNote,
            ],
        ];
    }

    /**
     * Generate & persist a verified signal (BUY / SELL / WAIT) using live OHLCV data.
     */
    public static function generateAndStoreSignal(string $instrument, string $timeframe, int $userId, bool $withAiRationale = true): array
    {
        SchemaHelper::ensureSignalsSchema();
        $eval = self::evaluateTechnicals($instrument, $timeframe);
        if (empty($eval['is_live'])) {
            return [
                'ok' => false,
                'error_code' => 'LIVE_MARKET_DATA_UNAVAILABLE',
                'message' => $eval['message'] ?? 'Live market data unavailable; cannot generate a verified signal.',
            ];
        }

        $cls = $eval['classification']; // BUY | SELL | WAIT
        $technicalSummary = implode(' | ', array_slice($eval['conditions'], 0, 4));
        $rationale = sprintf(
            'Technical Market Analysis (%s %s at %s UTC via %s): Spot %s. %s.',
            $eval['instrument'],
            $eval['timeframe'],
            $eval['data_timestamp'],
            $eval['data_source'],
            $eval['entry_price'],
            $cls === 'WAIT'
                ? 'Market structure shows mixed confluence or extension; WAIT / NO TRADE is advised until displacement and clean R:R confirm.'
                : $technicalSummary
        );

        // Optional AI interpretation strictly grounded in computed levels (fallback safely if AI unavailable)
        if ($withAiRationale && GeminiService::isConfigured()) {
            try {
                $aiNote = GeminiService::interpretSignalTechnicals($eval, $userId);
                if ($aiNote !== '') {
                    $rationale .= "\n\nAI Context Note: " . $aiNote;
                }
            } catch (Throwable) {
            }
        }

        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::expirySecondsForTf($eval['timeframe']));
        $uuid = Security::uuidv4();
        $hashSeed = strtoupper($eval['market_code'] . '|' . $eval['instrument'] . '|' . $eval['timeframe'] . '|' . $cls . '|' . $eval['entry_price'] . '|' . gmdate('Y-m-d-H'));
        $contentHash = hash('sha256', $hashSeed);

        $existingRecent = Database::fetchOne(
            'SELECT * FROM trading_signals WHERE content_hash = ? LIMIT 1',
            [$contentHash]
        );
        if ($existingRecent !== null) {
            return [
                'ok' => true,
                'reused' => true,
                'signal' => self::formatSignalRow($existingRecent),
            ];
        }

        $riskNote = $cls === 'WAIT'
            ? 'No active trade entry triggered. Preserve capital until structure aligns with >= 1:1.5 R:R. Market data via ' . $eval['data_source'] . '.'
            : 'Verify spread, liquidity, and risk size (max 0.5%-1% per trade) on your broker terminal before execution. Educational research only.';

        $id = Database::insert(
            'INSERT INTO trading_signals (
                uuid, source, source_channel, content_hash, market_code, instrument, timeframe,
                direction, signal_classification, entry_price, entry_zone, stop_loss,
                take_profit_1, take_profit_2, take_profit_3, risk_reward_ratio,
                rationale, technical_conditions_json, risk_note, formatted_message,
                data_source, data_timestamp, is_live_data, status, trade_status, expires_at, created_by, published_at
            ) VALUES (?, "market_engine", "HARSHVIK Quant Engine", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, "approved", ?, ?, ?, ?)',
            [
                $uuid,
                $contentHash,
                $eval['market_code'],
                $eval['instrument'],
                $eval['timeframe'],
                $cls,
                $cls,
                $eval['entry_price'],
                $eval['entry_zone'],
                $eval['stop_loss'] ?: null,
                $eval['take_profit_1'] ?: null,
                $eval['take_profit_2'] ?: null,
                $eval['take_profit_3'] ?: null,
                $eval['risk_reward_ratio'],
                $rationale,
                json_encode($eval['conditions'], JSON_UNESCAPED_UNICODE),
                $riskNote,
                $rationale,
                $eval['data_source'],
                $eval['data_timestamp_sql'],
                $cls === 'WAIT' ? 'closed' : 'active',
                $expiresAt,
                $userId,
                gmdate('Y-m-d H:i:s'),
            ]
        );

        $row = Database::fetchOne('SELECT * FROM trading_signals WHERE id = ? LIMIT 1', [$id]);
        return [
            'ok' => true,
            'reused' => false,
            'signal' => self::formatSignalRow($row ?: []),
        ];
    }

    /**
     * Map DB row to API shape with normalized LIVE / CLOSED / INVALIDATED / EXPIRED status
     * and live expiry evaluation (never displaying expired/stale engine signals as LIVE).
     */
    public static function formatSignalRow(array $row): array
    {
        if (empty($row)) {
            return [];
        }
        $rawStatus = strtolower(trim((string)($row['trade_status'] ?? 'active')));
        $cls = strtoupper(trim((string)($row['signal_classification'] ?? $row['direction'] ?? 'BUY')));
        $expiresTs = !empty($row['expires_at']) ? strtotime((string)$row['expires_at'] . ' UTC') : null;

        $lifecycle = match ($rawStatus) {
            'target_hit', 'closed' => 'CLOSED',
            'stopped_out', 'invalidated' => 'INVALIDATED',
            'cancelled', 'expired' => 'EXPIRED',
            default => ($cls === 'WAIT' ? 'CLOSED' : 'LIVE'),
        };

        if ($lifecycle === 'LIVE' && $expiresTs !== null && $expiresTs <= time()) {
            $lifecycle = 'EXPIRED';
            if (!empty($row['uuid'])) {
                try {
                    Database::execute('UPDATE trading_signals SET trade_status = "expired" WHERE uuid = ?', [$row['uuid']]);
                } catch (Throwable) {
                }
            }
        }

        // If market_engine signal wasn't backed by live data, never present it as LIVE
        if (($row['source'] ?? '') === 'market_engine' && empty($row['is_live_data']) && $lifecycle === 'LIVE') {
            $lifecycle = 'EXPIRED';
        }

        $conditions = [];
        if (!empty($row['technical_conditions_json'])) {
            $decoded = json_decode((string)$row['technical_conditions_json'], true);
            if (is_array($decoded)) {
                $conditions = $decoded;
            }
        }

        $rr = (string)($row['risk_reward_ratio'] ?? '');
        if ($rr === '' && !empty($row['entry_price']) && !empty($row['stop_loss']) && !empty($row['take_profit_1'])) {
            $e = (float)preg_replace('/[^0-9.\-]/', '', (string)$row['entry_price']);
            $sl = (float)preg_replace('/[^0-9.\-]/', '', (string)$row['stop_loss']);
            $tp = (float)preg_replace('/[^0-9.\-]/', '', (string)$row['take_profit_1']);
            $risk = abs($e - $sl);
            if ($risk > 0) {
                $rr = '1 : ' . number_format(abs($tp - $e) / $risk, 2);
            }
        }

        $row['signal_classification'] = $cls;
        $row['lifecycle_status'] = $lifecycle;
        $row['risk_reward_ratio'] = $rr ?: ($cls === 'WAIT' ? 'WAIT / No Setup' : '—');
        $row['technical_conditions'] = $conditions;
        $row['is_live_data'] = !empty($row['is_live_data']);
        $row['is_pinned'] = !empty($row['is_pinned']);
        $row['origin_label'] = ($row['source'] ?? '') === 'market_engine' ? 'AI GENERATED' : 'ADMIN';
        $row['chart_image_url'] = !empty($row['chart_image_path']) ? ('/api/signals/media/admin/' . ($row['uuid'] ?? '')) : null;
        return $row;
    }

    private static function expirySecondsForTf(string $tf): int
    {
        return match (strtoupper($tf)) {
            '1M' => 1800,
            '3M' => 3600,
            '5M' => 7200,
            '15M' => 14400,
            '30M' => 28800,
            '45M' => 32400,
            '1H' => 43200,
            '2H' => 86400,
            '4H' => 172800,
            '6H' => 216000,
            '8H' => 259200,
            '12H' => 345600,
            'D1' => 604800,
            'W1' => 1209600,
            'MN' => 2592000,
            default => 43200,
        };
    }

    private static function priceDecimals(float $price, string $instrument): int
    {
        if (str_contains($instrument, 'JPY')) {
            return 3;
        }
        if ($price >= 1000) {
            return 2;
        }
        if ($price >= 20) {
            return 2;
        }
        if ($price >= 5) {
            return 3;
        }
        return 5;
    }

    private static function calcEma(array $values, int $period): float
    {
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        if ($n < $period) {
            return array_sum($values) / $n;
        }
        $k = 2.0 / ($period + 1);
        $ema = array_sum(array_slice($values, 0, $period)) / $period;
        for ($i = $period; $i < $n; $i++) {
            $ema = ((float)$values[$i] * $k) + ($ema * (1.0 - $k));
        }
        return $ema;
    }

    private static function calcRsi(array $closes, int $period = 14): float
    {
        $n = count($closes);
        if ($n <= $period) {
            return 50.0;
        }
        $gains = 0.0;
        $losses = 0.0;
        for ($i = 1; $i <= $period; $i++) {
            $diff = (float)$closes[$i] - (float)$closes[$i - 1];
            if ($diff >= 0) {
                $gains += $diff;
            } else {
                $losses += abs($diff);
            }
        }
        $avgGain = $gains / $period;
        $avgLoss = $losses / $period;
        for ($i = $period + 1; $i < $n; $i++) {
            $diff = (float)$closes[$i] - (float)$closes[$i - 1];
            $g = $diff > 0 ? $diff : 0.0;
            $l = $diff < 0 ? abs($diff) : 0.0;
            $avgGain = (($avgGain * ($period - 1)) + $g) / $period;
            $avgLoss = (($avgLoss * ($period - 1)) + $l) / $period;
        }
        if ($avgLoss <= 1e-12) {
            return 100.0;
        }
        $rs = $avgGain / $avgLoss;
        return 100.0 - (100.0 / (1.0 + $rs));
    }

    private static function calcAtr(array $candles, int $period = 14): float
    {
        $n = count($candles);
        if ($n < 2) {
            return 0.0;
        }
        $trs = [];
        for ($i = 1; $i < $n; $i++) {
            $h = (float)$candles[$i]['high'];
            $l = (float)$candles[$i]['low'];
            $pc = (float)$candles[$i - 1]['close'];
            $trs[] = max($h - $l, abs($h - $pc), abs($l - $pc));
        }
        $slice = array_slice($trs, -$period);
        return count($slice) ? (array_sum($slice) / count($slice)) : 0.0;
    }
}
