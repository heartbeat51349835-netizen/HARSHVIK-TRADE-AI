<?php
/**
 * HARSHVIK GROUP - Admin Control Center REST API Routes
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
        $demoAccounts = 0;
        $openDemoPositions = 0;
        try {
            SchemaHelper::ensureTerminalSchema();
            $demoAccounts = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM trading_accounts WHERE status = 'active'")['c'] ?? 0);
            $openDemoPositions = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM trading_positions WHERE status = 'OPEN'")['c'] ?? 0);
        } catch (Throwable $e) {
            $demoAccounts = 0;
        }

        $policy = AccessControlService::getGlobalPolicy();
        Response::success([
            'total_customers' => $totalCustomers,
            'active_subscriptions' => $activeSubs,
            'total_analyses' => $totalAnalyses,
            'total_revenue_inr' => $revenue,
            'total_api_cost_usd' => round($apiCost, 4),
            'test_analyses_isolated' => $testAnalyses,
            'demo_accounts_count' => $demoAccounts,
            'open_demo_positions' => $openDemoPositions,
            'testing_mode_enabled' => !empty($admin['testing_mode_enabled']),
            'gemini_configured' => GeminiService::isConfigured(),
            'openai_configured' => GeminiService::isConfigured() || OpenAIService::isConfigured(),
            'razorpay_configured' => RazorpayService::isConfigured(),
            'google_configured' => GoogleOAuthService::isConfigured(),
            'access_policy' => $policy,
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
        $cfg = GeminiService::getActiveConfig();
        $cfg['instruction']['resolved_gemini_model'] = GeminiService::resolveModel((string)($cfg['instruction']['openai_model'] ?? ''));
        $listed = GeminiService::listAvailableModels(false);
        $cfg['instruction']['available_gemini_models'] = $listed['compatible_models'] ?? [];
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
                Security::sanitizeText($b['openai_model'] ?? 'gemini-2.5-flash', 64),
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
        $planId = (int)($b['id'] ?? 0);
        $prev = Database::fetchOne('SELECT * FROM subscription_plans WHERE id = ? LIMIT 1', [$planId]);
        if ($prev === null) {
            Response::error('Subscription plan not found.', 404);
        }
        $price = max(0.0, (float)($b['price_inr'] ?? $prev['price_inr']));
        $cycleDays = max(1, (int)($b['billing_cycle_days'] ?? $prev['billing_cycle_days']));
        $monthlyLim = max(0, (int)($b['monthly_analysis_limit'] ?? $prev['monthly_analysis_limit']));
        $dailyLim = max(0, (int)($b['daily_analysis_limit'] ?? $prev['daily_analysis_limit']));
        $isActive = array_key_exists('is_active', $b) ? (!empty($b['is_active']) ? 1 : 0) : (int)$prev['is_active'];

        Database::execute(
            'UPDATE subscription_plans SET price_inr = ?, billing_cycle_days = ?, monthly_analysis_limit = ?, daily_analysis_limit = ?, is_active = ? WHERE id = ?',
            [$price, $cycleDays, $monthlyLim, $dailyLim, $isActive, $planId]
        );
        AccessControlService::logAccessChange((int)$admin['id'], 'plan_updated', 'plan', (string)$planId, $prev, [
            'price_inr' => $price,
            'billing_cycle_days' => $cycleDays,
            'monthly_analysis_limit' => $monthlyLim,
            'daily_analysis_limit' => $dailyLim,
            'is_active' => $isActive,
        ]);
        Response::success(null, 'Subscription plan updated.');
    }

    if ($route === 'admin/features' && $method === 'PATCH') {
        $b = Security::readJsonBody();
        $featId = (int)($b['id'] ?? 0);
        $prev = Database::fetchOne('SELECT * FROM features_catalog WHERE id = ? LIMIT 1', [$featId]);
        if ($prev === null) {
            Response::error('Feature not found.', 404);
        }
        $firstFree = array_key_exists('first_use_free', $b) ? (!empty($b['first_use_free']) ? 1 : 0) : (int)$prev['first_use_free'];
        $singlePrice = max(0.0, (float)($b['single_use_price_inr'] ?? $prev['single_use_price_inr']));
        $promoPrice = array_key_exists('promo_price_inr', $b)
            ? ($b['promo_price_inr'] !== '' && $b['promo_price_inr'] !== null ? max(0.0, (float)$b['promo_price_inr']) : null)
            : ($prev['promo_price_inr'] !== null ? (float)$prev['promo_price_inr'] : null);
        $isEnabled = array_key_exists('is_enabled', $b) ? (!empty($b['is_enabled']) ? 1 : 0) : (int)$prev['is_enabled'];
        $dailyLim = array_key_exists('daily_limit', $b)
            ? ($b['daily_limit'] !== '' && $b['daily_limit'] !== null ? max(0, (int)$b['daily_limit']) : null)
            : $prev['daily_limit'];
        $monthlyLim = array_key_exists('monthly_limit', $b)
            ? ($b['monthly_limit'] !== '' && $b['monthly_limit'] !== null ? max(0, (int)$b['monthly_limit']) : null)
            : $prev['monthly_limit'];

        Database::execute(
            'UPDATE features_catalog SET first_use_free = ?, single_use_price_inr = ?, promo_price_inr = ?, daily_limit = ?, monthly_limit = ?, is_enabled = ? WHERE id = ?',
            [$firstFree, $singlePrice, $promoPrice, $dailyLim, $monthlyLim, $isEnabled, $featId]
        );
        AccessControlService::logAccessChange((int)$admin['id'], 'feature_pricing_updated', 'feature', (string)$featId, $prev, [
            'first_use_free' => $firstFree,
            'single_use_price_inr' => $singlePrice,
            'promo_price_inr' => $promoPrice,
            'daily_limit' => $dailyLim,
            'monthly_limit' => $monthlyLim,
            'is_enabled' => $isEnabled,
        ]);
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

    // --- Access Control Center (Global Mode, Temporary Free Mode, User/Group/Role/Feature Rules, Preview & Logs) ---
    if ($route === 'admin/access/overview' && $method === 'GET') {
        $policy = AccessControlService::getGlobalPolicy();
        $features = Database::fetchAll('SELECT * FROM features_catalog ORDER BY id ASC');
        $plans = Database::fetchAll('SELECT * FROM subscription_plans ORDER BY sort_order ASC');
        $roles = Database::fetchAll('SELECT id, slug, name FROM user_roles ORDER BY id ASC');

        $groups = [];
        $rules = [];
        $logs = [];
        try {
            $groups = Database::fetchAll(
                'SELECT g.*, (SELECT COUNT(*) FROM user_group_members m WHERE m.group_id = g.id) AS member_count
                 FROM user_groups g ORDER BY g.id DESC'
            );
            $rules = Database::fetchAll(
                'SELECT ar.*, u.full_name AS target_user_name, u.email AS target_user_email, grp.name AS target_group_name
                 FROM access_rules ar
                 LEFT JOIN users u ON (ar.target_type = "user" AND ar.target_id = CAST(u.id AS CHAR))
                 LEFT JOIN user_groups grp ON (ar.target_type = "group" AND ar.target_id = CAST(grp.id AS CHAR))
                 WHERE ar.revoked_at IS NULL
                 ORDER BY ar.is_active DESC, ar.id DESC LIMIT 120'
            );
            $logs = Database::fetchAll(
                'SELECT l.*, u.full_name AS admin_name
                 FROM access_change_logs l
                 LEFT JOIN users u ON u.id = l.admin_user_id
                 ORDER BY l.id DESC LIMIT 80'
            );
        } catch (Throwable) {
        }

        Response::success([
            'policy' => $policy,
            'features' => $features,
            'plans' => $plans,
            'roles' => $roles,
            'groups' => $groups,
            'rules' => $rules,
            'logs' => $logs,
        ]);
    }

    if ($route === 'admin/access/global-policy' && $method === 'PUT') {
        $b = Security::readJsonBody();
        $prev = AccessControlService::getGlobalPolicy();

        $allowedModes = ['free_for_everyone', 'paid_for_everyone', 'mixed', 'custom', 'maintenance'];
        $globalMode = in_array($b['global_mode'] ?? '', $allowedModes, true) ? $b['global_mode'] : 'paid_for_everyone';

        $allowedScopes = ['everyone', 'selected_users', 'new_users', 'existing_users', 'active_subscribers', 'expired_subscribers', 'selected_roles', 'selected_groups'];
        $scope = in_array($b['temp_free_scope'] ?? '', $allowedScopes, true) ? $b['temp_free_scope'] : 'everyone';

        $tempFreeOn = !empty($b['temporary_free_mode']) ? 1 : 0;
        if ($globalMode === 'free_for_everyone') {
            $tempFreeOn = 1;
            $scope = 'everyone';
        } elseif ($globalMode === 'paid_for_everyone' || $globalMode === 'maintenance') {
            $tempFreeOn = 0;
        }

        $window = AccessControlService::computeWindow(
            $b['duration_preset'] ?? null,
            isset($b['starts_at']) ? (string)$b['starts_at'] : null,
            isset($b['expires_at']) ? (string)$b['expires_at'] : null
        );
        if (!empty($b['duration_preset']) && $b['duration_preset'] === 'lifetime') {
            $window['expires_at'] = null;
        }

        $scopeCfg = is_array($b['scope_config'] ?? null) ? $b['scope_config'] : [];
        $cleanScopeCfg = [
            'new_user_window_days' => max(1, (int)($scopeCfg['new_user_window_days'] ?? 7)),
            'daily_free_ai_cap' => max(0, (int)($scopeCfg['daily_free_ai_cap'] ?? 0)),
            'selected_roles' => array_values(array_map('strval', (array)($scopeCfg['selected_roles'] ?? []))),
            'selected_group_ids' => array_values(array_map('intval', (array)($scopeCfg['selected_group_ids'] ?? []))),
            'selected_user_ids' => array_values(array_map('intval', (array)($scopeCfg['selected_user_ids'] ?? []))),
        ];

        $maintMsg = Security::sanitizeText((string)($b['maintenance_message'] ?? $prev['maintenance_message']), 480);
        $autoRestore = array_key_exists('auto_restore_paid', $b) ? (!empty($b['auto_restore_paid']) ? 1 : 0) : 1;
        $prevModeToSave = ($prev['global_mode'] !== 'free_for_everyone' && $prev['global_mode'] !== 'maintenance')
            ? $prev['global_mode']
            : ($prev['previous_mode'] ?: 'paid_for_everyone');

        Database::execute(
            'INSERT INTO access_policies
             (policy_key, global_mode, temporary_free_mode, temp_free_scope, previous_mode, scope_config_json, maintenance_message, starts_at, expires_at, auto_restore_paid, updated_by_admin_id)
             VALUES ("default", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               global_mode = VALUES(global_mode),
               temporary_free_mode = VALUES(temporary_free_mode),
               temp_free_scope = VALUES(temp_free_scope),
               previous_mode = VALUES(previous_mode),
               scope_config_json = VALUES(scope_config_json),
               maintenance_message = VALUES(maintenance_message),
               starts_at = VALUES(starts_at),
               expires_at = VALUES(expires_at),
               auto_restore_paid = VALUES(auto_restore_paid),
               updated_by_admin_id = VALUES(updated_by_admin_id)',
            [
                $globalMode,
                $tempFreeOn,
                $scope,
                $prevModeToSave,
                json_encode($cleanScopeCfg, JSON_UNESCAPED_UNICODE),
                $maintMsg,
                $window['starts_at'],
                $window['expires_at'],
                $autoRestore,
                (int)$admin['id'],
            ]
        );

        Database::execute(
            'INSERT INTO website_settings (setting_key, setting_value, setting_group) VALUES ("maintenance_mode", ?, "system")
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$globalMode === 'maintenance' ? '1' : '0']
        );
        Database::execute(
            'INSERT INTO website_settings (setting_key, setting_value, setting_group) VALUES ("temporary_free_mode", ?, "monetization")
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$tempFreeOn ? '1' : '0']
        );

        AccessControlService::logAccessChange(
            (int)$admin['id'],
            'global_access_policy_updated',
            'global_policy',
            'default',
            ['global_mode' => $prev['global_mode'], 'temporary_free_mode' => $prev['temporary_free_mode'], 'temp_free_scope' => $prev['temp_free_scope'], 'expires_at' => $prev['expires_at']],
            ['global_mode' => $globalMode, 'temporary_free_mode' => $tempFreeOn, 'temp_free_scope' => $scope, 'expires_at' => $window['expires_at']],
            Security::sanitizeText((string)($b['change_note'] ?? 'Updated via Admin Access Control Center'), 240)
        );

        Response::success(AccessControlService::getGlobalPolicy(), 'Global access policy updated.');
    }

    if ($route === 'admin/access/restore-paid' && $method === 'POST') {
        $prev = AccessControlService::getGlobalPolicy();
        $restoreMode = in_array($prev['previous_mode'], ['paid_for_everyone', 'mixed', 'custom'], true)
            ? $prev['previous_mode']
            : 'paid_for_everyone';

        Database::execute(
            'UPDATE access_policies SET global_mode = ?, temporary_free_mode = 0 WHERE policy_key = "default"',
            [$restoreMode]
        );
        Database::execute('UPDATE website_settings SET setting_value = "0" WHERE setting_key IN ("maintenance_mode", "temporary_free_mode")');

        AccessControlService::logAccessChange(
            (int)$admin['id'],
            'restore_paid_mode',
            'global_policy',
            'default',
            ['global_mode' => $prev['global_mode'], 'temporary_free_mode' => $prev['temporary_free_mode']],
            ['global_mode' => $restoreMode, 'temporary_free_mode' => 0],
            'Manual rollback to preserved paid access policy.'
        );

        Response::success(AccessControlService::getGlobalPolicy(), "Restored access mode to {$restoreMode}.");
    }

    if ($route === 'admin/access/users' && $method === 'GET') {
        $q = trim((string)($_GET['q'] ?? ''));
        $params = [];
        $where = '';
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where = 'WHERE (CAST(u.id AS CHAR) = ? OR u.full_name LIKE ? OR u.email LIKE ? OR u.phone_e164 LIKE ?)';
            $params = [$q, $like, $like, $like];
        }
        $users = Database::fetchAll(
            "SELECT u.id, u.uuid, u.full_name, u.email, u.phone_e164, u.account_status, u.created_at, u.last_login_at,
                    r.slug AS role_slug,
                    (SELECT p.name FROM subscriptions s INNER JOIN subscription_plans p ON p.id = s.plan_id
                     WHERE s.user_id = u.id AND s.status = 'active' AND s.expires_at > NOW() ORDER BY s.expires_at DESC LIMIT 1) AS active_plan_name,
                    (SELECT COUNT(*) FROM free_trial_records f WHERE f.user_id = u.id) AS trials_used,
                    (SELECT COALESCE(SUM(credits_remaining), 0) FROM feature_entitlements fe WHERE fe.user_id = u.id) AS feature_credits
             FROM users u
             INNER JOIN user_roles r ON r.id = u.role_id
             {$where}
             ORDER BY u.id DESC LIMIT 50",
            $params
        );
        Response::success($users);
    }

    if (preg_match('#^admin/access/users/(\d+)/preview$#', $route, $m) && $method === 'GET') {
        $preview = AccessControlService::previewUserAccess((int)$m[1]);
        if (empty($preview)) {
            Response::error('User not found.', 404);
        }
        Response::success($preview);
    }

    if ($route === 'admin/access/rules' && $method === 'POST') {
        $b = Security::readJsonBody();
        $targetType = in_array($b['target_type'] ?? '', ['user', 'group', 'role', 'feature'], true) ? $b['target_type'] : '';
        $targetId = Security::sanitizeText((string)($b['target_id'] ?? ''), 64);
        $featureKey = Security::sanitizeText((string)($b['feature_key'] ?? '*'), 64) ?: '*';
        $allowedModes = [
            'free', 'paid', 'trial', 'lifetime_free', 'temp_free', 'disabled',
            'free_for_everyone', 'paid_for_everyone', 'free_selected_users', 'paid_selected_users', 'custom',
        ];
        $accessMode = in_array($b['access_mode'] ?? '', $allowedModes, true) ? $b['access_mode'] : '';

        if ($targetType === '' || $targetId === '' || $accessMode === '') {
            Response::error('target_type, target_id, and access_mode are required.', 422);
        }
        if ($targetType === 'user') {
            $uCheck = Database::fetchOne('SELECT id, role_id FROM users WHERE id = ? LIMIT 1', [(int)$targetId]);
            if ($uCheck === null) {
                Response::error('Target user not found.', 404);
            }
        }

        $window = AccessControlService::computeWindow(
            $b['duration_preset'] ?? null,
            isset($b['starts_at']) ? (string)$b['starts_at'] : null,
            isset($b['expires_at']) ? (string)$b['expires_at'] : null
        );
        $isLife = ($accessMode === 'lifetime_free' || ($b['duration_preset'] ?? '') === 'lifetime') ? 1 : 0;
        $customPrice = (isset($b['custom_price_inr']) && $b['custom_price_inr'] !== '') ? max(0.0, (float)$b['custom_price_inr']) : null;
        $discountPct = (isset($b['discount_percent']) && $b['discount_percent'] !== '') ? min(100.0, max(0.0, (float)$b['discount_percent'])) : null;
        $reason = Security::sanitizeText((string)($b['reason'] ?? ''), 240);

        $ruleId = Database::insert(
            'INSERT INTO access_rules
             (target_type, target_id, feature_key, access_mode, custom_price_inr, discount_percent, starts_at, expires_at, is_lifetime, is_active, reason, created_by_admin_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)',
            [$targetType, $targetId, $featureKey, $accessMode, $customPrice, $discountPct, $window['starts_at'], $window['expires_at'], $isLife, $reason, (int)$admin['id']]
        );

        AccessControlService::logAccessChange((int)$admin['id'], 'access_rule_created', $targetType, $targetId, null, [
            'rule_id' => $ruleId,
            'feature_key' => $featureKey,
            'access_mode' => $accessMode,
            'expires_at' => $window['expires_at'],
            'is_lifetime' => $isLife,
            'custom_price_inr' => $customPrice,
            'discount_percent' => $discountPct,
        ], $reason);

        Response::success(['id' => $ruleId], 'Access rule saved.');
    }

    if (preg_match('#^admin/access/rules/(\d+)/revoke$#', $route, $m) && $method === 'POST') {
        $ruleId = (int)$m[1];
        $prev = Database::fetchOne('SELECT * FROM access_rules WHERE id = ? LIMIT 1', [$ruleId]);
        if ($prev === null) {
            Response::error('Access rule not found.', 404);
        }
        Database::execute('UPDATE access_rules SET is_active = 0, revoked_at = NOW() WHERE id = ?', [$ruleId]);
        AccessControlService::logAccessChange((int)$admin['id'], 'access_rule_revoked', $prev['target_type'], $prev['target_id'], $prev, ['is_active' => 0]);
        Response::success(null, 'Access rule revoked.');
    }

    if ($route === 'admin/access/groups' && $method === 'POST') {
        $b = Security::readJsonBody();
        $name = Security::sanitizeText((string)($b['name'] ?? ''), 120);
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', trim((string)($b['slug'] ?? $name))) ?: '');
        $desc = Security::sanitizeText((string)($b['description'] ?? ''), 240);
        if ($name === '' || $slug === '') {
            Response::error('Group name is required.', 422);
        }
        $gid = Database::insert(
            'INSERT INTO user_groups (slug, name, description, is_active) VALUES (?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), is_active = 1',
            [$slug, $name, $desc]
        );
        AccessControlService::logAccessChange((int)$admin['id'], 'user_group_saved', 'group', (string)$gid, null, ['slug' => $slug, 'name' => $name]);
        Response::success(['id' => $gid, 'slug' => $slug], 'User group saved.');
    }

    if (preg_match('#^admin/access/groups/(\d+)/members$#', $route, $m) && $method === 'POST') {
        $gid = (int)$m[1];
        $b = Security::readJsonBody();
        $action = ($b['action'] ?? 'add') === 'remove' ? 'remove' : 'add';
        $uid = (int)($b['user_id'] ?? 0);
        if ($uid <= 0) {
            Response::error('Valid user_id is required.', 422);
        }
        if ($action === 'remove') {
            Database::execute('DELETE FROM user_group_members WHERE group_id = ? AND user_id = ?', [$gid, $uid]);
        } else {
            Database::execute(
                'INSERT IGNORE INTO user_group_members (group_id, user_id, added_by_admin_id) VALUES (?, ?, ?)',
                [$gid, $uid, (int)$admin['id']]
            );
        }
        AccessControlService::logAccessChange((int)$admin['id'], 'group_member_' . $action, 'group', (string)$gid, null, ['user_id' => $uid]);
        Response::success(null, $action === 'remove' ? 'Member removed from group.' : 'Member added to group.');
    }

    if ($route === 'admin/access/grant-complimentary' && $method === 'POST') {
        $b = Security::readJsonBody();
        $userId = (int)($b['user_id'] ?? 0);
        $grantType = ($b['grant_type'] ?? 'subscription') === 'credit' ? 'credit' : 'subscription';
        $targetSlug = Security::sanitizeText((string)($b['target_slug'] ?? ''), 64);
        $days = max(1, (int)($b['days'] ?? 30));
        $credits = max(1, (int)($b['credits'] ?? 1));

        if ($userId <= 0 || $targetSlug === '') {
            Response::error('user_id and target_slug are required.', 422);
        }

        if ($grantType === 'subscription') {
            $plan = Database::fetchOne('SELECT * FROM subscription_plans WHERE slug = ? LIMIT 1', [$targetSlug]);
            if ($plan === null) {
                Response::error('Plan not found.', 404);
            }
            Database::execute('UPDATE subscriptions SET status = "expired" WHERE user_id = ? AND status = "active"', [$userId]);
            Database::insert(
                'INSERT INTO subscriptions (user_id, plan_id, status, gateway, starts_at, expires_at)
                 VALUES (?, ?, "active", "admin_grant", NOW(), DATE_ADD(NOW(), INTERVAL ? DAY))',
                [$userId, (int)$plan['id'], $days]
            );
            AccessControlService::logAccessChange((int)$admin['id'], 'complimentary_subscription_granted', 'user', (string)$userId, null, ['plan' => $targetSlug, 'days' => $days]);
            Response::success(null, "Complimentary {$plan['name']} granted for {$days} days.");
        } else {
            Database::insert(
                'INSERT INTO feature_entitlements (user_id, feature_key, entitlement_type, credits_remaining)
                 VALUES (?, ?, "single_credit", ?)',
                [$userId, $targetSlug, $credits]
            );
            AccessControlService::logAccessChange((int)$admin['id'], 'complimentary_credits_granted', 'user', (string)$userId, null, ['feature' => $targetSlug, 'credits' => $credits]);
            Response::success(null, "Granted {$credits} complimentary credit(s) for {$targetSlug}.");
        }
    }

    // --- Admin Signal Management (Live Message Feed Config, Admin Signal Composer, Audit & AI Signals) ---
    if ($route === 'admin/signals' && $method === 'GET') {
        SchemaHelper::ensureSignalsSchema();
        require_once dirname(__DIR__) . '/config/config.php';
        $appUrl = rtrim((string)(hv_config()['app']['url'] ?? 'https://harshvikgroup.com'), '/');

        $adminRows = Database::fetchAll(
            "SELECT * FROM trading_signals WHERE source = 'manual' ORDER BY is_pinned DESC, id DESC LIMIT 150"
        );
        $aiRows = Database::fetchAll(
            "SELECT * FROM trading_signals WHERE source = 'market_engine' ORDER BY id DESC LIMIT 100"
        );
        $liveMsgs = Database::fetchAll(
            'SELECT uuid, source_type, origin_label, source_name, sender_name, sender_handle, message_text, caption_text, media_type, media_filename, media_local_path, external_timestamp, created_at
             FROM live_signal_messages ORDER BY COALESCE(external_timestamp, created_at) DESC, id DESC LIMIT 40'
        );
        foreach ($liveMsgs as &$lm) {
            $lm['media_url'] = !empty($lm['media_local_path']) ? ('/api/signals/media/live/' . $lm['uuid']) : null;
            unset($lm['media_local_path']);
        }
        unset($lm);

        $auditLogs = Database::fetchAll(
            'SELECT l.id, l.signal_uuid, l.admin_user_id, l.action, l.note, l.created_at, u.full_name AS admin_name
             FROM admin_signal_audit_logs l
             LEFT JOIN users u ON u.id = l.admin_user_id
             ORDER BY l.id DESC LIMIT 50'
        );
        $integrationErrors = Database::fetchAll(
            "SELECT id, feature_key, provider, model, latency_ms, created_at
             FROM api_usage_logs
             WHERE status = 'error' AND feature_key IN ('trading_signals', 'live_signals_telegram', 'live_signals_whatsapp')
             ORDER BY id DESC LIMIT 25"
        );

        Response::success([
            'admin_signals' => array_map(static fn($r) => SignalEngineService::formatSignalRow($r), $adminRows),
            'ai_signals' => array_map(static fn($r) => SignalEngineService::formatSignalRow($r), $aiRows),
            'live_messages' => $liveMsgs,
            'audit_logs' => $auditLogs,
            'integration_errors' => $integrationErrors,
            'telegram_status' => LiveMessagingService::getTelegramConnectionStatus(),
            'whatsapp_status' => LiveMessagingService::getWhatsAppConnectionStatus(),
            'market_data_mode' => MarketDataService::getActiveProviderMode(),
            'webhook_urls' => [
                'telegram' => $appUrl . '/api/webhooks/telegram',
                'whatsapp' => $appUrl . '/api/webhooks/whatsapp',
            ],
        ]);
    }

    if ($route === 'admin/signals' && $method === 'POST') {
        SchemaHelper::ensureSignalsSchema();
        $isMultipart = isset($_FILES['chart_image']) || str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
        $b = $isMultipart ? $_POST : Security::readJsonBody();

        $rawMsg = trim((string)($b['raw_message'] ?? ''));
        $useAiFormat = !empty($b['format_with_ai']) && $rawMsg !== '';

        $parsed = [
            'market_code' => Security::sanitizeText($b['market_code'] ?? 'FOREX', 32) ?: 'FOREX',
            'instrument' => strtoupper(Security::sanitizeText($b['instrument'] ?? '', 64)),
            'timeframe' => strtoupper(Security::sanitizeText($b['timeframe'] ?? '1H', 16) ?: '1H'),
            'direction' => strtoupper(Security::sanitizeText($b['direction'] ?? 'BUY', 16)) ?: 'BUY',
            'entry_price' => Security::sanitizeText($b['entry_price'] ?? '', 64),
            'entry_zone' => Security::sanitizeText($b['entry_zone'] ?? '', 120),
            'stop_loss' => Security::sanitizeText($b['stop_loss'] ?? '', 64),
            'take_profit_1' => Security::sanitizeText($b['take_profit_1'] ?? '', 64),
            'take_profit_2' => Security::sanitizeText($b['take_profit_2'] ?? '', 64),
            'take_profit_3' => Security::sanitizeText($b['take_profit_3'] ?? '', 64),
            'risk_note' => Security::sanitizeText($b['risk_note'] ?? '', 400),
            'formatted_message' => Security::sanitizeText($b['formatted_message'] ?? $rawMsg, 2000),
        ];

        if ($useAiFormat) {
            $aiFormatted = GeminiService::formatTradingSignal($rawMsg, (int)$admin['id']);
            foreach ($aiFormatted as $k => $v) {
                if (($parsed[$k] ?? '') === '' && $v !== '') {
                    $parsed[$k] = $v;
                }
            }
            if ($aiFormatted['formatted_message'] !== '') {
                $parsed['formatted_message'] = $aiFormatted['formatted_message'];
            }
        }

        if ($parsed['instrument'] === '') {
            Response::error('Instrument is required to publish a signal.', 422);
        }
        if (!in_array($parsed['direction'], ['BUY', 'SELL'], true)) {
            $parsed['direction'] = 'BUY';
        }

        $chartImgPath = null;
        $chartImgMime = null;
        if (isset($_FILES['chart_image']) && ($_FILES['chart_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $storedMedia = LiveMessagingService::storeUploadedSignalImage($_FILES['chart_image']);
            $chartImgPath = $storedMedia['rel_path'];
            $chartImgMime = $storedMedia['mime'];
        }

        $entryPrimary = $parsed['entry_price'] !== '' ? $parsed['entry_price'] : $parsed['entry_zone'];
        $hashSeed = strtoupper($parsed['market_code'] . '|' . $parsed['instrument'] . '|' . $parsed['timeframe'] . '|' . $parsed['direction'] . '|' . $entryPrimary . '|' . $parsed['stop_loss'] . '|' . $parsed['take_profit_1']);
        $contentHash = hash('sha256', $hashSeed);
        $dup = Database::fetchOne('SELECT id, uuid FROM trading_signals WHERE content_hash = ? AND source = "manual" LIMIT 1', [$contentHash]);
        if ($dup !== null && empty($b['allow_duplicate'])) {
            Response::error('Duplicate Admin signal detected with identical setup parameters.', 409, 'DUPLICATE_SIGNAL');
        }

        $status = in_array($b['status'] ?? 'approved', ['pending', 'approved', 'rejected'], true) ? $b['status'] : 'approved';
        $tradeStatus = in_array($b['trade_status'] ?? 'active', ['active', 'live', 'target_hit', 'stopped_out', 'invalidated', 'closed', 'expired', 'cancelled'], true) ? strtolower((string)$b['trade_status']) : 'active';
        $isPinned = !empty($b['is_pinned']) ? 1 : 0;

        $extTargets = [
            'telegram' => !empty($b['publish_to_telegram']),
            'whatsapp' => !empty($b['publish_to_whatsapp']),
            'whatsapp_recipient' => Security::sanitizeText($b['whatsapp_recipient'] ?? '', 32),
        ];

        $uuid = Security::uuidv4();
        $pubAt = $status === 'approved' ? gmdate('Y-m-d H:i:s') : null;
        $id = Database::insert(
            'INSERT INTO trading_signals (
                uuid, source, source_channel, content_hash, market_code, instrument, timeframe,
                direction, signal_classification, entry_price, entry_zone, entry_type,
                stop_loss, take_profit_1, take_profit_2, take_profit_3, risk_note,
                raw_message, formatted_message, chart_image_path, chart_image_mime,
                status, is_pinned, trade_status, external_publish_targets_json,
                created_by, published_at
            ) VALUES (?, "manual", "HARSHVIK Admin Desk", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $uuid,
                $contentHash,
                $parsed['market_code'],
                $parsed['instrument'],
                $parsed['timeframe'],
                $parsed['direction'],
                $parsed['direction'],
                $parsed['entry_price'] ?: null,
                $parsed['entry_zone'] ?: null,
                ($parsed['entry_zone'] !== '' && $parsed['entry_price'] === '') ? 'zone' : 'price',
                $parsed['stop_loss'] ?: null,
                $parsed['take_profit_1'] ?: null,
                $parsed['take_profit_2'] ?: null,
                $parsed['take_profit_3'] ?: null,
                $parsed['risk_note'] ?: null,
                $rawMsg !== '' ? $rawMsg : null,
                $parsed['formatted_message'] ?: null,
                $chartImgPath,
                $chartImgMime,
                $status,
                $isPinned,
                $tradeStatus,
                json_encode($extTargets),
                (int)$admin['id'],
                $pubAt,
            ]
        );

        $createdRow = Database::fetchOne('SELECT * FROM trading_signals WHERE id = ? LIMIT 1', [$id]);
        $extResults = [];
        if ($status === 'approved' && ($extTargets['telegram'] || $extTargets['whatsapp']) && !empty($b['confirm_external_publish'])) {
            $extResults = LiveMessagingService::broadcastAdminSignal($createdRow ?: [], $extTargets);
            Database::execute('UPDATE trading_signals SET external_publish_results_json = ? WHERE id = ?', [json_encode($extResults), $id]);
        }

        $notifResult = null;
        if ($status === 'approved' && $createdRow !== null) {
            try {
                $notifResult = NotificationService::notifySignalEvent($createdRow, 'published', (int)$admin['id']);
            } catch (Throwable $e) {
                error_log('[HARSHVIK_NOTIF] Signal publish notification failed: ' . $e->getMessage());
            }
        }

        Database::insert(
            'INSERT INTO admin_signal_audit_logs (signal_uuid, admin_user_id, action, previous_snapshot_json, new_snapshot_json, note)
             VALUES (?, ?, "created", NULL, ?, ?)',
            [$uuid, (int)$admin['id'], json_encode($createdRow, JSON_UNESCAPED_UNICODE), 'Admin published ' . $parsed['instrument'] . ' ' . $parsed['direction']]
        );
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_signal_created', 'signal', $uuid, ['instrument' => $parsed['instrument'], 'status' => $status, 'is_pinned' => $isPinned]);
        Response::success([
            'id' => $id,
            'uuid' => $uuid,
            'signal' => SignalEngineService::formatSignalRow($createdRow ?: []),
            'external_broadcast' => $extResults,
            'notification' => $notifResult['campaign'] ?? null,
        ], 'Admin trading signal saved.', 201);
    }

    if (preg_match('#^admin/signals/([a-f0-9\-]{36})$#i', $route, $m) && in_array($method, ['PATCH', 'PUT', 'POST'], true)) {
        SchemaHelper::ensureSignalsSchema();
        $sig = Database::fetchOne('SELECT * FROM trading_signals WHERE uuid = ? LIMIT 1', [$m[1]]);
        if ($sig === null) {
            Response::error('Signal not found.', 404);
        }
        $isMultipart = isset($_FILES['chart_image']) || str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
        $b = $isMultipart ? $_POST : Security::readJsonBody();

        $status = in_array($b['status'] ?? $sig['status'], ['pending', 'approved', 'rejected'], true) ? ($b['status'] ?? $sig['status']) : $sig['status'];
        $tradeStatus = in_array($b['trade_status'] ?? $sig['trade_status'], ['active', 'live', 'target_hit', 'stopped_out', 'invalidated', 'closed', 'expired', 'cancelled'], true)
            ? strtolower((string)($b['trade_status'] ?? $sig['trade_status']))
            : $sig['trade_status'];
        $isPinned = array_key_exists('is_pinned', $b) ? (!empty($b['is_pinned']) ? 1 : 0) : (int)($sig['is_pinned'] ?? 0);
        $publishedAt = ($status === 'approved' && empty($sig['published_at'])) ? gmdate('Y-m-d H:i:s') : $sig['published_at'];
        $dir = strtoupper(Security::sanitizeText($b['direction'] ?? $sig['direction'], 16));

        $chartImgPath = $sig['chart_image_path'] ?? null;
        $chartImgMime = $sig['chart_image_mime'] ?? null;
        if (isset($_FILES['chart_image']) && ($_FILES['chart_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $storedMedia = LiveMessagingService::storeUploadedSignalImage($_FILES['chart_image']);
            $chartImgPath = $storedMedia['rel_path'];
            $chartImgMime = $storedMedia['mime'];
        }

        Database::execute(
            'UPDATE trading_signals
             SET market_code = ?, instrument = ?, timeframe = ?, direction = ?, signal_classification = ?, entry_price = ?, entry_zone = ?, stop_loss = ?, take_profit_1 = ?, take_profit_2 = ?, take_profit_3 = ?, risk_note = ?, formatted_message = ?, chart_image_path = ?, chart_image_mime = ?, status = ?, is_pinned = ?, trade_status = ?, published_at = ?
             WHERE uuid = ?',
            [
                Security::sanitizeText($b['market_code'] ?? $sig['market_code'], 32),
                strtoupper(Security::sanitizeText($b['instrument'] ?? $sig['instrument'], 64)),
                strtoupper(Security::sanitizeText($b['timeframe'] ?? $sig['timeframe'], 16)),
                $dir,
                $dir,
                array_key_exists('entry_price', $b) ? (Security::sanitizeText($b['entry_price'], 64) ?: null) : $sig['entry_price'],
                array_key_exists('entry_zone', $b) ? (Security::sanitizeText($b['entry_zone'], 120) ?: null) : ($sig['entry_zone'] ?? null),
                array_key_exists('stop_loss', $b) ? (Security::sanitizeText($b['stop_loss'], 64) ?: null) : $sig['stop_loss'],
                array_key_exists('take_profit_1', $b) ? (Security::sanitizeText($b['take_profit_1'], 64) ?: null) : $sig['take_profit_1'],
                array_key_exists('take_profit_2', $b) ? (Security::sanitizeText($b['take_profit_2'], 64) ?: null) : $sig['take_profit_2'],
                array_key_exists('take_profit_3', $b) ? (Security::sanitizeText($b['take_profit_3'], 64) ?: null) : $sig['take_profit_3'],
                array_key_exists('risk_note', $b) ? (Security::sanitizeText($b['risk_note'], 400) ?: null) : $sig['risk_note'],
                array_key_exists('formatted_message', $b) ? (Security::sanitizeText($b['formatted_message'], 2000) ?: null) : $sig['formatted_message'],
                $chartImgPath,
                $chartImgMime,
                $status,
                $isPinned,
                $tradeStatus,
                $publishedAt,
                $m[1],
            ]
        );

        $updated = Database::fetchOne('SELECT * FROM trading_signals WHERE uuid = ? LIMIT 1', [$m[1]]);
        $actionLabel = 'edited';
        if ($tradeStatus !== $sig['trade_status']) {
            $actionLabel = match ($tradeStatus) {
                'closed', 'target_hit' => 'closed',
                'stopped_out', 'invalidated' => 'invalidated',
                'expired', 'cancelled' => 'expired',
                default => 'edited',
            };
        } elseif ($isPinned !== (int)($sig['is_pinned'] ?? 0)) {
            $actionLabel = $isPinned ? 'pinned' : 'unpinned';
        }
        Database::insert(
            'INSERT INTO admin_signal_audit_logs (signal_uuid, admin_user_id, action, previous_snapshot_json, new_snapshot_json, note)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$m[1], (int)$admin['id'], $actionLabel, json_encode($sig, JSON_UNESCAPED_UNICODE), json_encode($updated, JSON_UNESCAPED_UNICODE), Security::sanitizeText($b['audit_note'] ?? "Admin updated signal ({$actionLabel})", 255)]
        );
        $notifEvent = null;
        if ($status === 'approved' && $updated !== null) {
            if (($sig['status'] ?? '') !== 'approved') {
                $notifEvent = 'published';
            } elseif ($tradeStatus !== ($sig['trade_status'] ?? 'active')) {
                if ($tradeStatus === 'cancelled') {
                    $notifEvent = 'cancelled';
                } elseif (in_array($tradeStatus, ['closed', 'target_hit', 'stopped_out', 'invalidated', 'expired'], true)) {
                    $notifEvent = 'closed';
                } else {
                    $notifEvent = 'updated';
                }
            } else {
                $watchKeys = ['instrument', 'direction', 'timeframe', 'entry_price', 'entry_zone', 'stop_loss', 'take_profit_1', 'take_profit_2', 'take_profit_3', 'formatted_message'];
                foreach ($watchKeys as $wk) {
                    if ((string)($sig[$wk] ?? '') !== (string)($updated[$wk] ?? '')) {
                        $notifEvent = 'updated';
                        break;
                    }
                }
            }
        }
        $notifResult = null;
        if ($notifEvent !== null && $updated !== null) {
            try {
                $notifResult = NotificationService::notifySignalEvent($updated, $notifEvent, (int)$admin['id']);
            } catch (Throwable $e) {
                error_log('[HARSHVIK_NOTIF] Signal update notification failed: ' . $e->getMessage());
            }
        }

        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_signal_updated', 'signal', $m[1], ['status' => $status, 'trade_status' => $tradeStatus, 'is_pinned' => $isPinned]);
        $formattedSig = SignalEngineService::formatSignalRow($updated ?: []);
        $formattedSig['notification'] = $notifResult['campaign'] ?? null;
        Response::success($formattedSig, 'Signal updated.');
    }

    if (preg_match('#^admin/signals/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'DELETE') {
        SchemaHelper::ensureSignalsSchema();
        $sig = Database::fetchOne('SELECT * FROM trading_signals WHERE uuid = ? LIMIT 1', [$m[1]]);
        if ($sig !== null) {
            Database::insert(
                'INSERT INTO admin_signal_audit_logs (signal_uuid, admin_user_id, action, previous_snapshot_json, new_snapshot_json, note)
                 VALUES (?, ?, "deleted", ?, NULL, ?)',
                [$m[1], (int)$admin['id'], json_encode($sig, JSON_UNESCAPED_UNICODE), 'Admin deleted signal ' . $sig['instrument']]
            );
        }
        Database::execute('DELETE FROM trading_signals WHERE uuid = ?', [$m[1]]);
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_signal_deleted', 'signal', $m[1]);
        Response::success(null, 'Signal deleted.');
    }

    if ($route === 'admin/signals/sources' && $method === 'POST') {
        SchemaHelper::ensureSignalsSchema();
        $b = Security::readJsonBody();
        $provider = (string)($b['provider'] ?? '');
        if (!in_array($provider, ['telegram_channel', 'telegram_bot', 'whatsapp'], true)) {
            Response::error('Invalid source provider.', 422);
        }
        $sourceName = Security::sanitizeText($b['source_name'] ?? '', 120);
        $extId = Security::sanitizeText($b['external_source_id'] ?? '', 128);
        if ($sourceName === '' || $extId === '') {
            Response::error('Source label and external ID are required.', 422);
        }
        $isEnabled = isset($b['is_enabled']) ? (!empty($b['is_enabled']) ? 1 : 0) : 1;
        Database::execute(
            'INSERT INTO signal_sources (uuid, provider, source_name, external_source_id, is_enabled)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE source_name = VALUES(source_name), is_enabled = VALUES(is_enabled)',
            [Security::uuidv4(), $provider, $sourceName, $extId, $isEnabled]
        );
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_signal_source_saved', 'signal_source', $provider, ['source_name' => $sourceName]);
        Response::success(null, 'Authorized source saved.');
    }

    if (preg_match('#^admin/signals/sources/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'PATCH') {
        SchemaHelper::ensureSignalsSchema();
        $b = Security::readJsonBody();
        $isEnabled = !empty($b['is_enabled']) ? 1 : 0;
        Database::execute('UPDATE signal_sources SET is_enabled = ? WHERE uuid = ?', [$isEnabled, $m[1]]);
        Response::success(null, 'Source status updated.');
    }

    if (preg_match('#^admin/signals/sources/([a-f0-9\-]{36})$#i', $route, $m) && $method === 'DELETE') {
        SchemaHelper::ensureSignalsSchema();
        Database::execute('DELETE FROM signal_sources WHERE uuid = ?', [$m[1]]);
        Response::success(null, 'Source removed.');
    }

    if ($route === 'admin/signals/sync-telegram' && $method === 'POST') {
        $sync = LiveMessagingService::syncTelegramUpdates();
        if (empty($sync['ok'])) {
            Response::error((string)($sync['message'] ?? 'Telegram sync failed.'), 502, 'TELEGRAM_SYNC_FAILED');
        }
        Response::success($sync, 'Telegram updates checked.');
    }

    if ($route === 'admin/signals/telegram-settings' && $method === 'POST') {
        $b = Security::readJsonBody();
        $pairs = [
            'telegram_channel_id' => Security::sanitizeText($b['channel_id'] ?? '', 120),
            'telegram_auto_publish' => !empty($b['auto_publish']) ? '1' : '0',
        ];
        foreach ($pairs as $k => $v) {
            Database::execute(
                'INSERT INTO website_settings (setting_key, setting_value, setting_group) VALUES (?, ?, "signals")
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                [$k, $v]
            );
        }
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_telegram_settings_updated', 'settings', 'signals');
        Response::success(null, 'Telegram channel preferences saved.');
    }

    // --- Chart Intelligence Monitoring ---
    if ($route === 'admin/chart-monitor' && $method === 'GET') {
        $total = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM ai_analyses WHERE is_test_record = 0')['c'] ?? 0);
        $insufficient = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM ai_analyses WHERE is_test_record = 0 AND status = 'insufficient_image'")['c'] ?? 0);
        $byDepth = Database::fetchAll('SELECT analysis_depth, COUNT(*) AS cnt FROM ai_analyses WHERE is_test_record = 0 GROUP BY analysis_depth');
        $byMarket = Database::fetchAll('SELECT market_code, COUNT(*) AS cnt FROM ai_analyses WHERE is_test_record = 0 GROUP BY market_code ORDER BY cnt DESC LIMIT 10');
        $topInst = Database::fetchAll('SELECT instrument, COUNT(*) AS cnt FROM ai_analyses WHERE is_test_record = 0 GROUP BY instrument ORDER BY cnt DESC LIMIT 10');
        $recentErrors = Database::fetchAll(
            "SELECT id, feature_key, model, status, latency_ms, created_at
             FROM api_usage_logs WHERE status = 'error' ORDER BY id DESC LIMIT 30"
        );
        Response::success([
            'total_analyses' => $total,
            'insufficient_image_count' => $insufficient,
            'by_depth' => $byDepth,
            'by_market' => $byMarket,
            'top_instruments' => $topInst,
            'recent_api_errors' => $recentErrors,
        ]);
    }

    // --- Market Data Feeds & Integration Health Status (Safe: never returns keys) ---
    if ($route === 'admin/market-status' && $method === 'GET') {
        require_once dirname(__DIR__) . '/config/config.php';
        $cfg = hv_config();
        $md = $cfg['market_data'] ?? [];
        $sms = $cfg['sms'] ?? [];
        $google = $cfg['google'] ?? [];
        $rzp = $cfg['razorpay'] ?? [];

        $recentErrors = Database::fetchAll(
            "SELECT id, feature_key, provider, model, latency_ms, created_at
             FROM api_usage_logs WHERE status = 'error' ORDER BY id DESC LIMIT 40"
        );
        $providerMode = MarketDataService::getActiveProviderMode();
        $tgSt = LiveMessagingService::getTelegramConnectionStatus();
        $waSt = LiveMessagingService::getWhatsAppConnectionStatus();
        $vapidSt = WebPushService::getPublicStatus();
        $signalStats = [
            'total_signals' => (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM trading_signals')['c'] ?? 0),
            'live_engine_signals' => (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM trading_signals WHERE source = 'market_engine'")['c'] ?? 0),
            'signals_feature_enabled' => (int)(Database::fetchOne("SELECT is_enabled FROM features_catalog WHERE feature_key = 'trading_signals' LIMIT 1")['is_enabled'] ?? 1) === 1,
        ];
        Response::success([
            'provider_mode' => $providerMode,
            'signal_stats' => $signalStats,
            'integrations' => [
                ['name' => 'Gemini Vision & Assistant AI', 'configured' => GeminiService::isConfigured(), 'mode' => GeminiService::isConfigured() ? 'Connected' : 'Missing Key'],
                ['name' => 'Market Data Feeds (Kraken / Yahoo / Twelve Data)', 'configured' => $providerMode !== 'disabled', 'mode' => strtoupper($providerMode) . (($md['twelve_data_key'] ?? '') !== '' ? ' + Twelve Data Key' : ' (Verified Public Feeds)')],
                ['name' => 'Finnhub (Economic Calendar)', 'configured' => ($md['finnhub_key'] ?? '') !== '', 'mode' => ($md['finnhub_key'] ?? '') !== '' ? 'Live Feed Connected' : 'Not Connected'],
                ['name' => 'TradingEconomics Calendar', 'configured' => ($md['trading_economics_key'] ?? '') !== '', 'mode' => ($md['trading_economics_key'] ?? '') !== '' ? 'Configured' : 'Not Connected'],
                ['name' => 'MessageCentral VerifyNow (SMS OTP)', 'configured' => ($sms['mc_customer_id'] ?? '') !== '', 'mode' => ($sms['mc_customer_id'] ?? '') !== '' ? 'Configured' : 'Missing Key'],
                ['name' => 'Google OAuth 2.0', 'configured' => ($google['client_id'] ?? '') !== '' && ($google['client_secret'] ?? '') !== '', 'mode' => ($google['client_id'] ?? '') !== '' ? 'Configured' : 'Not Configured'],
                ['name' => 'Razorpay Backend Gateway', 'configured' => ($rzp['key_id'] ?? '') !== '', 'mode' => ($rzp['key_id'] ?? '') !== '' ? 'Preserved (Hidden from Free UI)' : 'Preserved (Unconfigured)'],
                ['name' => 'Telegram Bot & Channel Ingestion', 'configured' => $tgSt['status'] === 'ACTIVE_VERIFIED', 'mode' => $tgSt['status'] . ' (' . $tgSt['messages_received'] . ' msgs)'],
                ['name' => 'WhatsApp Business Cloud Webhook', 'configured' => $waSt['status'] === 'ACTIVE_VERIFIED', 'mode' => $waSt['status'] . ' (' . $waSt['messages_received'] . ' msgs)'],
                ['name' => 'Browser Web Push (VAPID)', 'configured' => !empty($vapidSt['configured']), 'mode' => !empty($vapidSt['configured']) ? ('Configured (' . strtoupper((string)$vapidSt['source']) . ')') : 'Not Configured'],
            ],
            'error_logs' => $recentErrors,
        ]);
    }

    if ($route === 'admin/market-provider' && $method === 'POST') {
        $b = Security::readJsonBody();
        $mode = strtolower(trim((string)($b['provider_mode'] ?? 'auto')));
        if (!in_array($mode, ['auto', 'twelve_data', 'public_feeds', 'disabled'], true)) {
            Response::error('Invalid market data provider mode.', 422);
        }
        Database::execute(
            'INSERT INTO website_settings (setting_key, setting_value, setting_group) VALUES ("market_data_provider", ?, "integrations")
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$mode]
        );
        if (isset($b['trading_signals_enabled'])) {
            SchemaHelper::ensureFeaturesCatalog();
            $sigEn = !empty($b['trading_signals_enabled']) ? 1 : 0;
            Database::execute('UPDATE features_catalog SET is_enabled = ? WHERE feature_key = "trading_signals"', [$sigEn]);
        }
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_market_provider_updated', 'settings', 'market_data', ['provider_mode' => $mode]);
        Response::success(['provider_mode' => $mode], 'Market data provider configuration saved.');
    }

    if ($route === 'admin/signals/generate' && $method === 'POST') {
        $b = Security::readJsonBody();
        $inst = Security::sanitizeText((string)($b['instrument'] ?? 'XAUUSD'), 64) ?: 'XAUUSD';
        $tf = strtoupper(Security::sanitizeText((string)($b['timeframe'] ?? '1H'), 16) ?: '1H');
        $gen = SignalEngineService::generateAndStoreSignal($inst, $tf, (int)$admin['id'], true);
        if (empty($gen['ok'])) {
            Response::error((string)($gen['message'] ?? 'Live market data unavailable.'), 503, 'LIVE_MARKET_DATA_UNAVAILABLE');
        }
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_quant_signal_generated', 'signal', (string)$gen['signal']['uuid'], ['instrument' => $inst, 'timeframe' => $tf]);
        Response::success($gen, 'Live technical signal generated.');
    }

    // --- Notification Management & Web Push Control ---
    if ($route === 'admin/notifications' && $method === 'GET') {
        SchemaHelper::ensureNotificationsSchema();
        $campaigns = Database::fetchAll(
            'SELECT nc.*, tu.full_name AS target_user_name, tu.email AS target_user_email, cu.full_name AS created_by_name
             FROM notification_campaigns nc
             LEFT JOIN users tu ON tu.id = nc.target_user_id
             LEFT JOIN users cu ON cu.id = nc.created_by
             ORDER BY nc.id DESC LIMIT 50'
        );
        $agg = Database::fetchOne(
            'SELECT
                COUNT(*) AS total_campaigns,
                COALESCE(SUM(in_app_sent), 0) AS total_in_app_sent,
                COALESCE(SUM(push_sent), 0) AS total_push_sent,
                COALESCE(SUM(push_failed), 0) AS total_push_failed,
                COALESCE(SUM(push_expired), 0) AS total_push_expired
             FROM notification_campaigns'
        ) ?: [];
        $activeSubs = (int)(Database::fetchOne('SELECT COUNT(*) AS c FROM push_subscriptions WHERE is_active = 1')['c'] ?? 0);
        $pendingQueue = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM push_delivery_queue WHERE status = 'pending' OR (status = 'failed' AND attempts < max_attempts)")['c'] ?? 0);
        $activeUsers = (int)(Database::fetchOne("SELECT COUNT(*) AS c FROM users WHERE account_status = 'active'")['c'] ?? 0);
        $recentFailures = Database::fetchAll(
            "SELECT q.id, q.campaign_id, q.user_id, q.status, q.attempts, q.http_status, q.error_message, q.created_at
             FROM push_delivery_queue q
             WHERE q.status IN ('failed', 'expired')
             ORDER BY q.id DESC LIMIT 20"
        );
        Response::success([
            'campaigns' => $campaigns,
            'summary' => [
                'total_campaigns' => (int)($agg['total_campaigns'] ?? 0),
                'total_in_app_sent' => (int)($agg['total_in_app_sent'] ?? 0),
                'total_push_sent' => (int)($agg['total_push_sent'] ?? 0),
                'total_push_failed' => (int)($agg['total_push_failed'] ?? 0),
                'total_push_expired' => (int)($agg['total_push_expired'] ?? 0),
                'active_subscriptions' => $activeSubs,
                'pending_queue' => $pendingQueue,
                'active_users' => $activeUsers,
            ],
            'vapid' => WebPushService::getPublicStatus(),
            'recent_push_failures' => $recentFailures,
        ]);
    }

    if ($route === 'admin/notifications/users' && $method === 'GET') {
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $users = Database::fetchAll(
                "SELECT id, full_name, email, phone_e164
                 FROM users
                 WHERE account_status = 'active' AND (full_name LIKE ? OR email LIKE ? OR phone_e164 LIKE ? OR CAST(id AS CHAR) = ?)
                 ORDER BY id DESC LIMIT 30",
                [$like, $like, $like, $q]
            );
        } else {
            $users = Database::fetchAll(
                "SELECT id, full_name, email, phone_e164 FROM users WHERE account_status = 'active' ORDER BY id DESC LIMIT 30"
            );
        }
        Response::success($users);
    }

    if ($route === 'admin/notifications/send' && $method === 'POST') {
        SchemaHelper::ensureNotificationsSchema();
        $b = Security::readJsonBody();
        $targetType = ($b['target_type'] ?? 'all') === 'selected' ? 'selected' : 'all';
        $targetUserId = isset($b['target_user_id']) && is_numeric($b['target_user_id']) ? (int)$b['target_user_id'] : null;
        $title = Security::sanitizeText((string)($b['title'] ?? ''), 160);
        $message = Security::sanitizeText((string)($b['message'] ?? ''), 2000);
        $notifType = strtolower(trim((string)($b['notification_type'] ?? 'announcement')));
        $destUrl = trim((string)($b['destination_url'] ?? ''));
        $idemKey = preg_replace('/[^a-zA-Z0-9_\-:]/', '', (string)($b['idempotency_key'] ?? ''));

        if ($title === '' || $message === '') {
            Response::error('Notification title and message are required.', 422);
        }
        if ($targetType === 'selected' && ($targetUserId === null || $targetUserId <= 0)) {
            Response::error('Select a valid recipient user.', 422);
        }

        $eventKey = $idemKey !== ''
            ? ('admin_req:' . (int)$admin['id'] . ':' . substr($idemKey, 0, 80))
            : '';

        try {
            $result = NotificationService::dispatchCampaign([
                'title' => $title,
                'message' => $message,
                'notification_type' => $notifType,
                'destination_url' => $destUrl,
                'source' => 'admin_manual',
                'target_type' => $targetType,
                'target_user_id' => $targetUserId,
                'event_key' => $eventKey,
                'created_by' => (int)$admin['id'],
            ]);
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }

        if (!empty($result['duplicate'])) {
            Response::error('Duplicate notification submission prevented. This notification was already dispatched.', 409, 'DUPLICATE_NOTIFICATION');
        }

        $camp = $result['campaign'];
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_notification_sent', 'notification_campaign', (string)$camp['uuid'], [
            'target_type' => $targetType,
            'target_user_id' => $targetUserId,
            'in_app_sent' => (int)($camp['in_app_sent'] ?? 0),
            'push_sent' => (int)($camp['push_sent'] ?? 0),
        ]);
        Response::success($camp, 'Notification dispatched.', 201);
    }

    if ($route === 'admin/notifications/retry-queue' && $method === 'POST') {
        $stats = NotificationService::processPushQueue(100);
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_push_queue_retried', 'push_queue', null, $stats);
        Response::success($stats, 'Push delivery queue processed.');
    }

    if ($route === 'admin/notifications/vapid-generate' && $method === 'POST') {
        SchemaHelper::ensureNotificationsSchema();
        $pub = WebPushService::generateAndStoreVapidKeys();
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_vapid_generated', 'web_push', 'vapid');
        Response::success($pub, 'Server VAPID keypair generated securely.');
    }

    return false;
}
