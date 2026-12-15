<?php
/**
 * HARSHVIK GROUP - Google Gemini Vision SMC/ICT Analysis & Assistant Engine
 * Dynamically verifies available Gemini Flash models via ListModels,
 * strictly enforces Administrator System Instructions & Enabled Concepts,
 * protects GEMINI_API_KEY server-side, and enforces Anti-Hallucination rules.
 */

declare(strict_types=1);

class GeminiService
{
    private const DEFAULT_PREFERRED_MODEL = 'gemini-3.5-flash-lite';
    private const MODEL_CACHE_TTL_SECONDS = 3600;
    private static bool $throwInsteadOfExit = false;

    private const MODEL_PRIORITY = [
        'gemini-3.5-flash-lite' => 1000,
        'gemini-3.5-flash' => 950,
        'gemini-3-flash-preview' => 900,
        'gemini-3-flash' => 890,
        'gemini-2.5-flash-lite' => 850,
        'gemini-2.5-flash' => 840,
        'gemini-2.0-flash-lite' => 750,
        'gemini-2.0-flash' => 740,
    ];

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

    /**
     * Query Gemini API ListModels (with short local cache) and return verified
     * generateContent + image-capable models in preference order.
     */
    public static function listAvailableModels(bool $forceRefresh = false): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $apiKey = (string)$config['gemini']['api_key'];
        $baseUrl = (string)$config['gemini']['base_url'];

        if ($apiKey === '') {
            return [
                'ok' => false,
                'http_code' => 0,
                'curl_error' => '',
                'decoded' => null,
                'all_models' => [],
                'compatible_models' => [],
                'preferred_model' => null,
                'from_cache' => false,
            ];
        }

        $cacheFile = defined('LOG_PATH')
            ? LOG_PATH . DIRECTORY_SEPARATOR . 'gemini_models_cache.json'
            : dirname(__DIR__) . '/storage/logs/gemini_models_cache.json';

        if (!$forceRefresh && is_file($cacheFile) && is_readable($cacheFile)) {
            $rawCache = @file_get_contents($cacheFile);
            $cached = is_string($rawCache) ? json_decode($rawCache, true) : null;
            if (
                is_array($cached)
                && (int)($cached['v'] ?? 0) === 2
                && isset($cached['cached_at'], $cached['compatible_models'])
                && is_array($cached['compatible_models'])
                && !empty($cached['compatible_models'])
                && (time() - (int)$cached['cached_at']) < self::MODEL_CACHE_TTL_SECONDS
            ) {
                return [
                    'ok' => true,
                    'http_code' => 200,
                    'curl_error' => '',
                    'decoded' => null,
                    'all_models' => $cached['all_models'] ?? $cached['compatible_models'],
                    'compatible_models' => $cached['compatible_models'],
                    'preferred_model' => $cached['compatible_models'][0] ?? null,
                    'from_cache' => true,
                ];
            }
        }

        $url = $baseUrl . '/models?pageSize=100';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'x-goog-api-key: ' . $apiKey,
            ],
        ]);

        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        if ($curlErr !== '' || $httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'curl_error' => $curlErr,
                'decoded' => is_array($decoded) ? $decoded : null,
                'all_models' => [],
                'compatible_models' => [],
                'preferred_model' => null,
                'from_cache' => false,
            ];
        }

        $allIds = [];
        $compatible = [];
        foreach ((array)($decoded['models'] ?? []) as $item) {
            if (!is_array($item) || empty($item['name'])) {
                continue;
            }
            $id = preg_replace('#^models/#', '', (string)$item['name']);
            if (!is_string($id) || $id === '') {
                continue;
            }
            $methods = array_map('strval', (array)($item['supportedGenerationMethods'] ?? []));
            $allIds[] = $id;
            if (in_array('generateContent', $methods, true) && self::isVisionCompatibleGeminiModel($id)) {
                $compatible[] = $id;
            }
        }

        usort($compatible, static function (string $a, string $b): int {
            $diff = self::rankModelCandidate($b) <=> self::rankModelCandidate($a);
            return $diff !== 0 ? $diff : strcmp($a, $b);
        });
        $compatible = array_values(array_unique($compatible));

        if (!empty($compatible)) {
            $cacheDir = dirname($cacheFile);
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0755, true);
            }
            @file_put_contents($cacheFile, json_encode([
                'v' => 2,
                'cached_at' => time(),
                'all_models' => $allIds,
                'compatible_models' => $compatible,
            ], JSON_UNESCAPED_SLASHES));
        }

        return [
            'ok' => true,
            'http_code' => $httpCode,
            'curl_error' => '',
            'decoded' => null,
            'all_models' => $allIds,
            'compatible_models' => $compatible,
            'preferred_model' => $compatible[0] ?? null,
            'from_cache' => false,
        ];
    }

    public static function resolveModel(?string $configuredModel = null, bool $forceRefresh = false): string
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $envModel = trim((string)(hv_config()['gemini']['default_model'] ?? ''));
        $adminModel = trim((string)$configuredModel);
        $explicitModel = self::sanitizeModelId($adminModel) ?? self::sanitizeModelId($envModel);

        $listed = self::listAvailableModels($forceRefresh);
        if (!$listed['ok']) {
            if ($listed['curl_error'] !== '') {
                self::abortWith('Unable to connect to Google Gemini service while verifying models.', 502, 'GEMINI_CONNECTION_ERROR');
            }
            if (in_array((int)$listed['http_code'], [400, 401, 403, 429], true)) {
                self::handleApiError((int)$listed['http_code'], $listed['decoded'], 'ListModels');
            }
            return $explicitModel ?? self::DEFAULT_PREFERRED_MODEL;
        }

        $compatible = $listed['compatible_models'];
        if (empty($compatible)) {
            self::abortWith(
                'AI analysis engine is temporarily unavailable. Please try again shortly.',
                502,
                'GEMINI_MODEL_UNAVAILABLE'
            );
        }

        // Prefer gemini-3.5-flash-lite explicitly when available if no overriding compatible model is locked
        if (in_array(self::DEFAULT_PREFERRED_MODEL, $compatible, true)) {
            if ($explicitModel === null || $explicitModel === self::DEFAULT_PREFERRED_MODEL || !in_array($explicitModel, $compatible, true)) {
                return self::DEFAULT_PREFERRED_MODEL;
            }
        }

        if ($explicitModel !== null && in_array($explicitModel, $compatible, true)) {
            return $explicitModel;
        }

        return $compatible[0];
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
        ?int $userId = null,
        bool $isTestRecord = false,
        string $userQuestion = ''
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
        $cleanQuestion = Security::sanitizeText($userQuestion, 500);
        $questionLine = $cleanQuestion !== '' ? ("\nUser Question: " . $cleanQuestion) : '';
        $depthNorm = strtolower(trim($requestedDepth ?: (string)($inst['analysis_depth'] ?? 'institutional')));
        $depthGuide = match ($depthNorm) {
            'basic', 'concise', 'standard' => 'basic (concise overview: trend, bias, key support/resistance and major zones)',
            'advanced', 'deep' => 'advanced (full SMC/ICT: trend, HH/HL/LH/LL, BOS, CHoCH, Order Blocks, FVG, BSL/SSL and key zones)',
            default => 'institutional (comprehensive top-down SMC/ICT: market structure, internal/external liquidity, sweeps, OB/FVG, OTE & risk levels)',
        };
        $userPrompt = sprintf(
            "Analyze this uploaded chart screenshot.\nMarket: %s\nInstrument: %s\nTimeframe: %s\nAnalysis Depth: %s%s\n\n" .
            "Strictly analyze ONLY what is visually verifiable in this screenshot. Never invent prices, levels, indicators, or patterns. " .
            "Analyze visible market trend, market structure (HH/HL/LH/LL, BOS, CHoCH), support/resistance, Order Blocks, FVG, Liquidity (BSL/SSL, Internal/External Liquidity), and candlestick patterns (limited strictly to enabled concepts).\n" .
            "Return strictly valid JSON with keys:\n" .
            "- image_quality: 'clear'|'unclear'|'insufficient'\n" .
            "- quality_note: string\n" .
            "- market_trend: 'UPTREND'|'DOWNTREND'|'RANGING'|'Not Identifiable from the uploaded chart.'\n" .
            "- market_bias: 'BULLISH'|'BEARISH'|'NEUTRAL'|'Not Identifiable from the uploaded chart.'\n" .
            "- confidence: 'High'|'Moderate'|'Low'|'' (ONLY provide a level when structure & price clarity justify it; otherwise empty string '')\n" .
            "- hh_hl_lh_ll: string (swing progression e.g. 'HH / HL bullish sequence' ONLY if clear, else '')\n" .
            "- market_structure_summary: string\n" .
            "- candlestick_observations: string\n" .
            "- liquidity_analysis: {buy_side_liquidity, sell_side_liquidity, liquidity_sweeps, internal_external_liquidity} (set unsupported subfields to '')\n" .
            "- key_zones: array of {zone_type, price_or_region, rationale} ONLY if supported by the uploaded chart (empty array if none clear)\n" .
            "- trade_plan: {direction ('LONG'|'SHORT'|'NEUTRAL'|''), possible_entry, stop_loss, take_profit, risk_reward, invalidation_note} — ONLY include specific price values when the price axis and setup structure are clearly visible on the chart; otherwise set each unsupported price field to 'Not Identifiable from the uploaded chart.'\n" .
            "- points_of_interest: array of concise strings\n" .
            "- concepts: object keyed strictly by enabled concept_keys: [%s]\n" .
            "- annotations: array of {concept_key, label, status ('confirmed'|'possible'), x_pct (0-100), y_pct (0-100), w_pct (0-100), h_pct (0-100), shape ('rect'|'line'|'pin'), color, explanation}\n" .
            "- conclusion: concise 2-3 sentence summary of key takeaway and structural risk\n" .
            "- question_answer: string (if a User Question was provided above, answer it strictly from visual chart evidence; otherwise empty string '')\n" .
            "- risk_note: string",
            $market,
            $instrument,
            $timeframe,
            $depthGuide,
            $questionLine,
            implode(', ', $enabledKeys)
        );

        $model = self::resolveModel((string)($inst['openai_model'] ?? ''));
        $maxTokens = max(8192, (int)($inst['max_tokens'] ?? 1800));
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
            error_log('[HARSHVIK_GEMINI] Malformed JSON on model=' . $resp['model_used'] . ' finishReason=' . ($resp['finish_reason'] ?? '') . ' preview=' . mb_substr($resp['text'], 0, 220));
            self::abortWith(
                'Analysis Engine returned malformed structured output; please retry with a clear chart screenshot.',
                502,
                'GEMINI_INVALID_JSON'
            );
        }

        $validated = self::validateAndFilterChartOutput($parsed, $enabledConcepts, (string)$inst['response_length'], $cleanQuestion);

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
            2400,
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
     * Context-Aware AI Trading Assistant & General / Chart-Linked Conversational AI
     */
    public static function chatAssistant(
        array $historyMessages,
        string $userMessage,
        ?array $linkedAnalysisReport,
        int $userId,
        bool $isTestRecord = false,
        ?array $uploadedImage = null
    ): array {
        self::requireConfigured();

        $aiCfg = self::getActiveConfig();
        $inst = $aiCfg['instruction'];
        $enabledNames = array_map(static fn($c) => $c['name'] . ' (' . $c['short_code'] . ')', $aiCfg['enabled_concepts']);
        $lang = trim((string)($inst['ai_language'] ?? 'English')) ?: 'English';

        $sysParts = [
            "You are HARSHVIK AI, an intelligent trading research, SMC/ICT education, and chart interpretation assistant created by HARSHVIK GROUP (Positioning: \"HARSHVIK AI — Intelligent Trading. Smarter Decisions.\").",
            "Language: {$lang}.",
            "Response Style: Communicate in natural, clear, well-structured Markdown (use concise headings, bullet points, bold emphasis, and inline code for numeric examples). NEVER return raw JSON schemas, NEVER output {\"image_quality\": ...}, and NEVER output \"Not Identifiable from the uploaded chart.\" during general conversation without a chart image.",
            "Conversational Capabilities:",
            "1. Greetings & general questions: Respond warmly and professionally (e.g. if greeted with 'Hello', welcome the trader to HARSHVIK AI and ask how you can assist).",
            "2. Trading education & concepts: Explain SMC & ICT (BOS, CHoCH, Order Blocks, Fair Value Gaps, Liquidity Sweeps, Inducement, Market Structure), Forex, Crypto, Gold (XAUUSD), Stocks/Indices, technical indicators, TradingView workflows, risk management, position sizing, and trading psychology clearly with practical examples.",
            "3. Follow-up awareness: Maintain continuity across prior turns in this thread.",
            "4. Integrity rules: Never guarantee profits, never invent live market prices, and clearly separate confirmed facts from possible interpretations.",
            "5. Administrator enabled concepts for reference: " . implode(', ', $enabledNames) . ".",
        ];

        // Check if user asks about a live market instrument (e.g. XAUUSD daily bias)
        $detected = self::detectInstrumentQuery($userMessage);
        if ($detected !== null && $uploadedImage === null) {
            try {
                $eval = SignalEngineService::evaluateTechnicals($detected['symbol'], $detected['timeframe']);
                if (!empty($eval['is_live'])) {
                    $ind = $eval['indicators'] ?? [];
                    $sysParts[] = sprintf(
                        "\nVERIFIED LIVE MARKET DATA SNAPSHOT (%s %s via %s as of %s):\n- Spot Price: %s\n- Technical Trend: %s\n- EMA 20: %s | EMA 50: %s | RSI(14): %s | ATR(14): %s\n- Range: %s to %s (%s)\n- Conditions: %s\nInstruction: Use these real factual metrics when explaining %s bias/structure, cite the UTC timestamp and provider honestly, and distinguish factual indicators from structural interpretation.",
                        $eval['instrument'],
                        $eval['timeframe'],
                        $eval['data_source'],
                        $eval['data_timestamp'],
                        $eval['entry_price'],
                        $eval['trend'],
                        $ind['ema20'] ?? '',
                        $ind['ema50'] ?? '',
                        $ind['rsi14'] ?? '',
                        $ind['atr14'] ?? '',
                        $ind['range_low'] ?? '',
                        $ind['range_high'] ?? '',
                        $eval['flags']['range_zone'] ?? '',
                        implode('; ', array_slice((array)($eval['conditions'] ?? []), 0, 5)),
                        $eval['instrument']
                    );
                } else {
                    $sysParts[] = "\nLIVE MARKET DATA STATUS FOR {$detected['symbol']}: Currently unavailable (" . ($eval['message'] ?? 'feed unreachable') . "). Instruction: Clearly inform the user that live price data for {$detected['symbol']} is currently unavailable without fabricating prices, while explaining the analytical bias methodology clearly.";
                }
            } catch (Throwable) {
            }
        }

        if ($uploadedImage !== null) {
            $sysParts[] = "\nATTACHED CHART SCREENSHOT MODE:\n- Inspect the uploaded image carefully.\n- Identify symbol, timeframe, and visible price levels ONLY when legible.\n- Explain market structure, BOS, CHoCH, FVG, Order Blocks, and liquidity ONLY when visually supported by the chart.\n- Explicitly distinguish Confirmed Observations from Possible Interpretations.\n- Never fabricate hidden levels. If the image is blurry, blank, cropped, or not a readable chart, politely ask the user to upload a clearer chart screenshot. Respond strictly in readable Markdown prose, NOT JSON.";
        } elseif ($linkedAnalysisReport !== null) {
            $sysParts[] = "\nLINKED SAVED CHART ANALYSIS CONTEXT:\nThe user linked a saved analysis for {$linkedAnalysisReport['instrument']} ({$linkedAnalysisReport['timeframe']}, Market: {$linkedAnalysisReport['market']}, Bias: {$linkedAnalysisReport['bias']}).\n" .
                "Reference only the verified findings below when answering questions about this chart, and convert them into natural readable explanation (do NOT echo raw JSON):\n" .
                json_encode($linkedAnalysisReport['report'] ?? $linkedAnalysisReport, JSON_UNESCAPED_UNICODE);
        }

        $contents = [];
        foreach (array_slice($historyMessages, -16) as $msg) {
            $role = (($msg['role'] ?? 'user') === 'assistant') ? 'model' : 'user';
            $text = trim((string)($msg['content'] ?? ''));
            if ($text !== '') {
                $contents[] = ['role' => $role, 'parts' => [['text' => $text]]];
            }
        }

        $userParts = [['text' => $userMessage]];
        if ($uploadedImage !== null && !empty($uploadedImage['abs_path']) && is_readable((string)$uploadedImage['abs_path'])) {
            $bin = @file_get_contents((string)$uploadedImage['abs_path']);
            if ($bin !== false && $bin !== '') {
                $userParts[] = [
                    'inline_data' => [
                        'mime_type' => (string)($uploadedImage['mime_type'] ?? 'image/png'),
                        'data' => base64_encode($bin),
                    ],
                ];
            }
        }
        $contents[] = ['role' => 'user', 'parts' => $userParts];

        $model = self::resolveModel((string)($inst['openai_model'] ?? ''));
        $payload = self::buildPayload(
            implode("\n", $sysParts),
            $contents,
            0.35,
            min(2200, max(1000, (int)($inst['max_tokens'] ?? 1600))),
            false
        );

        $resp = self::executeModelCall($model, $payload, $userId, 'ai_trading_assistant', $isTestRecord);
        $cleanReply = self::sanitizeAssistantReply($resp['text']);

        return [
            'reply' => $cleanReply,
            'tokens_used' => $resp['tokens_input'] + $resp['tokens_output'],
            'cost_usd' => $resp['cost_usd'],
        ];
    }

    /**
     * Concise, strictly non-numeric-altering AI context commentary for live technical signals.
     */
    public static function interpretSignalTechnicals(array $eval, int $userId): string
    {
        if (!self::isConfigured() || empty($eval['is_live'])) {
            return '';
        }
        try {
            self::$throwInsteadOfExit = true;
            $ind = $eval['indicators'] ?? [];
            $prompt = sprintf(
                "Summarize the structural trading context in 2 concise sentences for %s (%s) classified as %s at spot %s (Entry Zone %s, SL %s, TP1 %s, R:R %s, EMA20 %s, EMA50 %s, RSI14 %s). " .
                "Rule: Do NOT invent new prices, alter SL/TP/Entry, or promise profits.",
                $eval['instrument'],
                $eval['timeframe'],
                $eval['classification'],
                $eval['entry_price'],
                $eval['entry_zone'],
                $eval['stop_loss'] ?: 'N/A',
                $eval['take_profit_1'] ?: 'N/A',
                $eval['risk_reward_ratio'],
                $ind['ema20'] ?? '',
                $ind['ema50'] ?? '',
                $ind['rsi14'] ?? ''
            );
            $aiCfg = self::getActiveConfig();
            $model = self::resolveModel((string)($aiCfg['instruction']['openai_model'] ?? ''));
            $payload = self::buildPayload(
                'You are HARSHVIK AI Quant Commentary. Provide concise, educational market commentary grounded solely in the supplied metrics. Never alter price values or guarantee profit.',
                [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                0.2,
                220,
                false
            );
            $resp = self::executeModelCall($model, $payload, $userId, 'trading_signals', false);
            return trim(strip_tags((string)$resp['text']));
        } catch (Throwable) {
            return '';
        } finally {
            self::$throwInsteadOfExit = false;
        }
    }

    private static function detectInstrumentQuery(string $text): ?array
    {
        $upper = strtoupper($text);
        $patterns = [
            '/\b(XAUUSD|GOLD)\b/' => 'XAUUSD',
            '/\b(XAGUSD|SILVER)\b/' => 'XAGUSD',
            '/\b(BTCUSD|BTCUSDT|BITCOIN)\b/' => 'BTCUSD',
            '/\b(ETHUSD|ETHUSDT|ETHEREUM)\b/' => 'ETHUSD',
            '/\b(SOLUSD|SOLUSDT|SOLANA)\b/' => 'SOLUSD',
            '/\b(EURUSD)\b/' => 'EURUSD',
            '/\b(GBPUSD)\b/' => 'GBPUSD',
            '/\b(USDJPY)\b/' => 'USDJPY',
            '/\b(AUDUSD)\b/' => 'AUDUSD',
            '/\b(NIFTY\s*50|NIFTY)\b/' => 'NIFTY 50',
            '/\b(BANK\s*NIFTY|BANKNIFTY)\b/' => 'BANK NIFTY',
            '/\b(NAS100|NASDAQ)\b/' => 'NAS100',
            '/\b(SPX500|S&P\s*500)\b/' => 'SPX500',
        ];
        $matchedSym = null;
        foreach ($patterns as $regex => $sym) {
            if (preg_match($regex, $upper)) {
                $matchedSym = $sym;
                break;
            }
        }
        if ($matchedSym === null) {
            return null;
        }
        $tf = '1H';
        if (preg_match('/\b(DAILY|D1|1D)\b/', $upper)) {
            $tf = 'D1';
        } elseif (preg_match('/\b(WEEKLY|W1|1W)\b/', $upper)) {
            $tf = 'W1';
        } elseif (preg_match('/\b(4H|4 HOUR)\b/', $upper)) {
            $tf = '4H';
        } elseif (preg_match('/\b(15M|15 MIN)\b/', $upper)) {
            $tf = '15M';
        }
        return ['symbol' => $matchedSym, 'timeframe' => $tf];
    }

    private static function sanitizeAssistantReply(string $raw): string
    {
        $trimmed = trim($raw);
        // Never allow accidental raw JSON vision schemas in chat bubbles
        $candidate = $trimmed;
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $candidate, $m)) {
            $candidate = trim($m[1]);
        }
        if (str_starts_with($candidate, '{') && str_ends_with($candidate, '}')) {
            $decoded = json_decode($candidate, true);
            if (is_array($decoded)) {
                if (($decoded['image_quality'] ?? '') === 'insufficient') {
                    return "Hello! Welcome to **HARSHVIK AI**. How can I help you today? You can ask me about Smart Money Concepts (BOS, CHoCH, Order Blocks, FVG, Liquidity Sweeps), live market bias, risk management, or attach a chart screenshot for analysis.";
                }
                $lines = [];
                foreach ($decoded as $k => $v) {
                    if ($v === '' || $v === [] || $v === null) {
                        continue;
                    }
                    $label = ucwords(str_replace('_', ' ', (string)$k));
                    if (is_scalar($v)) {
                        $lines[] = "**{$label}:** " . (string)$v;
                    } elseif (is_array($v)) {
                        $lines[] = "**{$label}:** " . implode(', ', array_map(static fn($x) => is_scalar($x) ? (string)$x : json_encode($x), $v));
                    }
                }
                if (!empty($lines)) {
                    return implode("\n\n", $lines);
                }
            }
        }
        return $trimmed !== '' ? $trimmed : 'I am ready to help. Ask a trading question or attach a chart screenshot to begin.';
    }

    /**
     * Structure a trading signal for cleaner readability WITHOUT changing direction, entry, SL, TP, or any numerical level.
     */
    public static function formatTradingSignal(string $rawText, int $adminUserId): array
    {
        self::requireConfigured();
        $aiCfg = self::getActiveConfig();
        $inst = $aiCfg['instruction'];
        $model = self::resolveModel((string)($inst['openai_model'] ?? ''));

        $sys = "You are a strict financial signal parser & formatter for HARSHVIK GROUP.\n" .
            "CRITICAL RULE: NEVER alter, round, recalculate, invent, or guess trading direction, entry price, stop loss, take profit, timeframe, or any number present in the original message.\n" .
            "Improve formatting and readability only.\n" .
            "Return strictly valid JSON with keys:\n" .
            "- market_code: 'FOREX'|'CRYPTO'|'INDIAN'|'COMMODITIES'|'US_EQUITIES'\n" .
            "- instrument: string (e.g. XAUUSD, EURUSD, NIFTY 50, BTCUSDT)\n" .
            "- timeframe: string (e.g. 15M, 1H, 4H, D1)\n" .
            "- direction: 'BUY'|'SELL'\n" .
            "- entry_price: exact string from input (or '')\n" .
            "- stop_loss: exact string from input (or '')\n" .
            "- take_profit_1: exact string from input (or '')\n" .
            "- take_profit_2: exact string from input (or '')\n" .
            "- take_profit_3: exact string from input (or '')\n" .
            "- risk_note: concise factual note preserving risk context\n" .
            "- formatted_message: clean readable markdown-free summary preserving all original numerical values identically";

        $payload = self::buildPayload(
            $sys,
            [['role' => 'user', 'parts' => [['text' => "Original signal text:\n" . $rawText]]]],
            0.05,
            1200,
            true
        );
        $resp = self::executeModelCall($model, $payload, $adminUserId, 'trading_signals', true);
        $parsed = self::decodeJsonContent($resp['text']) ?? [];

        return [
            'market_code' => Security::sanitizeText((string)($parsed['market_code'] ?? 'FOREX'), 32) ?: 'FOREX',
            'instrument' => Security::sanitizeText((string)($parsed['instrument'] ?? ''), 64),
            'timeframe' => Security::sanitizeText((string)($parsed['timeframe'] ?? '1H'), 16) ?: '1H',
            'direction' => strtoupper(Security::sanitizeText((string)($parsed['direction'] ?? 'BUY'), 16)) ?: 'BUY',
            'entry_price' => Security::sanitizeText((string)($parsed['entry_price'] ?? ''), 64),
            'stop_loss' => Security::sanitizeText((string)($parsed['stop_loss'] ?? ''), 64),
            'take_profit_1' => Security::sanitizeText((string)($parsed['take_profit_1'] ?? ''), 64),
            'take_profit_2' => Security::sanitizeText((string)($parsed['take_profit_2'] ?? ''), 64),
            'take_profit_3' => Security::sanitizeText((string)($parsed['take_profit_3'] ?? ''), 64),
            'risk_note' => Security::sanitizeText((string)($parsed['risk_note'] ?? ''), 400),
            'formatted_message' => Security::sanitizeText((string)($parsed['formatted_message'] ?? $rawText), 2000),
        ];
    }

    /**
     * Live server-side verification helper (ListModels + real chart image generateContent).
     * Never exposes API keys or alters customer/user tables.
     */
    public static function runLiveDiagnostic(string $sampleImagePath): array
    {
        if (!self::isConfigured()) {
            return [
                'configured' => false,
                'error' => 'GEMINI_API_KEY is missing or empty in server .env.',
            ];
        }

        $list = self::listAvailableModels(true);
        $diag = [
            'configured' => true,
            'list_models_ok' => (bool)$list['ok'],
            'list_models_http_code' => (int)$list['http_code'],
            'preferred_preference' => self::DEFAULT_PREFERRED_MODEL,
            'has_preferred_35_flash_lite' => in_array(self::DEFAULT_PREFERRED_MODEL, (array)$list['compatible_models'], true),
            'compatible_models' => $list['compatible_models'],
            'total_models_returned' => count((array)$list['all_models']),
        ];

        if (!$list['ok']) {
            $errObj = is_array($list['decoded']['error'] ?? null) ? $list['decoded']['error'] : [];
            $diag['list_models_error'] = [
                'curl_error' => $list['curl_error'],
                'status' => $errObj['status'] ?? '',
                'message' => self::redactKeyFromMessage((string)($errObj['message'] ?? '')),
            ];
            return $diag;
        }

        if (empty($list['compatible_models'])) {
            $diag['error'] = 'No generateContent vision-compatible Gemini model available for this API key.';
            return $diag;
        }

        if (!is_file($sampleImagePath) || !is_readable($sampleImagePath)) {
            $diag['error'] = 'Sample chart image not found on disk.';
            return $diag;
        }

        $selectedModel = self::resolveModel(null, false);
        $diag['selected_model'] = $selectedModel;

        $startMs = (int)(microtime(true) * 1000);
        self::$throwInsteadOfExit = true;
        try {
            $analysis = self::analyzeSingleChart(
                $sampleImagePath,
                'image/jpeg',
                'FOREX',
                'EURUSD',
                '1H',
                'institutional',
                null,
                true
            );
            $rep = $analysis['validated'];
            $diag['live_image_analysis_ok'] = true;
            $diag['latency_ms'] = max(0, (int)(microtime(true) * 1000) - $startMs);
            $diag['model_used'] = $analysis['model_used'];
            $diag['tokens_input'] = $analysis['tokens_input'];
            $diag['tokens_output'] = $analysis['tokens_output'];
            $diag['sample_output'] = [
                'image_quality' => $rep['image_quality'],
                'market_trend' => $rep['market_trend'],
                'market_bias' => $rep['market_bias'],
                'structure_summary_preview' => mb_substr((string)$rep['market_structure_summary'], 0, 180),
                'key_zones_count' => count((array)$rep['key_zones']),
                'concepts_count' => count((array)$rep['concepts']),
                'annotations_count' => count((array)$rep['annotations']),
            ];
        } catch (Throwable $e) {
            $diag['live_image_analysis_ok'] = false;
            $diag['exception'] = self::redactKeyFromMessage($e->getMessage());
        } finally {
            self::$throwInsteadOfExit = false;
        }

        return $diag;
    }

    private static function isVisionCompatibleGeminiModel(string $id): bool
    {
        $lower = strtolower($id);
        if (!str_starts_with($lower, 'gemini-')) {
            return false;
        }
        foreach ([
            'embedding',
            'imagen',
            'veo',
            'aqa',
            'tts',
            'audio',
            'robotics',
            'computer-use',
            'live',
            'customtools',
            'deep-research',
            'bison',
            'transcribe',
            'nano-banana',
            '-image',
        ] as $excluded) {
            if (str_contains($lower, $excluded)) {
                return false;
            }
        }
        return true;
    }

    private static function rankModelCandidate(string $id): int
    {
        $lower = strtolower($id);
        $score = self::MODEL_PRIORITY[$lower] ?? 0;

        if ($score === 0) {
            if (str_contains($lower, 'gemini-3.5-flash-lite')) {
                $score = 940;
            } elseif (str_contains($lower, 'gemini-3.5-flash')) {
                $score = 920;
            } elseif (str_contains($lower, 'gemini-3') && str_contains($lower, 'flash-lite')) {
                $score = 880;
            } elseif (str_contains($lower, 'gemini-3') && str_contains($lower, 'flash')) {
                $score = 870;
            } elseif (str_contains($lower, 'gemini-2.5-flash-lite')) {
                $score = 830;
            } elseif (str_contains($lower, 'gemini-2.5-flash')) {
                $score = 820;
            } elseif (str_contains($lower, 'gemini-2.0-flash-lite')) {
                $score = 730;
            } elseif (str_contains($lower, 'gemini-2.0-flash')) {
                $score = 720;
            } elseif (str_contains($lower, 'flash-lite')) {
                $score = 620;
            } elseif (str_contains($lower, 'flash')) {
                $score = 580;
            } elseif (str_contains($lower, 'pro')) {
                $score = 400;
            } else {
                $score = 300;
            }
        }

        if (str_contains($lower, 'exp') || str_contains($lower, 'preview') && !isset(self::MODEL_PRIORITY[$lower])) {
            $score -= 15;
        }
        if (str_contains($lower, '-latest')) {
            $score -= 5;
        }
        return $score;
    }

    private static function sanitizeModelId(string $candidate): ?string
    {
        $clean = trim(preg_replace('#^models/#', '', trim($candidate)));
        if ($clean === '' || !preg_match('/^gemini-[a-z0-9.\-]+$/i', $clean)) {
            return null;
        }
        return $clean;
    }

    private static function requireConfigured(): void
    {
        if (!self::isConfigured()) {
            Response::error(
                'AI analysis engine is not configured on the server.',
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
        ?int $userId,
        string $featureKey,
        bool $isTestRecord
    ): array {
        $startMs = (int)(microtime(true) * 1000);
        $activeModel = $model;

        $attemptPayload = self::withModelConfig($payload, $activeModel);
        $result = self::sendGeminiRequest($activeModel, $attemptPayload);

        // Retry once without thinkingConfig if model rejected thinkingConfig argument
        if (
            $result['http_code'] === 400
            && isset($attemptPayload['generationConfig']['thinkingConfig'])
            && str_contains(strtolower((string)($result['decoded']['error']['message'] ?? '')), 'thinking')
        ) {
            unset($attemptPayload['generationConfig']['thinkingConfig']);
            $result = self::sendGeminiRequest($activeModel, $attemptPayload);
        }

        // If model was unavailable (404/NOT_FOUND) or temporarily overloaded (503/UNAVAILABLE), try other verified Flash models
        if (in_array($result['http_code'], [404, 503], true)) {
            $refreshed = self::listAvailableModels($result['http_code'] === 404);
            if ($refreshed['ok'] && !empty($refreshed['compatible_models'])) {
                foreach (array_slice($refreshed['compatible_models'], 0, 5) as $candidate) {
                    if ($candidate === $activeModel) {
                        continue;
                    }
                    $activeModel = $candidate;
                    $attemptPayload = self::withModelConfig($payload, $activeModel);
                    $result = self::sendGeminiRequest($activeModel, $attemptPayload);
                    if (
                        $result['http_code'] === 400
                        && isset($attemptPayload['generationConfig']['thinkingConfig'])
                        && str_contains(strtolower((string)($result['decoded']['error']['message'] ?? '')), 'thinking')
                    ) {
                        unset($attemptPayload['generationConfig']['thinkingConfig']);
                        $result = self::sendGeminiRequest($activeModel, $attemptPayload);
                    }
                    if (!in_array($result['http_code'], [404, 503], true)) {
                        break;
                    }
                }
            }
        }

        $latencyMs = max(0, (int)(microtime(true) * 1000) - $startMs);

        if ($result['curl_error'] !== '') {
            self::logUsage($userId, $featureKey, $activeModel, 0, 0, 0.0, $latencyMs, 'error', $isTestRecord);
            error_log('[HARSHVIK_GEMINI] cURL error on model=' . $activeModel . ': ' . self::redactKeyFromMessage($result['curl_error']));
            self::abortWith('Unable to connect to the Analysis Engine. Please try again shortly.', 502, 'GEMINI_CONNECTION_ERROR');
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
        $fallbackText = '';
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (!is_array($part) || !isset($part['text']) || !is_string($part['text'])) {
                    continue;
                }
                if (!empty($part['thought'])) {
                    $fallbackText .= $part['text'];
                    continue;
                }
                $text .= $part['text'];
            }
        }
        $text = trim($text !== '' ? $text : $fallbackText);

        if ($text === '') {
            self::logUsage($userId, $featureKey, $activeModel, 0, 0, 0.0, $latencyMs, 'error', $isTestRecord);
            if (in_array($finishReason, ['SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST'], true)) {
                self::abortWith('The uploaded chart could not be analyzed due to automated content safety filters.', 422, 'GEMINI_BLOCKED');
            }
            self::abortWith('Analysis Engine returned an empty response. Please retry with a clear chart screenshot.', 502, 'GEMINI_EMPTY_RESPONSE');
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
            'finish_reason' => $finishReason,
            'tokens_input' => $inTokens,
            'tokens_output' => $outTokens,
            'cost_usd' => $costUsd,
        ];
    }

    private static function withModelConfig(array $payload, string $model): array
    {
        if (str_contains($model, 'gemini-2.5-') && !empty($payload['generationConfig']['responseMimeType'])) {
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
        $rawMsg = self::redactKeyFromMessage(trim((string)($errObj['message'] ?? '')));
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

        error_log(sprintf('[HARSHVIK_GEMINI] API HTTP=%d model=%s status=%s reason=%s msg=%s', $httpCode, $model, $statusStr, $reason, $rawMsg));

        $lowerMsg = strtolower($rawMsg);
        if (
            $httpCode === 401
            || $reason === 'API_KEY_INVALID'
            || str_contains($lowerMsg, 'api key not valid')
            || str_contains($lowerMsg, 'api_key_invalid')
            || str_contains($lowerMsg, 'api key expired')
        ) {
            self::abortWith('AI analysis service credentials could not be verified. Please contact support.', 502, 'GEMINI_INVALID_KEY');
        }

        if ($httpCode === 403 || $statusStr === 'PERMISSION_DENIED') {
            self::abortWith('AI analysis service authorization failed. Please contact support.', 502, 'GEMINI_PERMISSION_DENIED');
        }

        if ($httpCode === 429 || $statusStr === 'RESOURCE_EXHAUSTED' || str_contains($lowerMsg, 'quota') || str_contains($lowerMsg, 'rate limit')) {
            self::abortWith('AI analysis service quota or rate limit exceeded. Please try again shortly.', 429, 'GEMINI_QUOTA_EXCEEDED');
        }

        if ($httpCode === 503 || $statusStr === 'UNAVAILABLE') {
            self::abortWith(
                'AI analysis engine is temporarily experiencing high demand. Please retry in a few seconds.',
                503,
                'GEMINI_TEMPORARILY_UNAVAILABLE'
            );
        }

        if ($httpCode === 404 || $statusStr === 'NOT_FOUND') {
            self::abortWith(
                'Selected analysis engine mode is temporarily unavailable.',
                502,
                'GEMINI_MODEL_UNAVAILABLE'
            );
        }

        if ($httpCode === 400 && (str_contains($lowerMsg, 'image') || str_contains($lowerMsg, 'unable to process input image'))) {
            self::abortWith('Uploaded chart image format could not be processed. Please upload a valid PNG, JPG, JPEG, or WEBP screenshot.', 422, 'GEMINI_INVALID_IMAGE');
        }

        self::abortWith(
            'AI processing failed. Please retry shortly.',
            502,
            'GEMINI_API_ERROR'
        );
    }

    private static function abortWith(string $message, int $httpCode, string $errorCode): never
    {
        if (self::$throwInsteadOfExit) {
            throw new RuntimeException("[{$errorCode} HTTP {$httpCode}] {$message}");
        }
        Response::error($message, $httpCode, $errorCode);
    }

    private static function redactKeyFromMessage(string $message): string
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $apiKey = (string)(hv_config()['gemini']['api_key'] ?? '');
        if ($apiKey !== '') {
            $message = str_replace($apiKey, '[REDACTED_GEMINI_KEY]', $message);
        }
        return (string)preg_replace('/AIza[0-9A-Za-z\-_]{20,}/', '[REDACTED_GEMINI_KEY]', $message);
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

    private static function validateAndFilterChartOutput(array $raw, array $enabledConcepts, string $responseLength, string $userQuestion = ''): array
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
        $tradeDirection = $quality === 'insufficient'
            ? ''
            : Security::sanitizeText((string)($rawPlan['direction'] ?? ''), 24);
        $possibleEntry = $quality === 'insufficient'
            ? $fallbackLevel
            : Security::sanitizeText((string)($rawPlan['possible_entry'] ?? $raw['possible_entry'] ?? $fallbackLevel), 160);
        $stopLoss = $quality === 'insufficient'
            ? $fallbackLevel
            : Security::sanitizeText((string)($rawPlan['stop_loss'] ?? $raw['stop_loss'] ?? $fallbackLevel), 160);
        $takeProfit = $quality === 'insufficient'
            ? $fallbackLevel
            : Security::sanitizeText((string)($rawPlan['take_profit'] ?? $raw['take_profit'] ?? $fallbackLevel), 160);
        $riskReward = $quality === 'insufficient'
            ? ''
            : Security::sanitizeText((string)($rawPlan['risk_reward'] ?? ''), 48);
        $setupNotes = Security::sanitizeText((string)($rawPlan['invalidation_note'] ?? $raw['setup_notes'] ?? ''), 320);

        $rawLiq = is_array($raw['liquidity_analysis'] ?? null) ? $raw['liquidity_analysis'] : [];
        $bsl = ($quality !== 'insufficient' && isset($allowedMap['bsl']))
            ? Security::sanitizeText((string)($rawLiq['buy_side_liquidity'] ?? ''), 240)
            : '';
        $ssl = ($quality !== 'insufficient' && isset($allowedMap['ssl']))
            ? Security::sanitizeText((string)($rawLiq['sell_side_liquidity'] ?? ''), 240)
            : '';
        $sweeps = ($quality !== 'insufficient' && isset($allowedMap['liquidity_sweeps']))
            ? Security::sanitizeText((string)($rawLiq['liquidity_sweeps'] ?? ''), 240)
            : '';
        $internalExternal = ($quality !== 'insufficient' && (isset($allowedMap['irl']) || isset($allowedMap['erl'])))
            ? Security::sanitizeText((string)($rawLiq['internal_external_liquidity'] ?? ''), 240)
            : '';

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
            'confidence' => $quality === 'insufficient' ? '' : Security::sanitizeText((string)($raw['confidence'] ?? ''), 32),
            'hh_hl_lh_ll' => $quality === 'insufficient' ? '' : Security::sanitizeText((string)($raw['hh_hl_lh_ll'] ?? ''), 240),
            'market_structure_summary' => Security::sanitizeText((string)($raw['market_structure_summary'] ?? $fallbackLevel), 800) ?: $fallbackLevel,
            'candlestick_observations' => Security::sanitizeText((string)($raw['candlestick_observations'] ?? $fallbackLevel), 600) ?: $fallbackLevel,
            'liquidity_analysis' => [
                'buy_side_liquidity' => $bsl,
                'sell_side_liquidity' => $ssl,
                'liquidity_sweeps' => $sweeps,
                'internal_external_liquidity' => $internalExternal,
            ],
            'key_zones' => $keyZones,
            'trade_direction' => $tradeDirection,
            'possible_entry' => $possibleEntry !== '' ? $possibleEntry : $fallbackLevel,
            'stop_loss' => $stopLoss !== '' ? $stopLoss : $fallbackLevel,
            'take_profit' => $takeProfit !== '' ? $takeProfit : $fallbackLevel,
            'risk_reward' => $riskReward,
            'setup_notes' => $setupNotes,
            'conclusion' => Security::sanitizeText((string)($raw['conclusion'] ?? ''), 600),
            'user_question' => $userQuestion,
            'question_answer' => $userQuestion !== '' ? Security::sanitizeText((string)($raw['question_answer'] ?? ''), 600) : '',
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
