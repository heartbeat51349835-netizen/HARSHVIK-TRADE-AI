<?php
/**
 * HARSHVIK AI - Admin Control Center REST API Routes
 * Strictly requires authenticated Super Admin or Admin role.
 */

declare(strict_types=1);

function handle_admin_routes(string $method, string $route): bool
{
    if (!str_starts_with($route, 'admin/')) {
        return false;
    }

    $admin = Auth::requireAdmin();
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        Auth::verifyCsrf($admin);
    }

    // --- Admin Overview KPIs ---
    if ($route === 'admin/overview' && $method === 'GET') {
        $totalCustomers = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM users WHERE role_id = 3')['c'] ?? 0);
        $activeSubs = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM subscriptions WHERE status = "active" AND expires_at > NOW() AND is_test_record = 0')['c'] ?? 0);
        $totalAnalyses = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM ai_analyses WHERE is_test_record = 0')['c'] ?? 0);
        $revenue = (float)(Database::fetchOne('SELECT COALESCE(SUM(amount_inr), 0) AS s FROM payments WHERE status = "verified" AND is_test_record = 0')['s'] ?? 0);
        $apiCost = (float)(Database::fetchOne('SELECT COALESCE(SUM(cost_usd), 0) AS s FROM api_usage_logs WHERE is_test_record = 0')['s'] ?? 0);
        $testAnalyses = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM ai_analyses WHERE is_test_record = 1')['c'] ?? 0);

        Response::success([
            'total_customers' => $totalCustomers,
            'active_subscriptions' => $activeSubs,
            'total_analyses' => $totalAnalyses,
            'total_revenue_inr' => $revenue,
            'total_api_cost_usd' => round($apiCost, 4),
            'test_analyses_isolated' => $testAnalyses,
            'testing_mode_enabled' => !empty($admin['testing_mode_enabled']),
            'openai_configured' => OpenAIService::isConfigured(),
            'razorpay_configured' => RazorpayService::isConfigured(),
            'google_configured' => GoogleOAuthService::isConfigured(),
        ]);
    }

    // --- Toggle Admin Testing Mode ---
    if ($route === 'admin/testing-mode' && $method === 'POST') {
        $b = Security::readJsonBody();
        $enabled = !empty($b['enabled']) ? 1 : 0;
        Database::execute('UPDATE admins SET testing_mode_enabled = ? WHERE user_id = ?', [$enabled, (int)$admin['id']]);
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_testing_mode_toggled', 'admin', (string)$admin['id'], ['enabled' => $enabled]);
        Response::success(['testing_mode_enabled' => (bool)$enabled]);
    }

    // --- AI Configuration, System Instructions & Rules ---
    if ($route === 'admin/ai-config' && $method === 'GET') {
        $cfg = OpenAIService::getActiveConfig();
        $versions = Database::fetchAll('SELECT * FROM prompt_versions ORDER BY id DESC LIMIT 30');
        Response::success(['config' => $cfg['instruction'], 'concepts' => $cfg['all_concepts'], 'versions' => $versions]);
    }

    if ($route === 'admin/ai-config' && $method === 'PUT') {
        $b = Security::readJsonBody();
        $methodology = Security::sanitizeText($b['methodology_name'] ?? 'HARSHVIK Institutional SMC / ICT', 120);
        $sysInst = trim((string)($b['system_instructions'] ?? ''));
        if ($sysInst === '') {
            Response::error('System instructions cannot be empty.', 422);
        }

        Database::execute(
            'UPDATE ai_instructions SET
                methodology_name = ?, system_instructions = ?, bos_rules = ?, choch_rules = ?,
                ob_validity_rules = ?, fvg_rules = ?, liquidity_rules = ?, market_bias_rules = ?,
                response_length = ?, analysis_depth = ?, ai_language = ?, openai_model = ?,
                temperature = ?, max_tokens = ?, updated_by_admin_id = ?
             WHERE is_active = 1',
            [
                $methodology,
                $sysInst,
                (string)($b['bos_rules'] ?? ''),
                (string)($b['choch_rules'] ?? ''),
                (string)($b['ob_validity_rules'] ?? ''),
                (string)($b['fvg_rules'] ?? ''),
                (string)($b['liquidity_rules'] ?? ''),
                (string)($b['market_bias_rules'] ?? ''),
                in_array($b['response_length'] ?? 'concise', ['concise', 'standard', 'detailed'], true) ? $b['response_length'] : 'concise',
                in_array($b['analysis_depth'] ?? 'institutional', ['standard', 'deep', 'institutional'], true) ? $b['analysis_depth'] : 'institutional',
                Security::sanitizeText($b['ai_language'] ?? 'English', 32),
                Security::sanitizeText($b['openai_model'] ?? 'gpt-4o', 64),
                max(0.0, min(1.0, (float)($b['temperature'] ?? 0.15))),
                max(300, min(4096, (int)($b['max_tokens'] ?? 1800))),
                (int)$admin['id'],
            ]
        );

        // Save Prompt Version snapshot
        $enabledKeys = array_map(
            static fn($r) => $r['concept_key'],
            Database::fetchAll('SELECT concept_key FROM trading_concepts WHERE is_enabled = 1')
        );
        $verCount = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM prompt_versions')['c'] ?? 0) + 1;
        $versionTag = 'v1.' . $verCount . '.0';
        Database::insert(
            'INSERT INTO prompt_versions (version_tag, methodology_name, system_instructions, rules_snapshot_json, enabled_concepts_json, change_note, created_by_admin_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $versionTag,
                $methodology,
                $sysInst,
                json_encode($b, JSON_UNESCAPED_UNICODE),
                json_encode($enabledKeys),
                Security::sanitizeText($b['change_note'] ?? 'Updated AI instructions', 255),
                (int)$admin['id'],
            ]
        );

        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'ai_instructions_updated', 'prompt_version', $versionTag);
        Response::success(['version_tag' => $versionTag], 'AI configuration updated and new prompt version archived.');
    }

    // --- Prompt Version Rollback ---
    if ($route === 'admin/prompt-versions/rollback' && $method === 'POST') {
        $b = Security::readJsonBody();
        $verId = (int)($b['version_id'] ?? 0);
        $ver = Database::fetchOne('SELECT * FROM prompt_versions WHERE id = ? LIMIT 1', [$verId]);
        if ($ver === null) {
            Response::error('Prompt version not found.', 404);
        }
        $rules = json_decode((string)$ver['rules_snapshot_json'], true) ?: [];
        Database::execute(
            'UPDATE ai_instructions SET methodology_name = ?, system_instructions = ?,
                bos_rules = COALESCE(?, bos_rules), choch_rules = COALESCE(?, choch_rules),
                ob_validity_rules = COALESCE(?, ob_validity_rules), fvg_rules = COALESCE(?, fvg_rules),
                updated_by_admin_id = ? WHERE is_active = 1',
            [
                $ver['methodology_name'],
                $ver['system_instructions'],
                $rules['bos_rules'] ?? null,
                $rules['choch_rules'] ?? null,
                $rules['ob_validity_rules'] ?? null,
                $rules['fvg_rules'] ?? null,
                (int)$admin['id'],
            ]
        );
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'prompt_rollback', 'prompt_version', $ver['version_tag']);
        Response::success(null, "Rolled back to {$ver['version_tag']}.");
    }

    // --- Trading Concepts Manager (Independent ON/OFF + Validity Rules) ---
    if ($route === 'admin/concepts' && $method === 'PATCH') {
        $b = Security::readJsonBody();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Concept ID required.', 422);
        }
        Database::execute(
            'UPDATE trading_concepts SET is_enabled = ?, validity_rules = COALESCE(?, validity_rules) WHERE id = ?',
            [!empty($b['is_enabled']) ? 1 : 0, $b['validity_rules'] ?? null, $id]
        );
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'trading_concept_updated', 'concept', (string)$id, $b);
        Response::success(null, 'Trading concept updated.');
    }

    // --- Markets & Timeframes Config ---
    if ($route === 'admin/markets-timeframes' && $method === 'GET') {
        Response::success([
            'markets' => Database::fetchAll('SELECT * FROM market_configs ORDER BY sort_order ASC'),
            'timeframes' => Database::fetchAll('SELECT * FROM timeframe_configs ORDER BY sort_order ASC'),
        ]);
    }

    if ($route === 'admin/markets' && $method === 'PATCH') {
        $b = Security::readJsonBody();
        Database::execute(
            'UPDATE market_configs SET is_enabled = ?, instruments_json = COALESCE(?, instruments_json) WHERE id = ?',
            [!empty($b['is_enabled']) ? 1 : 0, isset($b['instruments']) ? json_encode($b['instruments']) : null, (int)$b['id']]
        );
        Response::success(null, 'Market updated.');
    }

    if ($route === 'admin/timeframes' && $method === 'PATCH') {
        $b = Security::readJsonBody();
        Database::execute('UPDATE timeframe_configs SET is_enabled = ? WHERE id = ?', [!empty($b['is_enabled']) ? 1 : 0, (int)$b['id']]);
        Response::success(null, 'Timeframe updated.');
    }

    // --- Customer Management & Trial Reset ---
    if ($route === 'admin/users' && $method === 'GET') {
        $users = Database::fetchAll(
            'SELECT u.id, u.uuid, u.full_name, u.email, u.phone_e164, u.account_status, u.is_test_account,
                    u.daily_analysis_limit_override, u.monthly_analysis_limit_override, u.last_login_at, u.created_at,
                    r.slug AS role_slug,
                    (SELECT COUNT(*) FROM ai_analyses a WHERE a.user_id = u.id) AS total_analyses,
                    (SELECT COUNT(*) FROM free_trial_records f WHERE f.user_id = u.id) AS free_trials_used
             FROM users u INNER JOIN user_roles r ON r.id = u.role_id
             ORDER BY u.id DESC LIMIT 200'
        );
        Response::success($users);
    }

    if (preg_match('#^admin/users/(\d+)$#', $route, $m) && $method === 'PATCH') {
        $targetId = (int)$m[1];
        $b = Security::readJsonBody();
        $status = in_array($b['account_status'] ?? 'active', ['active', 'suspended', 'deactivated'], true) ? $b['account_status'] : 'active';
        Database::execute(
            'UPDATE users SET account_status = ?, daily_analysis_limit_override = ?, monthly_analysis_limit_override = ? WHERE id = ? AND role_id = 3',
            [
                $status,
                isset($b['daily_limit']) && $b['daily_limit'] !== '' ? (int)$b['daily_limit'] : null,
                isset($b['monthly_limit']) && $b['monthly_limit'] !== '' ? (int)$b['monthly_limit'] : null,
                $targetId,
            ]
        );
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'customer_updated', 'user', (string)$targetId, $b);
        Response::success(null, 'Customer account updated.');
    }

    if (preg_match('#^admin/users/(\d+)/reset-trials$#', $route, $m) && $method === 'POST') {
        $targetId = (int)$m[1];
        Database::execute('DELETE FROM free_trial_records WHERE user_id = ?', [$targetId]);
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'customer_trials_reset', 'user', (string)$targetId);
        Response::success(null, 'Customer first-use free trials reset.');
    }

    // --- Subscription Plans & Feature Pricing Management ---
    if ($route === 'admin/monetization' && $method === 'GET') {
        Response::success([
            'plans' => Database::fetchAll('SELECT * FROM subscription_plans ORDER BY sort_order ASC'),
            'features' => Database::fetchAll('SELECT * FROM features_catalog ORDER BY id ASC'),
        ]);
    }

    if ($route === 'admin/plans' && $method === 'PATCH') {
        $b = Security::readJsonBody();
        Database::execute(
            'UPDATE subscription_plans SET price_inr = ?, monthly_analysis_limit = ?, daily_analysis_limit = ?, is_active = ? WHERE id = ?',
            [(float)$b['price_inr'], (int)$b['monthly_analysis_limit'], (int)$b['daily_analysis_limit'], !empty($b['is_active']) ? 1 : 0, (int)$b['id']]
        );
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'plan_updated', 'plan', (string)$b['id'], $b);
        Response::success(null, 'Subscription plan updated.');
    }

    if ($route === 'admin/features' && $method === 'PATCH') {
        $b = Security::readJsonBody();
        Database::execute(
            'UPDATE features_catalog SET first_use_free = ?, single_use_price_inr = ?, promo_price_inr = ?, is_enabled = ? WHERE id = ?',
            [
                !empty($b['first_use_free']) ? 1 : 0,
                (float)$b['single_use_price_inr'],
                isset($b['promo_price_inr']) && $b['promo_price_inr'] !== '' ? (float)$b['promo_price_inr'] : null,
                !empty($b['is_enabled']) ? 1 : 0,
                (int)$b['id'],
            ]
        );
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'feature_pricing_updated', 'feature', (string)$b['id'], $b);
        Response::success(null, 'Feature pricing & trial settings updated.');
    }

    // --- Payments, API Usage, Analyses, Settings, Audit Logs ---
    if ($route === 'admin/payments' && $method === 'GET') {
        $rows = Database::fetchAll(
            'SELECT p.*, u.full_name, u.email, u.phone_e164
             FROM payments p INNER JOIN users u ON u.id = p.user_id
             ORDER BY p.id DESC LIMIT 100'
        );
        Response::success($rows);
    }

    if ($route === 'admin/api-usage' && $method === 'GET') {
        $logs = Database::fetchAll(
            'SELECT l.*, u.full_name FROM api_usage_logs l LEFT JOIN users u ON u.id = l.user_id ORDER BY l.id DESC LIMIT 100'
        );
        $summary = Database::fetchAll(
            'SELECT feature_key, model, COUNT(*) AS calls, SUM(prompt_tokens + completion_tokens) AS total_tokens, SUM(cost_usd) AS total_cost_usd
             FROM api_usage_logs GROUP BY feature_key, model'
        );
        Response::success(['logs' => $logs, 'summary' => $summary]);
    }

    if ($route === 'admin/analyses' && $method === 'GET') {
        $rows = Database::fetchAll(
            'SELECT a.id, a.uuid, a.analysis_type, a.market_code, a.instrument, a.timeframe, a.status, a.market_bias, a.billing_mode, a.is_test_record, a.created_at, u.full_name
             FROM ai_analyses a INNER JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 100'
        );
        Response::success($rows);
    }

    if ($route === 'admin/settings' && $method === 'GET') {
        Response::success(Database::fetchAll('SELECT * FROM website_settings ORDER BY setting_group, setting_key'));
    }

    if ($route === 'admin/settings' && $method === 'PUT') {
        $b = Security::readJsonBody();
        foreach ($b as $key => $val) {
            Database::execute(
                'UPDATE website_settings SET setting_value = ? WHERE setting_key = ?',
                [(string)$val, Security::sanitizeText((string)$key, 64)]
            );
        }
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'website_settings_updated');
        Response::success(null, 'Website settings saved.');
    }

    if ($route === 'admin/audit-logs' && $method === 'GET') {
        $logs = Database::fetchAll(
            'SELECT a.*, u.full_name FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id ORDER BY a.id DESC LIMIT 150'
        );
        Response::success($logs);
    }

    return false;
}
