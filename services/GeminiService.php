<?php
/**
 * HARSHVIK GROUP - Google Gemini Vision SMC/ICT Analysis & Assistant Engine
 * Strictly enforces Administrator System Instructions, Enabled Concepts,
 * Output Length, Server-Side Key Protection, and Anti-Hallucination rules.
 */

declare(strict_types=1);

class GeminiService
{
    private const FALLBACK_MODEL = 'gemini-2.5-flash';
    private const LEGACY_FALLBACK_MODEL = 'gemini-2.0-flash';

    public static function isConfigured(): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        return !empty($config['gemini']['api_key']);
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

    public static function resolveModel(?string $configuredModel = null): string
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $defaultModel = trim((string)(hv_config()['gemini']['default_model'] ?? self::FALLBACK_MODEL));
        if ($defaultModel === '' || !preg_match('/^gemini-[a-z0-9.\-]+$/i', $defaultModel)) {
            $defaultModel = self::FALLBACK_MODEL;
        }

        $candidate = trim((string)$configuredModel);
        if ($candidate !== '' && preg_match('/^gemini-[a-z0-9.\-]+$/i', $candidate)) {
            return $candidate;
        }

        return $defaultModel;
    }

    /**
     * Analyze a single chart screenshot using Google Gemini Vision (multimodal).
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
        self::requireConfigured();

        if (!is_file($imageAbsPath) || !is_readable($imageAbsPath)) {
            Response::error('Uploaded chart image could not be read on server.', 500, 'IMAGE_READ_ERROR');
        }
        $binary = @file_get_contents($imageAbsPath);
        if ($binary === false || $binary === '') {
            Response::error('Uploaded chart image is empty or unreadable.', 422, 'INVALID_IMAGE_DATA');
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

        $model = self::resolveModel((string)($inst['openai_model'] ?? ''));
        $maxTokens = max(1400, (int)($inst['max_tokens'] ?? 1800));
        $payload = self::buildPayload(
            $systemPrompt,
            [[
                'role' => 'user',
                'parts' => [
                    ['text' => $userPrompt],
                    [
                        'inline_data' => [
                            'mime_type' => $mimeType,
                            'data' => base64_encode($binary),
                        ],
                    ],
                ],
            ]],
            (float)($inst['temperature'] ?? 0.15),
            $maxTokens,
            true
        );

        $resp = self::executeModelCall($model, $payload, $userId, 'ai_chart_analysis', $isTestRecord);
        $parsed = self::decodeJsonContent($resp['text']);
        if ($parsed === null) {
            Response::error('Gemini returned malformed structured output; please retry with a clear chart screenshot.', 502, 'GEMINI_INVALID_JSON');
        }

        $validated = self::validateAndFilterChartOutput($parsed, $enabledConcepts, (string)$inst['response_length']);

        return [
            'validated' => $validated,
            'enabled_keys' => $enabledKeys,
            'prompt_version_id' => $aiCfg['prompt_version_id'],
            'model_used' => $resp['model_used'],
            'tokens_input' => $resp['tokens_input'],
            'tokens_output' => $resp['tokens_output'],
            'cost_usd' => $resp['cost_usd'],
            'raw_sanitized' => json_encode($validated, JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * Multi-Timeframe Analysis: Analyzes each uploaded timeframe independently first via Gemini Vision,
     * then produces a combined observation without assuming LTF automatically confirms HTF.
     */
    public static function analyzeMultiTimeframe(
        array $chartItems,
        string $market,
        string $instrument,
        int $userId,
        bool $isTestRecord = false
    ): array {
        self::requireConfigured();

        $aiCfg = self::getActiveConfig();
        $inst = $aiCfg['instruction'];
        $enabledConcepts = $aiCfg['enabled_concepts'];
        $enabledKeys = array_map(static fn($c) => $c['concept_key'], $enabledConcepts);

        $perTfResults = [];
        $totalIn = 0;
        $totalOut = 0;
        $totalCost = 0.0;
        $modelUsed = self::resolveModel((string)($inst['openai_model'] ?? ''));

        foreach ($chartItems as $item) {
            $single = self::analyzeSingleChart(
                $item['image_path'],
                $item['mime_type'],
                $market,
                $instrument,
                $item['timeframe'],
                (string)$inst['analysis_depth'],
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

        $synthesisPrompt = "Given these independent timeframe analyses for {$market} {$instrument}, produce a strict Multi-Timeframe synthesis JSON. " .
            "Do NOT assume lower timeframe signals automatically confirm higher timeframe direction. Note conflicts clearly.\n" .
            "Independent Timeframe Data:\n" . json_encode($perTfResults, JSON_UNESCAPED_UNICODE) . "\n\n" .
            "Return strictly valid JSON with keys: higher_timeframe_bias, intermediate_market_structure, lower_timeframe_structure, " .
            "liquidity_alignment, higher_timeframe_pois (array), lower_timeframe_confirmation, alignment_status ('ALIGNED'|'CONFLICTING'|'NEUTRAL'), overall_market_observation.";

        $synthSys = $inst['system_instructions'] . "\nRespond strictly in {$inst['ai_language']} using structured JSON only.";
        $synthPayload = self::buildPayload(
            $synthSys,
            [['role' => 'user', 'parts' => [['text' => $synthesisPrompt]]]],
            (float)($inst['temperature'] ?? 0.15),
            1200,
            true
        );

        $synthResp = self::executeModelCall($modelUsed, $synthPayload, $userId, 'multi_timeframe_analysis', $isTestRecord);
        $synthJson = self::decodeJsonContent($synthResp['text']) ?? [];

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
            'model_used' => $synthResp['model_used'],
            'tokens_input' => $totalIn + $synthResp['tokens_input'],
            'tokens_output' => $totalOut + $synthResp['tokens_output'],
            'cost_usd' => $totalCost + $synthResp['cost_usd'],
        ];
    }

    /**
     * Context-Aware AI Trading Assistant & Chart Intelligence Follow-Up Q&A
     */
    public static function chatAssistant(
        array $historyMessages,
        string $userMessage,
        ?array $linkedAnalysisReport,
        int $userId,
        bool $isTestRecord = false
    ): array {
        self::requireConfigured();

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

        $contents = [];
        foreach (array_slice($historyMessages, -12) as $msg) {
            $role = (($msg['role'] ?? 'user') === 'assistant') ? 'model' : 'user';
            $text = trim((string)($msg['content'] ?? ''));
            if ($text !== '') {
                $contents[] = ['role' => $role, 'parts' => [['text' => $text]]];
            }
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $userMessage]]];

        $model = self::resolveModel((string)($inst['openai_model'] ?? ''));
        $payload = self::buildPayload(
            $sys,
            $contents,
            0.25,
            min(1400, max(600, (int)($inst['max_tokens'] ?? 1400))),
            false
        );

        $resp = self::executeModelCall($model, $payload, $userId, 'ai_trading_assistant', $isTestRecord);

        return [
            'reply' => trim($resp['text']),
            'tokens_used' => $resp['tokens_input'] + $resp['tokens_output'],
            'cost_usd' => $resp['cost_usd'],
        ];
    }

    private static function requireConfigured(): void
    {
        if (!self::isConfigured()) {
            Response::error(
                'Google Gemini API key is not configured on the server.',
                503,
                'GEMINI_NOT_CONFIGURED'
            );
        }
    }

    private static function buildPayload(
        string $systemPrompt,
        array $contents,
        float $temperature,
        int $maxOutputTokens,
        bool $expectJson
    ): array {
        $genCfg = [
            'temperature' => max(0.0, min(1.0, $temperature)),
            'maxOutputTokens' => $maxOutputTokens,
        ];
        if ($expectJson) {
            $genCfg['responseMimeType'] = 'application/json';
        }
        return [
            'systemInstruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => $contents,
            'generationConfig' => $genCfg,
        ];
    }

    private static function executeModelCall(
        string $model,
        array $payload,
        int $userId,
        string $featureKey,
        bool $isTestRecord
    ): array {
        $startMs = (int)(microtime(true) * 1000);
        $activeModel = $model;

        // Disable reasoning budget when expecting JSON on 2.5 Flash so thinking tokens do not truncate output
        $attemptPayload = self::withModelConfig($payload, $activeModel);
        $result = self::sendGeminiRequest($activeModel, $attemptPayload);

        if ($result['http_code'] === 404 && $activeModel !== self::LEGACY_FALLBACK_MODEL) {
            $activeModel = self::LEGACY_FALLBACK_MODEL;
            $attemptPayload = self::withModelConfig($payload, $activeModel);
            $result = self::sendGeminiRequest($activeModel, $attemptPayload);
        }

        $latencyMs = max(0, (int)(microtime(true) * 1000) - $startMs);

        if ($result['curl_error'] !== '') {
            self::logUsage($userId, $featureKey, $activeModel, 0, 0, 0.0, $latencyMs, 'error', $isTestRecord);
            error_log('[HARSHVIK_GEMINI] cURL error on model=' . $activeModel . ': ' . $result['curl_error']);
            Response::error('Unable to connect to Google Gemini service. Please try again shortly.', 502, 'GEMINI_CONNECTION_ERROR');
        }

        $httpCode = $result['http_code'];
        $decoded = $result['decoded'];

        if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
            self::logUsage($userId, $featureKey, $activeModel, 0, 0, 0.0, $latencyMs, 'error', $isTestRecord);
            self::handleApiError($httpCode, $decoded, $activeModel);
        }

        $candidate = $decoded['candidates'][0] ?? null;
        $finishReason = (string)($candidate['finishReason'] ?? '');
        $parts = $candidate['content']['parts'] ?? [];
        $text = '';
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $text .= $part['text'];
                }
            }
        }
        $text = trim($text);

        if ($text === '') {
            self::logUsage($userId, $featureKey, $activeModel, 0, 0, 0.0, $latencyMs, 'error', $isTestRecord);
            if (in_array($finishReason, ['SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST'], true)) {
                Response::error('The uploaded chart could not be analyzed due to Gemini content safety filters.', 422, 'GEMINI_BLOCKED');
            }
            Response::error('Google Gemini returned an empty response. Please retry with a clear chart screenshot.', 502, 'GEMINI_EMPTY_RESPONSE');
        }

        $usage = $decoded['usageMetadata'] ?? [];
        $inTokens = (int)($usage['promptTokenCount'] ?? 0);
        $outTokens = (int)($usage['candidatesTokenCount'] ?? 0);
        $modelUsed = (string)($decoded['modelVersion'] ?? $activeModel);
        $costUsd = self::estimateCostUsd($modelUsed, $inTokens, $outTokens);

        self::logUsage($userId, $featureKey, $modelUsed, $inTokens, $outTokens, $costUsd, $latencyMs, 'success', $isTestRecord);

        return [
            'text' => $text,
            'model_used' => $modelUsed,
            'tokens_input' => $inTokens,
            'tokens_output' => $outTokens,
            'cost_usd' => $costUsd,
        ];
    }

    private static function withModelConfig(array $payload, string $model): array
    {
        if (str_contains($model, '2.5') && !empty($payload['generationConfig']['responseMimeType'])) {
            $payload['generationConfig']['thinkingConfig'] = ['thinkingBudget' => 0];
        } else {
            unset($payload['generationConfig']['thinkingConfig']);
        }
        return $payload;
    }

    private static function sendGeminiRequest(string $model, array $payload): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $apiKey = (string)$config['gemini']['api_key'];
        $baseUrl = (string)$config['gemini']['base_url'];
        $url = $baseUrl . '/models/' . rawurlencode($model) . ':generateContent';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => [
                'x-goog-api-key: ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        return [
            'http_code' => $httpCode,
            'curl_error' => $curlErr,
            'decoded' => is_string($resp) ? json_decode($resp, true) : null,
        ];
    }

    private static function handleApiError(int $httpCode, ?array $decoded, string $model): never
    {
        $errObj = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        $rawMsg = trim((string)($errObj['message'] ?? ''));
        $statusStr = strtoupper((string)($errObj['status'] ?? ''));
        $reason = '';
        if (is_array($errObj['details'] ?? null)) {
            foreach ($errObj['details'] as $detail) {
                if (is_array($detail) && !empty($detail['reason'])) {
                    $reason = strtoupper((string)$detail['reason']);
                    break;
                }
            }
        }

        error_log(sprintf('[HARSHVIK_GEMINI] API HTTP=%d model=%s status=%s reason=%s', $httpCode, $model, $statusStr, $reason));

        $lowerMsg = strtolower($rawMsg);
        if (
            in_array($httpCode, [401, 403], true)
            || $reason === 'API_KEY_INVALID'
            || str_contains($lowerMsg, 'api key not valid')
            || str_contains($lowerMsg, 'api_key_invalid')
        ) {
            Response::error('Google Gemini API key is invalid or unauthorized. Please check GEMINI_API_KEY configuration.', 502, 'GEMINI_INVALID_KEY');
        }

        if ($httpCode === 429 || $statusStr === 'RESOURCE_EXHAUSTED' || str_contains($lowerMsg, 'quota') || str_contains($lowerMsg, 'rate limit')) {
            Response::error('Google Gemini API quota or rate limit exceeded. Please try again shortly.', 429, 'GEMINI_QUOTA_EXCEEDED');
        }

        if ($httpCode === 404 || $statusStr === 'NOT_FOUND') {
            Response::error('Configured Gemini Flash model is currently unavailable.', 502, 'GEMINI_MODEL_UNAVAILABLE');
        }

        if ($httpCode === 400 && (str_contains($lowerMsg, 'image') || str_contains($lowerMsg, 'unable to process input image'))) {
            Response::error('Uploaded chart image format could not be processed. Please upload a valid PNG, JPG, JPEG, or WEBP screenshot.', 422, 'GEMINI_INVALID_IMAGE');
        }

        Response::error('Google Gemini analysis request failed. Please retry shortly.', 502, 'GEMINI_API_ERROR');
    }

    private static function decodeJsonContent(string $rawText): ?array
    {
        $clean = trim($rawText);
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $clean, $m)) {
            $clean = trim($m[1]);
        }
        $decoded = json_decode($clean, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (preg_match('/\{[\s\S]*\}/', $clean, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }

    private static function buildChartSystemPrompt(array $inst, array $enabledConcepts): string
    {
        $conceptList = [];
        foreach ($enabledConcepts as $c) {
            $conceptList[] = sprintf('- %s (%s): %s', $c['concept_key'], $c['name'], $c['validity_rules']);
        }

        return implode("\n", [
            'You are HARSHVIK GROUP Chart Intelligence Vision Engine.',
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
            '',
            'ENABLED CONCEPTS (ONLY include these keys inside `concepts` and `annotations`):',
            implode("\n", $conceptList),
            '',
            'CRITICAL ACCURACY RULES:',
            '1. NEVER fabricate prices, levels, indicators, or patterns that are not clearly readable on the screenshot.',
            '2. Distinguish confirmed structures from possible structures.',
            '3. Only provide key_zones, possible_entry, stop_loss, or take_profit when clearly supported by the uploaded chart and readable price scale; otherwise set each unsupported level to: "Not Identifiable from the uploaded chart."',
            '4. If an enabled concept is not visible or confident, set its value to: "Not Identifiable from the uploaded chart."',
            '5. For annotations, use approximate percentage coordinates (x_pct, y_pct, w_pct, h_pct in 0..100) relative to the image frame — do NOT claim percentage coordinates are exact market prices.',
            '6. Return ONLY valid JSON. Do not include disabled concepts.',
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
                    continue;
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

    private static function estimateCostUsd(string $model, int $inTokens, int $outTokens): float
    {
        $isLite = str_contains($model, 'lite') || str_contains($model, '2.0');
        $inRate = $isLite ? 0.00010 / 1000 : 0.00030 / 1000;
        $outRate = $isLite ? 0.00040 / 1000 : 0.00250 / 1000;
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
        try {
            Database::execute(
                'INSERT INTO api_usage_logs (user_id, feature_key, provider, model, prompt_tokens, completion_tokens, cost_usd, latency_ms, status, is_test_record)
                 VALUES (?, ?, "gemini", ?, ?, ?, ?, ?, ?, ?)',
                [$userId, $featureKey, $model, $inTokens, $outTokens, $costUsd, $latencyMs, $status, $isTestRecord ? 1 : 0]
            );
        } catch (Throwable) {
        }
    }
}
