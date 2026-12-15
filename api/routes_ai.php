<?php
/**
 * HARSHVIK GROUP - Chart Intelligence, MTF, Chart Annotations & Assistant API Routes
 */

declare(strict_types=1);

function handle_ai_routes(string $method, string $route): bool
{
    // --- Single Chart Analysis ---
    if ($route === 'ai/analyze-chart' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);

        $userId = (int)$user['id'];
        Security::enforceRateLimit('ai_chart_' . $userId, 20, 3600);

        $entitlement = AccessControlService::enforce($user, 'ai_chart_analysis');

        if (!isset($_FILES['chart_image'])) {
            Response::error('Please upload a chart screenshot (PNG, JPG, JPEG, or WEBP).', 422, 'MISSING_IMAGE');
        }

        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $meta = Security::validateChartUpload($_FILES['chart_image'], $config['app']['max_upload_bytes']);

        $market = Security::sanitizeText($_POST['market_code'] ?? 'FOREX', 32);
        $instrument = Security::sanitizeText($_POST['instrument'] ?? 'EURUSD', 64);
        $timeframe = Security::sanitizeText($_POST['timeframe'] ?? '1H', 16);
        $platform = Security::sanitizeText($_POST['chart_platform'] ?? 'TradingView', 32);
        $depth = Security::sanitizeText($_POST['analysis_depth'] ?? 'institutional', 32);
        $userQuestion = Security::sanitizeText($_POST['user_question'] ?? '', 500);

        $storedFile = save_uploaded_chart($_FILES['chart_image'], $meta, $userId, $platform);
        $isTest = !empty($entitlement['is_test_record']);

        // Run Google Gemini Vision analysis BEFORE consuming free trial
        $aiResult = GeminiService::analyzeSingleChart(
            $storedFile['abs_path'],
            $meta['mime'],
            $market,
            $instrument,
            $timeframe,
            $depth,
            $userId,
            $isTest,
            $userQuestion
        );

        $validated = $aiResult['validated'];
        $validated['user_question'] = $userQuestion;
        $status = ($validated['image_quality'] === 'insufficient') ? 'insufficient_image' : 'completed';
        $uuid = Security::uuidv4();
        $billingMode = EntitlementService::mapAnalysisBillingMode((string)$entitlement['billing_mode']);

        $analysisId = hv_store_single_analysis(
            $uuid,
            $userId,
            $market,
            $instrument,
            $timeframe,
            $depth,
            $platform,
            $userQuestion,
            (int)$storedFile['image_id'],
            $aiResult,
            $validated,
            $status,
            $billingMode,
            $isTest
        );

        // Consume First-Time Free / Credit ONLY when analysis succeeded with valid clear/unclear chart
        if ($status === 'completed') {
            EntitlementService::consumeAfterSuccess($user, $entitlement, 'ai_chart_analysis', $analysisId);
        }

        Response::success([
            'analysis_uuid' => $uuid,
            'analysis_id' => $analysisId,
            'market_code' => $market,
            'instrument' => $instrument,
            'timeframe' => $timeframe,
            'chart_platform' => $platform,
            'analysis_depth' => $depth,
            'model_used' => $aiResult['model_used'],
            'user_question' => $userQuestion,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'image_id' => $storedFile['image_id'],
            'image_url' => '/api/ai/image/' . $storedFile['image_id'],
            'status' => $status,
            'billing_mode' => $entitlement['billing_mode'],
            'report' => $validated,
            'updated_entitlement' => EntitlementService::evaluateFeatureAccess($user, 'ai_chart_analysis'),
        ], $status === 'insufficient_image' ? 'Image quality insufficient; no usage credit was consumed.' : 'Chart analysis completed.');
    }

    // --- Re-analyze Existing Chart Image (Creates a New Saved Report, Preserves Old Reports) ---
    if (preg_match('#^ai/analyses/([a-f0-9\-]{36})/reanalyze$#i', $route, $m) && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $userId = (int)$user['id'];
        Security::enforceRateLimit('ai_chart_' . $userId, 20, 3600);

        $entitlement = AccessControlService::enforce($user, 'ai_chart_analysis');

        $orig = Database::fetchOne(
            'SELECT a.*, u_img.stored_path, u_img.mime_type, u_img.chart_platform AS img_platform
             FROM ai_analyses a
             LEFT JOIN uploaded_images u_img ON u_img.id = a.primary_image_id AND u_img.user_id = a.user_id
             WHERE a.uuid = ? AND a.user_id = ? LIMIT 1',
            [$m[1], $userId]
        );
        if ($orig === null || empty($orig['primary_image_id']) || empty($orig['stored_path'])) {
            Response::error('Original analysis or chart image not found.', 404, 'ANALYSIS_NOT_FOUND');
        }
        $absPath = UPLOAD_PATH . DIRECTORY_SEPARATOR . $orig['stored_path'];
        if (!is_file($absPath) || !is_readable($absPath)) {
            Response::error('Original chart image file is no longer available on disk.', 404, 'IMAGE_MISSING');
        }

        $body = Security::readJsonBody();
        $depth = Security::sanitizeText((string)($body['analysis_depth'] ?? $orig['analysis_depth'] ?? 'institutional'), 32);
        $userQuestion = Security::sanitizeText((string)($body['user_question'] ?? $orig['user_question'] ?? ''), 500);
        $platform = Security::sanitizeText((string)($orig['img_platform'] ?? 'TradingView'), 32);
        $isTest = !empty($entitlement['is_test_record']);

        $aiResult = GeminiService::analyzeSingleChart(
            $absPath,
            (string)$orig['mime_type'],
            (string)$orig['market_code'],
            (string)$orig['instrument'],
            (string)$orig['timeframe'],
            $depth,
            $userId,
            $isTest,
            $userQuestion
        );

        $validated = $aiResult['validated'];
        $validated['user_question'] = $userQuestion;
        $status = ($validated['image_quality'] === 'insufficient') ? 'insufficient_image' : 'completed';
        $newUuid = Security::uuidv4();
        $billingMode = EntitlementService::mapAnalysisBillingMode((string)$entitlement['billing_mode']);

        $analysisId = hv_store_single_analysis(
            $newUuid,
            $userId,
            (string)$orig['market_code'],
            (string)$orig['instrument'],
            (string)$orig['timeframe'],
            $depth,
            $platform,
            $userQuestion,
            (int)$orig['primary_image_id'],
            $aiResult,
            $validated,
            $status,
            $billingMode,
            $isTest
        );

        if ($status === 'completed') {
            EntitlementService::consumeAfterSuccess($user, $entitlement, 'ai_chart_analysis', $analysisId);
        }

        Response::success([
            'analysis_uuid' => $newUuid,
            'analysis_id' => $analysisId,
            'market_code' => $orig['market_code'],
            'instrument' => $orig['instrument'],
            'timeframe' => $orig['timeframe'],
            'chart_platform' => $platform,
            'analysis_depth' => $depth,
            'model_used' => $aiResult['model_used'],
            'user_question' => $userQuestion,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'image_id' => (int)$orig['primary_image_id'],
            'image_url' => '/api/ai/image/' . (int)$orig['primary_image_id'],
            'status' => $status,
            'billing_mode' => $entitlement['billing_mode'],
            'report' => $validated,
            'updated_entitlement' => EntitlementService::evaluateFeatureAccess($user, 'ai_chart_analysis'),
        ], 'New analysis saved without modifying previous report.');
    }

    // --- Multi-Timeframe Analysis ---
    if ($route === 'ai/analyze-mtf' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $userId = (int)$user['id'];

        $entitlement = AccessControlService::enforce($user, 'multi_timeframe_analysis');

        $market = Security::sanitizeText($_POST['market_code'] ?? 'FOREX', 32);
        $instrument = Security::sanitizeText($_POST['instrument'] ?? 'EURUSD', 64);
        $timeframes = $_POST['timeframes'] ?? [];

        if (!isset($_FILES['charts']) || !is_array($_FILES['charts']['name']) || count($_FILES['charts']['name']) < 2) {
            Response::error('Upload at least 2 chart screenshots across different timeframes.', 422, 'MTF_MIN_TWO_CHARTS');
        }
        if (count($_FILES['charts']['name']) > 5) {
            Response::error('Maximum 5 timeframes per Multi-Timeframe analysis.', 422, 'MTF_MAX_FIVE');
        }

        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $chartItems = [];
        $count = count($_FILES['charts']['name']);
        for ($i = 0; $i < $count; $i++) {
            $singleFile = [
                'name' => $_FILES['charts']['name'][$i],
                'type' => $_FILES['charts']['type'][$i],
                'tmp_name' => $_FILES['charts']['tmp_name'][$i],
                'error' => $_FILES['charts']['error'][$i],
                'size' => $_FILES['charts']['size'][$i],
            ];
            $meta = Security::validateChartUpload($singleFile, $config['app']['max_upload_bytes']);
            $saved = save_uploaded_chart($singleFile, $meta, $userId, 'MultiTimeframe');
            $tf = Security::sanitizeText((string)($timeframes[$i] ?? '1H'), 16);
            $chartItems[] = [
                'timeframe' => $tf,
                'image_id' => $saved['image_id'],
                'image_path' => $saved['abs_path'],
                'mime_type' => $meta['mime'],
            ];
        }

        $isTest = !empty($entitlement['is_test_record']);
        $mtf = GeminiService::analyzeMultiTimeframe($chartItems, $market, $instrument, $userId, $isTest);
        $uuid = Security::uuidv4();
        $tfSummary = implode(' + ', array_map(static fn($x) => $x['timeframe'], $chartItems));

        $analysisId = Database::insert(
            'INSERT INTO ai_analyses
             (uuid, user_id, analysis_type, market_code, instrument, timeframe, analysis_depth, primary_image_id, prompt_version_id, model_used, status, market_bias, tokens_input, tokens_output, estimated_cost_usd, billing_mode, is_test_record)
             VALUES (?, ?, "multi_timeframe", ?, ?, ?, "institutional", ?, ?, ?, "completed", ?, ?, ?, ?, ?, ?)',
            [
                $uuid,
                $userId,
                $market,
                $instrument,
                substr($tfSummary, 0, 32),
                $chartItems[0]['image_id'],
                $mtf['prompt_version_id'],
                $mtf['model_used'],
                hv_clamp_bias_col((string)$mtf['combined']['higher_timeframe_bias']),
                $mtf['tokens_input'],
                $mtf['tokens_output'],
                $mtf['cost_usd'],
                EntitlementService::mapAnalysisBillingMode((string)$entitlement['billing_mode']),
                $isTest ? 1 : 0,
            ]
        );

        Database::insert(
            'INSERT INTO analysis_reports (analysis_id, structured_json, mtf_breakdown_json, enabled_concepts_snapshot)
             VALUES (?, ?, ?, ?)',
            [
                $analysisId,
                json_encode($mtf['combined'], JSON_UNESCAPED_UNICODE),
                json_encode($mtf['per_timeframe'], JSON_UNESCAPED_UNICODE),
                json_encode($mtf['enabled_keys']),
            ]
        );

        EntitlementService::consumeAfterSuccess($user, $entitlement, 'multi_timeframe_analysis', $analysisId);

        Response::success([
            'analysis_uuid' => $uuid,
            'combined' => $mtf['combined'],
            'per_timeframe' => $mtf['per_timeframe'],
            'updated_entitlement' => EntitlementService::evaluateFeatureAccess($user, 'multi_timeframe_analysis'),
        ], 'Multi-Timeframe analysis completed.');
    }

    // --- Analysis History & Detail ---
    if ($route === 'ai/analyses' && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'analysis_history');
        $sortOrder = (($_GET['sort'] ?? 'newest') === 'oldest') ? 'ASC' : 'DESC';
        $where = ['a.user_id = ?'];
        $params = [(int)$user['id']];

        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(a.instrument LIKE ? OR a.market_code LIKE ? OR a.timeframe LIKE ? OR a.market_bias LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
        }
        $tfFilter = trim((string)($_GET['timeframe'] ?? ''));
        if ($tfFilter !== '' && strtoupper($tfFilter) !== 'ALL') {
            $where[] = 'a.timeframe = ?';
            $params[] = $tfFilter;
        }
        $mktFilter = trim((string)($_GET['market'] ?? ''));
        if ($mktFilter !== '' && strtoupper($mktFilter) !== 'ALL') {
            $where[] = 'a.market_code = ?';
            $params[] = $mktFilter;
        }
        if (($_GET['bookmarked'] ?? '') === '1') {
            $where[] = 'a.is_bookmarked = 1';
        }

        $sqlWhere = implode(' AND ', $where);
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
        $rows = Database::fetchAll(
            "SELECT a.id, a.uuid, a.analysis_type, a.market_code, a.instrument, a.timeframe, a.analysis_depth,
                    a.model_used, a.status, a.market_bias, a.billing_mode, a.is_bookmarked, a.primary_image_id, a.created_at,
                    u_img.chart_platform,
                    r.structured_json, r.annotations_json, r.mtf_breakdown_json
             FROM ai_analyses a
             LEFT JOIN uploaded_images u_img ON u_img.id = a.primary_image_id AND u_img.user_id = a.user_id
             LEFT JOIN analysis_reports r ON r.analysis_id = a.id
             WHERE {$sqlWhere}
             ORDER BY a.id {$sortOrder} LIMIT {$limit}",
            $params
        );
        foreach ($rows as &$row) {
            $row['report'] = json_decode((string)$row['structured_json'], true);
            $row['annotations'] = json_decode((string)$row['annotations_json'], true);
            $row['mtf_breakdown'] = json_decode((string)$row['mtf_breakdown_json'], true);
            $row['image_url'] = $row['primary_image_id'] ? '/api/ai/image/' . $row['primary_image_id'] : null;
            $row['user_question'] = (string)($row['user_question'] ?? ($row['report']['user_question'] ?? ''));
            unset($row['structured_json'], $row['annotations_json'], $row['mtf_breakdown_json']);
        }
        Response::success($rows);
    }

    if (preg_match('#^ai/analyses/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'GET') {
        $user = Auth::requireUser();
        AccessControlService::enforce($user, 'analysis_history');
        $row = Database::fetchOne(
            'SELECT a.*, u_img.chart_platform AS img_platform,
                    r.structured_json, r.annotations_json, r.mtf_breakdown_json
             FROM ai_analyses a
             LEFT JOIN uploaded_images u_img ON u_img.id = a.primary_image_id AND u_img.user_id = a.user_id
             LEFT JOIN analysis_reports r ON r.analysis_id = a.id
             WHERE a.uuid = ? AND a.user_id = ?
             LIMIT 1',
            [$m[1], (int)$user['id']]
        );
        if ($row === null) {
            Response::error('Analysis report not found.', 404, 'ANALYSIS_NOT_FOUND');
        }
        $row['analysis_uuid'] = $row['uuid'];
        $row['chart_platform'] = $row['chart_platform'] ?? $row['img_platform'] ?? 'TradingView';
        $row['report'] = json_decode((string)$row['structured_json'], true);
        $row['annotations'] = json_decode((string)$row['annotations_json'], true);
        $mtf = json_decode((string)$row['mtf_breakdown_json'], true);
        if (is_array($mtf)) {
            foreach ($mtf as &$tfItem) {
                if (is_array($tfItem) && !empty($tfItem['image_id'])) {
                    $tfItem['image_url'] = '/api/ai/image/' . (int)$tfItem['image_id'];
                }
            }
            unset($tfItem);
        }
        $row['mtf_breakdown'] = $mtf;
        $row['image_url'] = $row['primary_image_id'] ? '/api/ai/image/' . $row['primary_image_id'] : null;
        $row['user_question'] = (string)($row['user_question'] ?? ($row['report']['user_question'] ?? ''));
        unset($row['structured_json'], $row['annotations_json'], $row['mtf_breakdown_json'], $row['img_platform']);

        $thread = Database::fetchOne(
            'SELECT id, uuid FROM assistant_threads WHERE linked_analysis_id = ? AND user_id = ? ORDER BY updated_at DESC LIMIT 1',
            [(int)$row['id'], (int)$user['id']]
        );
        $row['assistant_thread_uuid'] = $thread ? $thread['uuid'] : '';
        $row['follow_up_messages'] = $thread
            ? Database::fetchAll('SELECT role, content, created_at FROM assistant_messages WHERE thread_id = ? ORDER BY id ASC', [(int)$thread['id']])
            : [];

        Response::success($row);
    }

    if (preg_match('#^ai/analyses/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $userId = (int)$user['id'];

        $row = Database::fetchOne(
            'SELECT id, primary_image_id FROM ai_analyses WHERE uuid = ? AND user_id = ? LIMIT 1',
            [$m[1], $userId]
        );
        if ($row === null) {
            Response::error('Analysis report not found.', 404, 'ANALYSIS_NOT_FOUND');
        }

        $analysisId = (int)$row['id'];
        $primaryImgId = $row['primary_image_id'] ? (int)$row['primary_image_id'] : null;

        Database::execute(
            'UPDATE assistant_threads SET linked_analysis_id = NULL WHERE linked_analysis_id = ? AND user_id = ?',
            [$analysisId, $userId]
        );
        Database::execute('DELETE FROM ai_analyses WHERE id = ? AND user_id = ?', [$analysisId, $userId]);

        if ($primaryImgId !== null) {
            $stillReferenced = Database::fetchOne(
                'SELECT id FROM ai_analyses WHERE primary_image_id = ? LIMIT 1',
                [$primaryImgId]
            );
            if ($stillReferenced === null) {
                $img = Database::fetchOne('SELECT id, stored_path FROM uploaded_images WHERE id = ? AND user_id = ? LIMIT 1', [$primaryImgId, $userId]);
                if ($img !== null) {
                    Database::execute('DELETE FROM uploaded_images WHERE id = ?', [$primaryImgId]);
                    $absPath = realpath(UPLOAD_PATH . DIRECTORY_SEPARATOR . $img['stored_path']);
                    $baseUpload = realpath(UPLOAD_PATH);
                    if ($absPath && $baseUpload && str_starts_with($absPath, $baseUpload) && is_file($absPath)) {
                        @unlink($absPath);
                    }
                }
            }
        }

        Response::success(null, 'Analysis report deleted.');
    }

    if (preg_match('#^ai/analyses/([a-f0-9\-]{36})/bookmark$#i', $route, $m) && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        Database::execute(
            'UPDATE ai_analyses SET is_bookmarked = NOT is_bookmarked WHERE uuid = ? AND user_id = ?',
            [$m[1], (int)$user['id']]
        );
        Response::success(null, 'Bookmark toggled.');
    }

    // --- Secure Image Streaming (Only owner or admin) ---
    if (preg_match('#^ai/image/(\d+)$#', $route, $m) && $method === 'GET') {
        $user = Auth::requireUser();
        $img = Database::fetchOne('SELECT * FROM uploaded_images WHERE id = ? LIMIT 1', [(int)$m[1]]);
        if ($img === null) {
            Response::error('Image not found.', 404);
        }
        if ((int)$img['user_id'] !== (int)$user['id'] && !Auth::isAdmin($user)) {
            Response::error('Forbidden.', 403);
        }
        $absPath = UPLOAD_PATH . DIRECTORY_SEPARATOR . $img['stored_path'];
        if (!is_file($absPath)) {
            Response::error('Image file missing on disk.', 404);
        }
        header('Content-Type: ' . $img['mime_type']);
        header('Cache-Control: private, max-age=3600');
        readfile($absPath);
        exit;
    }

    // --- HARSHVIK AI Trading Assistant ---
    if ($route === 'ai/assistant/threads' && $method === 'GET') {
        $user = Auth::requireUser();
        $threads = Database::fetchAll(
            'SELECT t.id, t.uuid, t.title, t.linked_analysis_id, t.updated_at, a.instrument, a.timeframe
             FROM assistant_threads t
             LEFT JOIN ai_analyses a ON a.id = t.linked_analysis_id
             WHERE t.user_id = ? ORDER BY t.updated_at DESC LIMIT 30',
            [(int)$user['id']]
        );
        Response::success($threads);
    }

    if (preg_match('#^ai/assistant/threads/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'GET') {
        $user = Auth::requireUser();
        SchemaHelper::ensureAssistantSchema();
        $thread = Database::fetchOne(
            'SELECT * FROM assistant_threads WHERE uuid = ? AND user_id = ? LIMIT 1',
            [$m[1], (int)$user['id']]
        );
        if ($thread === null) {
            Response::error('Conversation not found.', 404);
        }
        $msgs = Database::fetchAll(
            'SELECT role, content, attached_image_id, created_at FROM assistant_messages WHERE thread_id = ? ORDER BY id ASC',
            [$thread['id']]
        );
        foreach ($msgs as &$msg) {
            $msg['attached_image_url'] = !empty($msg['attached_image_id']) ? ('/api/ai/image/' . (int)$msg['attached_image_id']) : null;
        }
        Response::success(['thread' => $thread, 'messages' => $msgs]);
    }

    if (preg_match('#^ai/assistant/threads/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'DELETE') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        $thread = Database::fetchOne(
            'SELECT id FROM assistant_threads WHERE uuid = ? AND user_id = ? LIMIT 1',
            [$m[1], (int)$user['id']]
        );
        if ($thread !== null) {
            Database::execute('DELETE FROM assistant_messages WHERE thread_id = ?', [(int)$thread['id']]);
            Database::execute('DELETE FROM assistant_threads WHERE id = ? AND user_id = ?', [(int)$thread['id'], (int)$user['id']]);
        }
        Response::success(null, 'Conversation cleared.');
    }

    if ($route === 'ai/assistant/chat' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);
        SchemaHelper::ensureAssistantSchema();
        $userId = (int)$user['id'];

        $isMultipart = isset($_FILES['chart']) || str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
        $body = $isMultipart ? $_POST : Security::readJsonBody();
        $message = Security::sanitizeText((string)($body['message'] ?? ''), 2000);
        $threadUuid = Security::sanitizeText((string)($body['thread_uuid'] ?? ''), 36);
        $linkedAnalysisUuid = Security::sanitizeText((string)($body['linked_analysis_uuid'] ?? ''), 36);

        $uploadedImage = null;
        $attachedImageId = null;
        if (isset($_FILES['chart']) && ($_FILES['chart']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            require_once dirname(__DIR__) . '/config/config.php';
            $config = hv_config();
            $meta = Security::validateChartUpload($_FILES['chart'], $config['app']['max_upload_bytes']);
            $saved = save_uploaded_chart($_FILES['chart'], $meta, $userId, 'AssistantChart');
            $attachedImageId = (int)$saved['image_id'];
            $uploadedImage = [
                'image_id' => $attachedImageId,
                'abs_path' => $saved['abs_path'],
                'mime_type' => $meta['mime'],
            ];
            if ($message === '') {
                $message = 'Please analyze this uploaded chart screenshot.';
            }
        }

        if ($message === '') {
            Response::error('Message cannot be empty.', 422, 'EMPTY_MESSAGE');
        }

        $entitlement = EntitlementService::evaluateFeatureAccess($user, 'ai_trading_assistant');
        if (in_array($entitlement['status'] ?? '', ['MAINTENANCE', 'SUSPENDED', 'DISABLED', 'LOCKED'], true)) {
            AccessControlService::enforce($user, 'ai_trading_assistant');
        }
        if (!$entitlement['allowed'] && $threadUuid === '') {
            AccessControlService::enforce($user, 'ai_trading_assistant');
        }

        $thread = null;
        if ($threadUuid !== '') {
            $thread = Database::fetchOne('SELECT * FROM assistant_threads WHERE uuid = ? AND user_id = ?', [$threadUuid, $userId]);
        }

        $linkedAnalysisId = $thread ? $thread['linked_analysis_id'] : null;
        if ($linkedAnalysisUuid !== '') {
            $la = Database::fetchOne('SELECT id FROM ai_analyses WHERE uuid = ? AND user_id = ? LIMIT 1', [$linkedAnalysisUuid, $userId]);
            if ($la !== null) {
                $linkedAnalysisId = (int)$la['id'];
            }
        }

        if ($thread === null) {
            if (!$entitlement['allowed']) {
                AccessControlService::enforce($user, 'ai_trading_assistant');
            }
            $threadUuid = Security::uuidv4();
            $title = mb_substr($message, 0, 60);
            $threadId = Database::insert(
                'INSERT INTO assistant_threads (uuid, user_id, title, linked_analysis_id) VALUES (?, ?, ?, ?)',
                [$threadUuid, $userId, $title, $linkedAnalysisId]
            );
        } else {
            $threadId = (int)$thread['id'];
            if ($linkedAnalysisId !== null && $linkedAnalysisId !== $thread['linked_analysis_id']) {
                Database::execute('UPDATE assistant_threads SET linked_analysis_id = ? WHERE id = ?', [$linkedAnalysisId, $threadId]);
            }
        }

        $history = Database::fetchAll(
            'SELECT role, content FROM assistant_messages WHERE thread_id = ? ORDER BY id ASC',
            [$threadId]
        );

        $linkedReport = null;
        if ($linkedAnalysisId !== null) {
            $rep = Database::fetchOne(
                'SELECT a.market_code, a.instrument, a.timeframe, a.market_bias, r.structured_json
                 FROM ai_analyses a INNER JOIN analysis_reports r ON r.analysis_id = a.id
                 WHERE a.id = ? LIMIT 1',
                [$linkedAnalysisId]
            );
            if ($rep !== null) {
                $linkedReport = [
                    'market' => $rep['market_code'],
                    'instrument' => $rep['instrument'],
                    'timeframe' => $rep['timeframe'],
                    'bias' => $rep['market_bias'],
                    'report' => json_decode((string)$rep['structured_json'], true),
                ];
            }
        }

        $isTest = !empty($entitlement['is_test_record']);
        $aiReply = GeminiService::chatAssistant($history, $message, $linkedReport, $userId, $isTest, $uploadedImage);

        Database::insert(
            'INSERT INTO assistant_messages (thread_id, role, content, attached_image_id) VALUES (?, "user", ?, ?)',
            [$threadId, $message, $attachedImageId]
        );
        Database::insert(
            'INSERT INTO assistant_messages (thread_id, role, content, tokens_used) VALUES (?, "assistant", ?, ?)',
            [$threadId, $aiReply['reply'], $aiReply['tokens_used']]
        );

        if ($thread === null) {
            EntitlementService::consumeAfterSuccess($user, $entitlement, 'ai_trading_assistant', $threadId);
        }

        Response::success([
            'thread_uuid' => $threadUuid,
            'reply' => $aiReply['reply'],
            'attached_image_url' => $attachedImageId ? ('/api/ai/image/' . $attachedImageId) : null,
            'updated_entitlement' => EntitlementService::evaluateFeatureAccess($user, 'ai_trading_assistant'),
        ]);
    }

    return false;
}

function hv_ai_has_question_cols(): bool
{
    static $hasCols = null;
    if ($hasCols !== null) {
        return $hasCols;
    }
    try {
        $col = Database::fetchOne('SHOW COLUMNS FROM ai_analyses LIKE "user_question"');
        $hasCols = ($col !== null);
    } catch (Throwable) {
        $hasCols = false;
    }
    return $hasCols;
}

function hv_store_single_analysis(
    string $uuid,
    int $userId,
    string $market,
    string $instrument,
    string $timeframe,
    string $depth,
    string $platform,
    string $userQuestion,
    int $imageId,
    array $aiResult,
    array $validated,
    string $status,
    string $billingMode,
    bool $isTest
): int {
    $validated['meta'] = [
        'market_code' => $market,
        'instrument' => $instrument,
        'timeframe' => $timeframe,
        'chart_platform' => $platform,
        'analysis_depth' => $depth,
        'model_used' => $aiResult['model_used'],
    ];

    if (hv_ai_has_question_cols()) {
        $analysisId = Database::insert(
            'INSERT INTO ai_analyses
             (uuid, user_id, analysis_type, market_code, instrument, timeframe, analysis_depth, user_question, chart_platform, primary_image_id, prompt_version_id, model_used, status, market_bias, tokens_input, tokens_output, estimated_cost_usd, billing_mode, is_test_record)
             VALUES (?, ?, "single_chart", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $uuid,
                $userId,
                $market,
                $instrument,
                $timeframe,
                $depth,
                $userQuestion !== '' ? $userQuestion : null,
                $platform,
                $imageId,
                $aiResult['prompt_version_id'],
                $aiResult['model_used'],
                $status,
                hv_clamp_bias_col((string)$validated['market_bias']),
                $aiResult['tokens_input'],
                $aiResult['tokens_output'],
                $aiResult['cost_usd'],
                $billingMode,
                $isTest ? 1 : 0,
            ]
        );
    } else {
        $analysisId = Database::insert(
            'INSERT INTO ai_analyses
             (uuid, user_id, analysis_type, market_code, instrument, timeframe, analysis_depth, primary_image_id, prompt_version_id, model_used, status, market_bias, tokens_input, tokens_output, estimated_cost_usd, billing_mode, is_test_record)
             VALUES (?, ?, "single_chart", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $uuid,
                $userId,
                $market,
                $instrument,
                $timeframe,
                $depth,
                $imageId,
                $aiResult['prompt_version_id'],
                $aiResult['model_used'],
                $status,
                hv_clamp_bias_col((string)$validated['market_bias']),
                $aiResult['tokens_input'],
                $aiResult['tokens_output'],
                $aiResult['cost_usd'],
                $billingMode,
                $isTest ? 1 : 0,
            ]
        );
    }

    Database::insert(
        'INSERT INTO analysis_reports (analysis_id, structured_json, annotations_json, enabled_concepts_snapshot, raw_ai_response_sanitized)
         VALUES (?, ?, ?, ?, ?)',
        [
            $analysisId,
            json_encode($validated, JSON_UNESCAPED_UNICODE),
            json_encode($validated['annotations'], JSON_UNESCAPED_UNICODE),
            json_encode($aiResult['enabled_keys']),
            json_encode($validated, JSON_UNESCAPED_UNICODE),
        ]
    );

    return $analysisId;
}

function hv_clamp_bias_col(string $bias): string
{
    $clean = trim($bias);
    if ($clean === '' || str_starts_with(strtolower($clean), 'not identifiable')) {
        return 'Not Identifiable';
    }
    return mb_substr($clean, 0, 32);
}

function save_uploaded_chart(array $file, array $meta, int $userId, string $platform): array
{
    if (!is_dir(UPLOAD_PATH)) {
        mkdir(UPLOAD_PATH, 0755, true);
    }
    $subDir = date('Y/m');
    $targetDir = UPLOAD_PATH . DIRECTORY_SEPARATOR . $subDir;
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }
    $filename = Security::uuidv4() . '.' . $meta['ext'];
    $relPath = $subDir . '/' . $filename;
    $absPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($file['tmp_name'], $absPath)) {
        if (!copy($file['tmp_name'], $absPath)) {
            Response::error('Failed to store uploaded chart image.', 500, 'STORAGE_ERROR');
        }
    }

    $imageId = Database::insert(
        'INSERT INTO uploaded_images (user_id, original_filename, stored_path, mime_type, file_size_bytes, image_width, image_height, chart_platform, sha256_hash)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $userId,
            Security::sanitizeText((string)$file['name'], 250),
            $relPath,
            $meta['mime'],
            $meta['size'],
            $meta['width'],
            $meta['height'],
            $platform,
            $meta['sha256'],
        ]
    );

    return ['image_id' => $imageId, 'rel_path' => $relPath, 'abs_path' => $absPath];
}
