<?php
/**
 * HARSHVIK GROUP - OpenAI Vision SMC/ICT Analysis & Assistant Engine
 * Strictly enforces Administrator System Instructions, Enabled Concepts,
 * Output Length, and Anti-Hallucination rules.
 */

declare(strict_types=1);

class OpenAIService
{
    public static function isConfigured(): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        return !empty($config['openai']['api_key']);
    }

    public static function getActiveConfig(): array
    {
        $instruction = Database::fetchOne(
            'SELECT * FROM ai_instructions WHERE is_active = 1 ORDER BY id DESC LIMIT 1'
        );
        if ($instruction === null) {
            throw new RuntimeException('Active AI instruction configuration missing.');
        }

        $concepts = Database::fetchAll(
            'SELECT * FROM trading_concepts ORDER BY sort_order ASC'
        );
        $enabledConcepts = array_values(array_filter($concepts, static fn($c) => (int)$c['is_enabled'] === 1));
        $promptVersion = Database::fetchOne('SELECT id, version_tag FROM prompt_versions ORDER BY id DESC LIMIT 1');

        return [
            'instruction' => $instruction,
            'all_concepts' => $concepts,
            'enabled_concepts' => $enabledConcepts,
            'prompt_version_id' => $promptVersion ? (int)$promptVersion['id'] : null,
            'prompt_version_tag' => $promptVersion['version_tag'] ?? 'v1.0.0',
        ];
    }

    /**
     * Analyze a single chart screenshot using OpenAI Vision.
     */
    public static function analyzeSingleChart(
        string $imageAbsPath,
        string $mimeType,
        string $market,
        string $instrument,
        string $timeframe,
        string $requestedDepth,
        int $userId,
        bool $isTestRecord = false
    ): array {
        if (!self::isConfigured()) {
            Response::error(
                'OpenAI API key is not configured in .env (OPENAI_API_KEY). Configure your server-side OpenAI API key to run live chart analysis.',
                503,
                'OPENAI_NOT_CONFIGURED'
            );
        }

        $aiCfg = self::getActiveConfig();
        $inst = $aiCfg['instruction'];
        $enabledConcepts = $aiCfg['enabled_concepts'];
        $enabledKeys = array_map(static fn($c) => $c['concept_key'], $enabledConcepts);

        $systemPrompt = self::buildChartSystemPrompt($inst, $enabledConcepts);
        $userPrompt = sprintf(
            "Analyze this uploaded chart screenshot.\nMarket: %s\nInstrument: %s\nTimeframe: %s\nAnalysis Depth: %s\n\n" .
            "Strictly analyze ONLY what is visually verifiable in this screenshot. Never invent prices, levels, indicators, or patterns. " .
            "Analyze visible market trend, market structure (HH/HL/LH/LL, BOS, CHoCH), support/resistance, Order Blocks, FVG, Liquidity (BSL/SSL), and candlestick patterns (limited strictly to enabled concepts).\n" .
            "Return strictly valid JSON with keys:\n" .
            "- image_quality: 'clear'|'unclear'|'insufficient'\n" .
            "- quality_note: string\n" .
            "- market_trend: 'UPTREND'|'DOWNTREND'|'RANGING'|'Not Identifiable from the uploaded chart.'\n" .
            "- market_bias: 'BULLISH'|'BEARISH'|'NEUTRAL'|'Not Identifiable from the uploaded chart.'\n" .
            "- market_structure_summary: string\n" .
            "- candlestick_observations: string\n" .
            "- key_zones: array of {zone_type, price_or_region, rationale} ONLY if supported by the uploaded chart (empty array if none clear)\n" .
            "- trade_plan: {possible_entry, stop_loss, take_profit, invalidation_note} — ONLY include specific price values when the price axis and setup structure are clearly visible on the chart; otherwise set each unsupported field to 'Not Identifiable from the uploaded chart.'\n" .
            "- points_of_interest: array of concise strings\n" .
            "- concepts: object keyed strictly by enabled concept_keys: [%s]\n" .
            "- annotations: array of {concept_key, label, status ('confirmed'|'possible'), x_pct (0-100), y_pct (0-100), w_pct (0-100), h_pct (0-100), shape ('rect'|'line'|'pin'), color, explanation}\n" .
            "- risk_note: string",
            $market,
            $instrument,
            $timeframe,
            $requestedDepth ?: $inst['analysis_depth'],
            implode(', ', $enabledKeys)
        );

        $imageDataUri = 'data:' . $mimeType . ';base64,' . base64_encode((string)file_get_contents($imageAbsPath));

        $startMs = (int)(microtime(true) * 1000);
        $rawResp = self::callOpenAIChat([
            'model' => $inst['openai_model'] ?: 'gpt-4o',
            'temperature' => (float)$inst['temperature'],
            'max_tokens' => (int)$inst['max_tokens'],
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $userPrompt],
                        ['type' => 'image_url', 'image_url' => ['url' => $imageDataUri, 'detail' => 'high']],
                    ],
                ],
            ],
        ]);
        $latencyMs = (int)(microtime(true) * 1000) - $startMs;

        $content = $rawResp['choices'][0]['message']['content'] ?? '';
        $promptTokens = (int)($rawResp['usage']['prompt_tokens'] ?? 0);
        $completionTokens = (int)($rawResp['usage']['completion_tokens'] ?? 0);
        $modelUsed = (string)($rawResp['model'] ?? $inst['openai_model']);
        $costUsd = self::estimateCostUsd($modelUsed, $promptTokens, $completionTokens);

        self::logUsage($userId, 'ai_chart_analysis', $modelUsed, $promptTokens, $completionTokens, $costUsd, $latencyMs, 'success', $isTestRecord);

        $parsed = json_decode($content, true);
        if (!is_array($parsed)) {
            Response::error('AI returned malformed structured output; no usage credit was consumed.', 502, 'AI_INVALID_JSON');
        }

        // Strict Backend Sanitization: Strip any concept not currently enabled by Admin
        $validated = self::validateAndFilterChartOutput($parsed, $enabledConcepts, $inst['response_length']);

        return [
            'validated' => $validated,
            'enabled_keys' => $enabledKeys,
            'prompt_version_id' => $aiCfg['prompt_version_id'],
            'model_used' => $modelUsed,
            'tokens_input' => $promptTokens,
            'tokens_output' => $completionTokens,
            'cost_usd' => $costUsd,
            'raw_sanitized' => json_encode($validated, JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * Multi-Timeframe Analysis: Analyzes each uploaded timeframe independently first,
     * then produces a combined observation without assuming LTF automatically confirms HTF.
     */
    public static function analyzeMultiTimeframe(
        array $chartItems, // [{timeframe, image_path, mime_type}]
        string $market,
        string $instrument,
        int $userId,
        bool $isTestRecord = false
    ): array {
        if (!self::isConfigured()) {
            Response::error('OpenAI API key is not configured in .env (OPENAI_API_KEY).', 503, 'OPENAI_NOT_CONFIGURED');
        }

        $aiCfg = self::getActiveConfig();
        $inst = $aiCfg['instruction'];
        $enabledConcepts = $aiCfg['enabled_concepts'];
        $enabledKeys = array_map(static fn($c) => $c['concept_key'], $enabledConcepts);

        $perTfResults = [];
        $totalIn = 0;
        $totalOut = 0;
        $totalCost = 0.0;
        $modelUsed = $inst['openai_model'] ?: 'gpt-4o';

        // Step 1: Independent analysis per timeframe
        foreach ($chartItems as $item) {
            $single = self::analyzeSingleChart(
                $item['image_path'],
                $item['mime_type'],
                $market,
                $instrument,
                $item['timeframe'],
                $inst['analysis_depth'],
                $userId,
                $isTestRecord
            );
            $perTfResults[] = [
                'timeframe' => $item['timeframe'],
                'image_id' => $item['image_id'],
                'analysis' => $single['validated'],
            ];
            $totalIn += $single['tokens_input'];
            $totalOut += $single['tokens_output'];
            $totalCost += $single['cost_usd'];
            $modelUsed = $single['model_used'];
        }

        // Step 2: Combined MTF Synthesis
        $synthesisPrompt = "Given these independent timeframe analyses for {$market} {$instrument}, produce a strict Multi-Timeframe synthesis JSON. " .
            "Do NOT assume lower timeframe signals automatically confirm higher timeframe direction. Note conflicts clearly.\n" .
            "Independent Timeframe Data:\n" . json_encode($perTfResults, JSON_UNESCAPED_UNICODE) . "\n\n" .
            "Return strictly valid JSON with keys: higher_timeframe_bias, intermediate_market_structure, lower_timeframe_structure, " .
            "liquidity_alignment, higher_timeframe_pois (array), lower_timeframe_confirmation, alignment_status ('ALIGNED'|'CONFLICTING'|'NEUTRAL'), overall_market_observation.";

        $startMs = (int)(microtime(true) * 1000);
        $rawSynth = self::callOpenAIChat([
            'model' => $modelUsed,
            'temperature' => (float)$inst['temperature'],
            'max_tokens' => 1000,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $inst['system_instructions'] . "\nRespond strictly in {$inst['ai_language']} using structured JSON only."],
                ['role' => 'user', 'content' => $synthesisPrompt],
            ],
        ]);
        $latencyMs = (int)(microtime(true) * 1000) - $startMs;

        $in2 = (int)($rawSynth['usage']['prompt_tokens'] ?? 0);
        $out2 = (int)($rawSynth['usage']['completion_tokens'] ?? 0);
        $cost2 = self::estimateCostUsd($modelUsed, $in2, $out2);
        self::logUsage($userId, 'multi_timeframe_analysis', $modelUsed, $in2, $out2, $cost2, $latencyMs, 'success', $isTestRecord);

        $synthJson = json_decode($rawSynth['choices'][0]['message']['content'] ?? '{}', true) ?: [];

        return [
            'per_timeframe' => $perTfResults,
            'combined' => [
                'higher_timeframe_bias' => (string)($synthJson['higher_timeframe_bias'] ?? 'Not Identifiable from the uploaded chart.'),
                'intermediate_market_structure' => (string)($synthJson['intermediate_market_structure'] ?? 'Not Identifiable from the uploaded chart.'),
                'lower_timeframe_structure' => (string)($synthJson['lower_timeframe_structure'] ?? 'Not Identifiable from the uploaded chart.'),
                'liquidity_alignment' => (string)($synthJson['liquidity_alignment'] ?? 'Not Identifiable from the uploaded chart.'),
                'higher_timeframe_pois' => is_array($synthJson['higher_timeframe_pois'] ?? null) ? $synthJson['higher_timeframe_pois'] : [],
                'lower_timeframe_confirmation' => (string)($synthJson['lower_timeframe_confirmation'] ?? 'Not Identifiable from the uploaded chart.'),
                'alignment_status' => (string)($synthJson['alignment_status'] ?? 'NEUTRAL'),
                'overall_market_observation' => (string)($synthJson['overall_market_observation'] ?? 'Review individual timeframes above.'),
            ],
            'enabled_keys' => $enabledKeys,
            'prompt_version_id' => $aiCfg['prompt_version_id'],
            'model_used' => $modelUsed,
            'tokens_input' => $totalIn + $in2,
            'tokens_output' => $totalOut + $out2,
            'cost_usd' => $totalCost + $cost2,
        ];
    }

    /**
     * Context-Aware AI Trading Assistant (HARSHVIK AI ASSISTANT)
     */
    public static function chatAssistant(
        array $historyMessages,
        string $userMessage,
        ?array $linkedAnalysisReport,
        int $userId,
        bool $isTestRecord = false
    ): array {
        if (!self::isConfigured()) {
            Response::error('OpenAI API key is not configured in .env (OPENAI_API_KEY).', 503, 'OPENAI_NOT_CONFIGURED');
        }

        $aiCfg = self::getActiveConfig();
        $inst = $aiCfg['instruction'];
        $enabledNames = array_map(static fn($c) => $c['name'] . ' (' . $c['short_code'] . ')', $aiCfg['enabled_concepts']);

        $sys = "You are HARSHVIK GROUP ASSISTANT, a disciplined institutional SMC & ICT trading intelligence mentor.\n" .
            "Administrator Methodology: {$inst['methodology_name']}\n" .
            "Administrator Rules: {$inst['system_instructions']}\n" .
            "Enabled Concepts ONLY: " . implode(', ', $enabledNames) . "\n" .
            "Response Length Mode: {$inst['response_length']} | Language: {$inst['ai_language']}\n" .
            "Rules: Never guarantee profits. Never invent market prices. Be structured, concise, and rule-based. " .
            "If asked about an uploaded chart analysis below, reference ONLY the verified structures in that report.";

        if ($linkedAnalysisReport !== null) {
            $sys .= "\n\nACTIVE LINKED CHART ANALYSIS CONTEXT:\n" . json_encode($linkedAnalysisReport, JSON_UNESCAPED_UNICODE);
        }

        $messages = [['role' => 'system', 'content' => $sys]];
        foreach (array_slice($historyMessages, -12) as $msg) {
            $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $userMessage];

        $model = $inst['openai_model'] ?: 'gpt-4o';
        $startMs = (int)(microtime(true) * 1000);
        $rawResp = self::callOpenAIChat([
            'model' => $model,
            'temperature' => 0.25,
            'max_tokens' => min(1400, (int)$inst['max_tokens']),
            'messages' => $messages,
        ]);
        $latencyMs = (int)(microtime(true) * 1000) - $startMs;

        $reply = trim((string)($rawResp['choices'][0]['message']['content'] ?? ''));
        $inTokens = (int)($rawResp['usage']['prompt_tokens'] ?? 0);
        $outTokens = (int)($rawResp['usage']['completion_tokens'] ?? 0);
        $costUsd = self::estimateCostUsd($model, $inTokens, $outTokens);

        self::logUsage($userId, 'ai_trading_assistant', $model, $inTokens, $outTokens, $costUsd, $latencyMs, 'success', $isTestRecord);

        return [
            'reply' => $reply,
            'tokens_used' => $inTokens + $outTokens,
            'cost_usd' => $costUsd,
        ];
    }

    private static function buildChartSystemPrompt(array $inst, array $enabledConcepts): string
    {
        $conceptList = [];
        foreach ($enabledConcepts as $c) {
            $conceptList[] = sprintf('- %s (%s): %s', $c['concept_key'], $c['name'], $c['validity_rules']);
        }

        return implode("\n", [
            "You are HARSHVIK GROUP Chart Intelligence Vision Engine.",
            "Methodology: {$inst['methodology_name']}",
            "Core Instructions: {$inst['system_instructions']}",
            "BOS Rules: {$inst['bos_rules']}",
            "CHoCH Rules: {$inst['choch_rules']}",
            "Order Block Validity Rules: {$inst['ob_validity_rules']}",
            "FVG Rules: {$inst['fvg_rules']}",
            "Liquidity Rules: {$inst['liquidity_rules']}",
            "Market Bias Rules: {$inst['market_bias_rules']}",
            "Response Length Setting: {$inst['response_length']}",
            "Language: {$inst['ai_language']}",
            "",
            "ENABLED CONCEPTS (ONLY include these keys inside `concepts` and `annotations`):",
            implode("\n", $conceptList),
            "",
            "CRITICAL ACCURACY RULES:",
            "1. NEVER fabricate prices, levels, indicators, or patterns that are not clearly readable on the screenshot.",
            "2. Distinguish confirmed structures from possible structures.",
            "3. Only provide key_zones, possible_entry, stop_loss, or take_profit when clearly supported by the uploaded chart and readable price scale; otherwise set each unsupported level to: \"Not Identifiable from the uploaded chart.\"",
            "4. If an enabled concept is not visible or confident, set its value to: \"Not Identifiable from the uploaded chart.\"",
            "5. For annotations, use approximate percentage coordinates (x_pct, y_pct, w_pct, h_pct in 0..100) relative to the image frame — do NOT claim percentage coordinates are exact market prices.",
            "6. Return ONLY valid JSON. Do not include disabled concepts.",
        ]);
    }

    private static function validateAndFilterChartOutput(array $raw, array $enabledConcepts, string $responseLength): array
    {
        $allowedMap = [];
        foreach ($enabledConcepts as $c) {
            $allowedMap[$c['concept_key']] = $c;
        }

        $quality = in_array($raw['image_quality'] ?? 'clear', ['clear', 'unclear', 'insufficient'], true)
            ? $raw['image_quality'] : 'clear';

        $filteredConcepts = [];
        $rawConcepts = is_array($raw['concepts'] ?? null) ? $raw['concepts'] : [];
        foreach ($allowedMap as $key => $meta) {
            $val = $rawConcepts[$key] ?? 'Not Identifiable from the uploaded chart.';
            if (is_array($val)) {
                $val = json_encode($val, JSON_UNESCAPED_UNICODE);
            }
            $text = trim((string)$val);
            if ($text === '') {
                $text = 'Not Identifiable from the uploaded chart.';
            }
            if ($responseLength === 'concise' && mb_strlen($text) > 360) {
                $text = mb_substr($text, 0, 357) . '...';
            }
            $filteredConcepts[$key] = [
                'concept_key' => $key,
                'name' => $meta['name'],
                'short_code' => $meta['short_code'],
                'category' => $meta['category'],
                'finding' => $text,
            ];
        }

        $filteredAnnotations = [];
        if (is_array($raw['annotations'] ?? null)) {
            foreach ($raw['annotations'] as $ann) {
                if (!is_array($ann)) {
                    continue;
                }
                $cKey = (string)($ann['concept_key'] ?? '');
                if (!isset($allowedMap[$cKey])) {
                    continue; // Strictly strip annotations for disabled concepts
                }
                $filteredAnnotations[] = [
                    'concept_key' => $cKey,
                    'concept_name' => $allowedMap[$cKey]['name'],
                    'label' => Security::sanitizeText((string)($ann['label'] ?? $allowedMap[$cKey]['short_code']), 48),
                    'status' => ($ann['status'] ?? 'possible') === 'confirmed' ? 'confirmed' : 'possible',
                    'shape' => in_array($ann['shape'] ?? 'rect', ['rect', 'line', 'pin'], true) ? $ann['shape'] : 'rect',
                    'x_pct' => max(0, min(98, (float)($ann['x_pct'] ?? 10))),
                    'y_pct' => max(0, min(98, (float)($ann['y_pct'] ?? 10))),
                    'w_pct' => max(2, min(95, (float)($ann['w_pct'] ?? 18))),
                    'h_pct' => max(2, min(95, (float)($ann['h_pct'] ?? 10))),
                    'color' => $allowedMap[$cKey]['annotation_color'],
                    'explanation' => Security::sanitizeText((string)($ann['explanation'] ?? ''), 240),
                ];
            }
        }

        $fallbackLevel = 'Not Identifiable from the uploaded chart.';
        $rawPlan = is_array($raw['trade_plan'] ?? null) ? $raw['trade_plan'] : [];
        $possibleEntry = $quality === 'insufficient'
            ? $fallbackLevel
            : Security::sanitizeText((string)($rawPlan['possible_entry'] ?? $raw['possible_entry'] ?? $fallbackLevel), 160);
        $stopLoss = $quality === 'insufficient'
            ? $fallbackLevel
            : Security::sanitizeText((string)($rawPlan['stop_loss'] ?? $raw['stop_loss'] ?? $fallbackLevel), 160);
        $takeProfit = $quality === 'insufficient'
            ? $fallbackLevel
            : Security::sanitizeText((string)($rawPlan['take_profit'] ?? $raw['take_profit'] ?? $fallbackLevel), 160);
        $setupNotes = Security::sanitizeText((string)($rawPlan['invalidation_note'] ?? $raw['setup_notes'] ?? ''), 320);

        $keyZones = [];
        if ($quality !== 'insufficient' && is_array($raw['key_zones'] ?? null)) {
            foreach (array_slice($raw['key_zones'], 0, 8) as $kz) {
                if (is_string($kz)) {
                    $txt = Security::sanitizeText($kz, 200);
                    if ($txt !== '') {
                        $keyZones[] = ['zone_type' => 'Key Zone', 'price_or_region' => $txt, 'rationale' => ''];
                    }
                    continue;
                }
                if (!is_array($kz)) {
                    continue;
                }
                $zoneType = Security::sanitizeText((string)($kz['zone_type'] ?? 'Key Zone'), 64);
                $region = Security::sanitizeText((string)($kz['price_or_region'] ?? $kz['level'] ?? ''), 120);
                $rationale = Security::sanitizeText((string)($kz['rationale'] ?? ''), 200);
                if ($region !== '' || $rationale !== '') {
                    $keyZones[] = [
                        'zone_type' => $zoneType !== '' ? $zoneType : 'Key Zone',
                        'price_or_region' => $region !== '' ? $region : $fallbackLevel,
                        'rationale' => $rationale,
                    ];
                }
            }
        }

        return [
            'image_quality' => $quality,
            'quality_note' => Security::sanitizeText((string)($raw['quality_note'] ?? ''), 300),
            'market_trend' => Security::sanitizeText((string)($raw['market_trend'] ?? $fallbackLevel), 64) ?: $fallbackLevel,
            'market_bias' => Security::sanitizeText((string)($raw['market_bias'] ?? $fallbackLevel), 64) ?: $fallbackLevel,
            'market_structure_summary' => Security::sanitizeText((string)($raw['market_structure_summary'] ?? $fallbackLevel), 800) ?: $fallbackLevel,
            'candlestick_observations' => Security::sanitizeText((string)($raw['candlestick_observations'] ?? $fallbackLevel), 600) ?: $fallbackLevel,
            'key_zones' => $keyZones,
            'possible_entry' => $possibleEntry !== '' ? $possibleEntry : $fallbackLevel,
            'stop_loss' => $stopLoss !== '' ? $stopLoss : $fallbackLevel,
            'take_profit' => $takeProfit !== '' ? $takeProfit : $fallbackLevel,
            'setup_notes' => $setupNotes,
            'points_of_interest' => array_slice(array_map(static fn($p) => Security::sanitizeText((string)$p, 200), is_array($raw['points_of_interest'] ?? null) ? $raw['points_of_interest'] : []), 0, 8),
            'concepts' => $filteredConcepts,
            'annotations' => $filteredAnnotations,
            'risk_note' => 'Structural observation only. Not financial advice or profit guarantee. Key zones and setup levels are derived strictly from the uploaded chart image when legible; coordinate overlays mark approximate regions, not exact broker ticks.',
        ];
    }

    private static function callOpenAIChat(array $payload): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $apiKey = $config['openai']['api_key'];
        $url = $config['openai']['base_url'] . '/chat/completions';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '') {
            Response::error('OpenAI connection error: ' . $err, 502, 'OPENAI_CONNECTION_ERROR');
        }
        $decoded = json_decode((string)$resp, true);
        if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
            $msg = $decoded['error']['message'] ?? "OpenAI API returned HTTP {$httpCode}";
            Response::error('AI processing failed (trial not consumed): ' . $msg, 502, 'OPENAI_API_ERROR');
        }
        return $decoded;
    }

    private static function estimateCostUsd(string $model, int $inTokens, int $outTokens): float
    {
        $isMini = str_contains($model, 'mini');
        $inRate = $isMini ? 0.00015 / 1000 : 0.0025 / 1000;
        $outRate = $isMini ? 0.00060 / 1000 : 0.0100 / 1000;
        return round(($inTokens * $inRate) + ($outTokens * $outRate), 6);
    }

    private static function logUsage(
        ?int $userId,
        string $featureKey,
        string $model,
        int $inTokens,
        int $outTokens,
        float $costUsd,
        int $latencyMs,
        string $status,
        bool $isTestRecord
    ): void {
        Database::execute(
            'INSERT INTO api_usage_logs (user_id, feature_key, provider, model, prompt_tokens, completion_tokens, cost_usd, latency_ms, status, is_test_record)
             VALUES (?, ?, "openai", ?, ?, ?, ?, ?, ?, ?)',
            [$userId, $featureKey, $model, $inTokens, $outTokens, $costUsd, $latencyMs, $status, $isTestRecord ? 1 : 0]
        );
    }
}
