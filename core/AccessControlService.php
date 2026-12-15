<?php
/**
 * HARSHVIK GROUP - Centralized Access Control, Temporary Free Mode & Rule Engine
 *
 * Evaluation Priority Order (strictly enforced server-side):
 * 1. Global Emergency / Maintenance Restrictions
 * 2. Explicit Admin Suspension / Deactivation / User Security Block
 * 3. Individual User-Specific Access Override
 * 4. Group or Role-Based Access Rule
 * 5. Feature-Specific Access Rule (+ features_catalog.is_enabled)
 * 6. Global Access Policy / TEMPORARY_FREE_MODE Scope (without deducting credits/trials)
 * 7. Active Subscription Plan, Purchased Credits & First-Time Free Usage
 */

declare(strict_types=1);

class AccessControlService
{
    public const PASSIVE_FEATURES = [
        'user_dashboard',
        'analysis_history',
        'market_intelligence',
        'technical_indicators',
        'trading_education',
    ];

    /**
     * Load active global access policy with automatic expiry restoration.
     */
    public static function getGlobalPolicy(): array
    {
        $fallbackMaint = '0';
        $fallbackTempFree = '1';
        try {
            $wsRows = Database::fetchAll(
                'SELECT setting_key, setting_value FROM website_settings WHERE setting_key IN ("maintenance_mode", "temporary_free_mode")'
            );
            foreach ($wsRows as $wr) {
                if ($wr['setting_key'] === 'maintenance_mode') {
                    $fallbackMaint = (string)($wr['setting_value'] ?? '0');
                } elseif ($wr['setting_key'] === 'temporary_free_mode') {
                    $fallbackTempFree = (string)($wr['setting_value'] ?? '1');
                }
            }
        } catch (Throwable) {
        }

        $isMaintFallback = ($fallbackMaint === '1');
        $isTempFreeFallback = (!$isMaintFallback && $fallbackTempFree === '1');
        $default = [
            'id' => null,
            'policy_key' => 'default',
            'global_mode' => $isMaintFallback ? 'maintenance' : ($isTempFreeFallback ? 'free_for_everyone' : 'paid_for_everyone'),
            'temporary_free_mode' => $isTempFreeFallback ? 1 : 0,
            'temp_free_scope' => 'everyone',
            'previous_mode' => 'paid_for_everyone',
            'scope_config' => [],
            'maintenance_message' => 'HARSHVIK GROUP is undergoing scheduled maintenance. Please check back shortly.',
            'starts_at' => null,
            'expires_at' => null,
            'auto_restore_paid' => 1,
            'is_scheduled_pending' => false,
            'is_free_window_active' => $isTempFreeFallback,
            'table_ready' => false,
        ];

        try {
            $row = Database::fetchOne('SELECT * FROM access_policies WHERE policy_key = "default" LIMIT 1');
            if ($row === null) {
                return $default;
            }
        } catch (Throwable) {
            return $default;
        }

        $now = time();
        $scopeConfig = json_decode((string)($row['scope_config_json'] ?? '{}'), true);
        if (!is_array($scopeConfig)) {
            $scopeConfig = [];
        }

        // Auto-expire Temporary Free Mode and restore previous Paid rules cleanly
        if ((int)$row['temporary_free_mode'] === 1
            && !empty($row['expires_at'])
            && strtotime((string)$row['expires_at']) <= $now
            && (int)$row['auto_restore_paid'] === 1
        ) {
            $restoreMode = in_array($row['previous_mode'], ['paid_for_everyone', 'mixed', 'custom'], true)
                ? $row['previous_mode']
                : 'paid_for_everyone';
            $prevSnap = [
                'global_mode' => $row['global_mode'],
                'temporary_free_mode' => (int)$row['temporary_free_mode'],
                'expires_at' => $row['expires_at'],
            ];
            Database::execute(
                'UPDATE access_policies SET temporary_free_mode = 0, global_mode = ? WHERE id = ?',
                [$restoreMode, (int)$row['id']]
            );
            $row['temporary_free_mode'] = 0;
            $row['global_mode'] = $restoreMode;
            self::logAccessChange(
                null,
                'auto_expired_restore',
                'global_policy',
                'default',
                $prevSnap,
                ['global_mode' => $restoreMode, 'temporary_free_mode' => 0],
                'Temporary Free Mode expired automatically and restored previous access policy.'
            );
        }

        $startsTs = !empty($row['starts_at']) ? strtotime((string)$row['starts_at']) : null;
        $expiresTs = !empty($row['expires_at']) ? strtotime((string)$row['expires_at']) : null;
        $scheduledPending = ((int)$row['temporary_free_mode'] === 1 && $startsTs !== null && $startsTs > $now);
        $windowActive = ((int)$row['temporary_free_mode'] === 1)
            && !$scheduledPending
            && ($expiresTs === null || $expiresTs > $now);

        if ($fallbackMaint === '1' && $row['global_mode'] !== 'maintenance') {
            $row['global_mode'] = 'maintenance';
        }

        return [
            'id' => (int)$row['id'],
            'policy_key' => $row['policy_key'],
            'global_mode' => $row['global_mode'],
            'temporary_free_mode' => (int)$row['temporary_free_mode'],
            'temp_free_scope' => $row['temp_free_scope'],
            'previous_mode' => $row['previous_mode'],
            'scope_config' => $scopeConfig,
            'maintenance_message' => $row['maintenance_message'] ?: $default['maintenance_message'],
            'starts_at' => $row['starts_at'],
            'expires_at' => $row['expires_at'],
            'auto_restore_paid' => (int)$row['auto_restore_paid'],
            'is_scheduled_pending' => $scheduledPending,
            'is_free_window_active' => $windowActive || ($row['global_mode'] === 'free_for_everyone' && !$scheduledPending && ($expiresTs === null || $expiresTs > $now)),
            'table_ready' => true,
        ];
    }

    public static function enforce(array $user, string $featureKey): array
    {
        $entitlement = self::resolveFeatureAccess($user, $featureKey);
        if (!$entitlement['allowed']) {
            $st = (string)($entitlement['status'] ?? 'USED');
            $httpCode = match ($st) {
                'MAINTENANCE' => 503,
                'SUSPENDED', 'DISABLED', 'LOCKED' => 403,
                'QUOTA_EXCEEDED' => 429,
                default => 402,
            };
            $errCode = match ($st) {
                'MAINTENANCE' => 'MAINTENANCE_MODE',
                'SUSPENDED' => 'ACCOUNT_INACTIVE',
                'DISABLED', 'LOCKED' => 'FEATURE_DISABLED',
                'QUOTA_EXCEEDED' => 'QUOTA_EXCEEDED',
                default => 'PAYMENT_REQUIRED',
            };
            Response::error($entitlement['banner'], $httpCode, $errCode, $entitlement);
        }
        return $entitlement;
    }

    public static function getMaintenanceState(?array $user = null): array
    {
        $policy = self::getGlobalPolicy();
        $isMaint = ($policy['global_mode'] === 'maintenance');
        if (!$isMaint || ($user !== null && Auth::isAdmin($user))) {
            return ['blocked' => false, 'message' => ''];
        }
        return [
            'blocked' => true,
            'message' => $policy['maintenance_message'],
        ];
    }

    /**
     * Resolve effective access decision for a user + feature following exact 7-level priority.
     */
    public static function resolveFeatureAccess(array $user, string $featureKey, ?array $policy = null): array
    {
        $policy ??= self::getGlobalPolicy();
        $userId = (int)$user['id'];
        $isAdmin = Auth::isAdmin($user);

        // Priority 1: Global Emergency / Maintenance Mode
        if ($policy['global_mode'] === 'maintenance' && !$isAdmin) {
            return [
                'allowed' => false,
                'status' => 'MAINTENANCE',
                'billing_mode' => null,
                'banner' => $policy['maintenance_message'],
                'reason' => 'Global maintenance mode is active.',
                'rule_source' => 'global_maintenance',
                'expires_at' => null,
                'single_use_price_inr' => 0.0,
            ];
        }

        // Priority 2: Account Suspension / Deactivation (Free Mode never unlocks suspended accounts)
        if (($user['account_status'] ?? 'active') !== 'active') {
            return [
                'allowed' => false,
                'status' => 'SUSPENDED',
                'billing_mode' => null,
                'banner' => 'Account is suspended or deactivated. Contact support.',
                'reason' => 'Account status is ' . ($user['account_status'] ?? 'inactive') . '.',
                'rule_source' => 'user_account_status',
                'expires_at' => null,
                'single_use_price_inr' => 0.0,
            ];
        }

        // Administrators always retain unlimited free access (including Testing Mode isolation)
        if ($isAdmin) {
            $testingMode = !empty($user['testing_mode_enabled']);
            return [
                'allowed' => true,
                'status' => 'ADMIN_UNLIMITED',
                'billing_mode' => $testingMode ? 'admin_test' : 'admin_free',
                'banner' => $testingMode
                    ? 'Admin Testing Mode Active — Unlimited Free Access (Test records isolated).'
                    : 'Administrator Account — Unlimited Free Access.',
                'reason' => 'Privileged administrator role bypasses payment gates.',
                'rule_source' => 'admin_role',
                'expires_at' => null,
                'single_use_price_inr' => 0.0,
                'is_test_record' => $testingMode ? 1 : 0,
            ];
        }

        $feature = Database::fetchOne(
            'SELECT * FROM features_catalog WHERE feature_key = ? LIMIT 1',
            [$featureKey]
        );
        if ($feature === null && class_exists('SchemaHelper')) {
            SchemaHelper::ensureFeaturesCatalog();
            $feature = Database::fetchOne(
                'SELECT * FROM features_catalog WHERE feature_key = ? LIMIT 1',
                [$featureKey]
            );
        }
        if ($feature === null) {
            if (in_array($featureKey, self::PASSIVE_FEATURES, true)) {
                $feature = [
                    'feature_key' => $featureKey,
                    'name' => ucwords(str_replace('_', ' ', $featureKey)),
                    'is_enabled' => 1,
                    'single_use_price_inr' => 0.0,
                    'promo_price_inr' => null,
                    'first_use_free' => 1,
                ];
            } else {
                return [
                    'allowed' => false,
                    'status' => 'LOCKED',
                    'billing_mode' => null,
                    'banner' => 'Feature is unavailable or not registered.',
                    'reason' => 'Feature key not found in features_catalog.',
                    'rule_source' => 'features_catalog',
                    'expires_at' => null,
                    'single_use_price_inr' => 0.0,
                ];
            }
        }

        $basePrice = (float)($feature['promo_price_inr'] ?? $feature['single_use_price_inr']);
        $roleSlug = (string)($user['role_slug'] ?? 'customer');
        $groupIds = self::getUserGroupIds($userId);

        $activeRules = self::fetchActiveRules($userId, $roleSlug, $groupIds, $featureKey);
        $forcePaidRule = null;

        // Priority 3: Individual User-Specific Access Override
        $userRule = self::pickBestRule($activeRules['user'], $featureKey);
        if ($userRule !== null) {
            $resolved = self::evaluateExplicitRule($userRule, $basePrice, 'user_rule');
            if ($resolved['terminal']) {
                return $resolved['decision'];
            }
            $forcePaidRule = $resolved['paid_override'];
        }

        // Priority 4: Group or Role-Based Access Rule
        $groupOrRoleRules = array_merge($activeRules['group'], $activeRules['role']);
        $groupRoleRule = self::pickBestRule($groupOrRoleRules, $featureKey);
        if ($forcePaidRule === null && $groupRoleRule !== null) {
            $source = $groupRoleRule['target_type'] === 'group' ? 'group_rule' : 'role_rule';
            $resolved = self::evaluateExplicitRule($groupRoleRule, $basePrice, $source);
            if ($resolved['terminal']) {
                return $resolved['decision'];
            }
            $forcePaidRule = $resolved['paid_override'];
        }

        // Priority 5: Feature-Specific Access Rule & Catalog Enable Flag
        if (!(int)$feature['is_enabled']) {
            return [
                'allowed' => false,
                'status' => 'LOCKED',
                'billing_mode' => null,
                'banner' => 'This feature is currently disabled by the platform administrator.',
                'reason' => 'Feature disabled in features_catalog.',
                'rule_source' => 'features_catalog',
                'expires_at' => null,
                'single_use_price_inr' => $basePrice,
            ];
        }

        $featureRule = self::pickBestRule($activeRules['feature'], $featureKey);
        if ($forcePaidRule === null && $featureRule !== null) {
            $resolved = self::evaluateExplicitRule($featureRule, $basePrice, 'feature_rule');
            if ($resolved['terminal']) {
                return $resolved['decision'];
            }
            $forcePaidRule = $resolved['paid_override'];
        }

        // Priority 6: Global Temporary Free Mode (preserves subscriptions, credits & first-use trials)
        if ($forcePaidRule === null && $policy['is_free_window_active'] && self::userMatchesGlobalFreeScope($user, $policy, $groupIds)) {
            $quotaCheck = self::checkTempFreeAiSafetyQuota($userId, $featureKey, $policy);
            if (!$quotaCheck['ok']) {
                return [
                    'allowed' => false,
                    'status' => 'QUOTA_EXCEEDED',
                    'billing_mode' => null,
                    'banner' => $quotaCheck['reason'],
                    'reason' => 'Temporary Free Mode API safety cap reached without charging user.',
                    'rule_source' => 'global_temp_free_quota',
                    'expires_at' => $policy['expires_at'],
                    'single_use_price_inr' => $basePrice,
                ];
            }

            return [
                'allowed' => true,
                'status' => 'TEMPORARILY_FREE',
                'temporarily_free' => true,
                'billing_mode' => 'temporary_free',
                'banner' => 'Included in your HARSHVIK GROUP workspace.',
                'reason' => "Global mode '{$policy['global_mode']}' / scope '{$policy['temp_free_scope']}' active.",
                'rule_source' => 'global_temp_free',
                'expires_at' => $policy['expires_at'],
                'single_use_price_inr' => $basePrice,
                'is_test_record' => 0,
            ];
        }

        // Passive navigation/read features remain accessible in standard Paid Mode unless explicitly restricted above
        if ($forcePaidRule === null && in_array($featureKey, self::PASSIVE_FEATURES, true)) {
            return [
                'allowed' => true,
                'status' => 'INCLUDED',
                'billing_mode' => 'passive_included',
                'banner' => 'Included with registered account.',
                'reason' => 'Default platform access in standard mode.',
                'rule_source' => 'default_included',
                'expires_at' => null,
                'single_use_price_inr' => $basePrice,
                'is_test_record' => 0,
            ];
        }

        // Priority 7: Preserved Subscription Plan, Single Credits, First-Use Trial & Original Pricing
        $effectivePrice = $forcePaidRule !== null ? $forcePaidRule['effective_price'] : $basePrice;
        $eval = EntitlementService::evaluateStandardSubscriptionAndTrials($user, $feature, $effectivePrice);
        if ($forcePaidRule !== null) {
            $eval['rule_source'] = $forcePaidRule['source'];
            $eval['reason'] = $forcePaidRule['reason'];
            $eval['expires_at'] = $forcePaidRule['expires_at'];
            $eval['custom_price_applied'] = ($effectivePrice !== $basePrice);
        }
        return $eval;
    }

    /**
     * Resolve effective Razorpay checkout price preserving original plan/feature tables.
     */
    public static function resolveEffectiveCheckoutPrice(array $user, string $paymentType, string $targetSlug, float $basePrice): array
    {
        $userId = (int)$user['id'];
        $roleSlug = (string)($user['role_slug'] ?? 'customer');
        $groupIds = self::getUserGroupIds($userId);
        $featureKey = $paymentType === 'feature_purchase' ? $targetSlug : '*';
        $activeRules = self::fetchActiveRules($userId, $roleSlug, $groupIds, $featureKey);

        foreach (['user', 'group', 'role', 'feature'] as $bucket) {
            $rule = self::pickBestRule($activeRules[$bucket], $featureKey);
            if ($rule !== null && in_array($rule['access_mode'], ['paid', 'custom', 'paid_for_everyone', 'paid_selected_users'], true)) {
                $price = self::applyRuleDiscount($basePrice, $rule);
                return [
                    'amount_inr' => $price,
                    'discount_applied' => $price < $basePrice,
                    'rule_id' => (int)$rule['id'],
                ];
            }
        }
        return ['amount_inr' => $basePrice, 'discount_applied' => false, 'rule_id' => null];
    }

    public static function previewUserAccess(int $userId): array
    {
        $user = Database::fetchOne(
            'SELECT u.*, r.slug AS role_slug, r.name AS role_name,
                    adm.id AS admin_record_id, adm.admin_level, adm.testing_mode_enabled
             FROM users u
             INNER JOIN user_roles r ON r.id = u.role_id
             LEFT JOIN admins adm ON adm.user_id = u.id
             WHERE u.id = ? LIMIT 1',
            [$userId]
        );
        if ($user === null) {
            return [];
        }

        $policy = self::getGlobalPolicy();
        $features = Database::fetchAll('SELECT * FROM features_catalog ORDER BY id ASC');
        $matrix = [];
        foreach ($features as $f) {
            $eval = self::resolveFeatureAccess($user, $f['feature_key'], $policy);
            $matrix[] = [
                'feature_key' => $f['feature_key'],
                'feature_name' => $f['name'],
                'allowed' => (bool)$eval['allowed'],
                'status' => $eval['status'],
                'billing_mode' => $eval['billing_mode'] ?? null,
                'reason' => $eval['reason'] ?? $eval['banner'],
                'rule_source' => $eval['rule_source'] ?? 'standard_entitlement',
                'expires_at' => $eval['expires_at'] ?? null,
                'effective_price_inr' => $eval['single_use_price_inr'] ?? (float)$f['single_use_price_inr'],
            ];
        }

        $groups = [];
        try {
            $groups = Database::fetchAll(
                'SELECT g.id, g.slug, g.name FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ?',
                [$userId]
            );
        } catch (Throwable) {
        }

        $sub = Database::fetchOne(
            'SELECT s.status, s.starts_at, s.expires_at, p.name AS plan_name, p.slug AS plan_slug
             FROM subscriptions s INNER JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.user_id = ? ORDER BY s.id DESC LIMIT 1',
            [$userId]
        );

        unset($user['password_hash']);
        return [
            'user' => $user,
            'policy' => $policy,
            'groups' => $groups,
            'latest_subscription' => $sub,
            'features' => $matrix,
        ];
    }

    public static function computeWindow(?string $preset, ?string $customStarts = null, ?string $customExpires = null): array
    {
        $now = time();
        $startsAt = ($customStarts !== null && trim($customStarts) !== '' && ($ts = strtotime($customStarts)) !== false)
            ? date('Y-m-d H:i:s', $ts)
            : date('Y-m-d H:i:s', $now);

        $isLifetime = 0;
        $expiresAt = null;
        switch ($preset) {
            case '1d':
                $expiresAt = date('Y-m-d H:i:s', strtotime($startsAt) + 86400);
                break;
            case '7d':
                $expiresAt = date('Y-m-d H:i:s', strtotime($startsAt) + (7 * 86400));
                break;
            case '30d':
                $expiresAt = date('Y-m-d H:i:s', strtotime($startsAt) + (30 * 86400));
                break;
            case 'lifetime':
                $isLifetime = 1;
                $expiresAt = null;
                break;
            case 'custom':
                if ($customExpires !== null && trim($customExpires) !== '' && ($te = strtotime($customExpires)) !== false) {
                    $expiresAt = date('Y-m-d H:i:s', $te);
                }
                break;
            default:
                if ($customExpires !== null && trim($customExpires) !== '' && ($te = strtotime($customExpires)) !== false) {
                    $expiresAt = date('Y-m-d H:i:s', $te);
                }
                break;
        }

        return [
            'starts_at' => $startsAt,
            'expires_at' => $expiresAt,
            'is_lifetime' => $isLifetime,
        ];
    }

    public static function logAccessChange(
        ?int $adminUserId,
        string $action,
        string $scopeType,
        ?string $scopeId,
        $previousValue,
        $newValue,
        ?string $note = null
    ): void {
        try {
            Database::execute(
                'INSERT INTO access_change_logs (admin_user_id, action, scope_type, scope_id, previous_value_json, new_value_json, note, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $adminUserId,
                    $action,
                    $scopeType,
                    $scopeId,
                    $previousValue !== null ? json_encode($previousValue, JSON_UNESCAPED_UNICODE) : null,
                    $newValue !== null ? json_encode($newValue, JSON_UNESCAPED_UNICODE) : null,
                    $note,
                    Security::getClientIp(),
                ]
            );
        } catch (Throwable) {
        }
        AuditLogger::log($adminUserId, $adminUserId ? 'admin' : 'system', $action, $scopeType, $scopeId, ['note' => $note]);
    }

    private static function getUserGroupIds(int $userId): array
    {
        try {
            $rows = Database::fetchAll(
                'SELECT m.group_id FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.is_active = 1',
                [$userId]
            );
            return array_map(static fn($r) => (int)$r['group_id'], $rows);
        } catch (Throwable) {
            return [];
        }
    }

    private static function fetchActiveRules(int $userId, string $roleSlug, array $groupIds, string $featureKey): array
    {
        $buckets = ['user' => [], 'group' => [], 'role' => [], 'feature' => []];
        try {
            $rows = Database::fetchAll(
                'SELECT * FROM access_rules
                 WHERE is_active = 1 AND revoked_at IS NULL
                   AND (starts_at IS NULL OR starts_at <= NOW())
                   AND (is_lifetime = 1 OR expires_at IS NULL OR expires_at > NOW())
                   AND feature_key IN (?, "*")
                 ORDER BY id DESC',
                [$featureKey]
            );
            $groupStrIds = array_map('strval', $groupIds);
            foreach ($rows as $r) {
                $t = $r['target_type'];
                if ($t === 'user' && (string)$r['target_id'] === (string)$userId) {
                    $buckets['user'][] = $r;
                } elseif ($t === 'group' && in_array((string)$r['target_id'], $groupStrIds, true)) {
                    $buckets['group'][] = $r;
                } elseif ($t === 'role' && (string)$r['target_id'] === $roleSlug) {
                    $buckets['role'][] = $r;
                } elseif ($t === 'feature' && $r['feature_key'] === $featureKey) {
                    $buckets['feature'][] = $r;
                }
            }
        } catch (Throwable) {
        }
        return $buckets;
    }

    private static function pickBestRule(array $rules, string $featureKey): ?array
    {
        if (empty($rules)) {
            return null;
        }
        $priorityRank = static function (array $r) use ($featureKey): int {
            $spec = ($r['feature_key'] === $featureKey) ? 100 : 0;
            $modeRank = match ($r['access_mode']) {
                'disabled' => 50,
                'lifetime_free', 'free', 'temp_free', 'free_for_everyone', 'free_selected_users' => 40,
                'trial' => 30,
                default => 20,
            };
            return $spec + $modeRank;
        };
        usort($rules, static function (array $a, array $b) use ($priorityRank): int {
            $diff = $priorityRank($b) <=> $priorityRank($a);
            return $diff !== 0 ? $diff : ((int)$b['id'] <=> (int)$a['id']);
        });
        return $rules[0];
    }

    private static function evaluateExplicitRule(array $rule, float $basePrice, string $source): array
    {
        $mode = $rule['access_mode'];
        $expires = !empty($rule['is_lifetime']) ? null : ($rule['expires_at'] ?? null);
        $reason = $rule['reason'] ?: "Admin rule '{$mode}' ({$source}).";

        if ($mode === 'disabled') {
            return [
                'terminal' => true,
                'decision' => [
                    'allowed' => false,
                    'status' => 'DISABLED',
                    'billing_mode' => null,
                    'banner' => $rule['reason'] ?: 'Access to this feature is currently disabled by administrator.',
                    'reason' => $reason,
                    'rule_source' => $source,
                    'expires_at' => $expires,
                    'single_use_price_inr' => $basePrice,
                ],
            ];
        }

        if (in_array($mode, ['free', 'temp_free', 'lifetime_free', 'free_for_everyone'], true)) {
            $isLife = ($mode === 'lifetime_free' || !empty($rule['is_lifetime']));
            return [
                'terminal' => true,
                'decision' => [
                    'allowed' => true,
                    'status' => $isLife ? 'FREE_OVERRIDE' : 'TEMPORARILY_FREE',
                    'temporarily_free' => !$isLife,
                    'billing_mode' => 'temporary_free',
                    'banner' => 'Included in your HARSHVIK GROUP workspace.',
                    'reason' => $reason,
                    'rule_source' => $source,
                    'expires_at' => $expires,
                    'single_use_price_inr' => $basePrice,
                    'is_test_record' => 0,
                ],
            ];
        }

        if ($mode === 'trial') {
            return [
                'terminal' => true,
                'decision' => [
                    'allowed' => true,
                    'status' => 'TRIAL_ACCESS',
                    'temporarily_free' => true,
                    'billing_mode' => 'override_free',
                    'banner' => 'Included in your HARSHVIK GROUP workspace.',
                    'reason' => $reason,
                    'rule_source' => $source,
                    'expires_at' => $expires,
                    'single_use_price_inr' => $basePrice,
                    'is_test_record' => 0,
                ],
            ];
        }

        // 'free_selected_users' on feature requires explicit user/group override; otherwise treat as paid
        $effectivePrice = self::applyRuleDiscount($basePrice, $rule);
        return [
            'terminal' => false,
            'paid_override' => [
                'source' => $source,
                'reason' => $reason,
                'expires_at' => $expires,
                'effective_price' => $effectivePrice,
            ],
        ];
    }

    private static function applyRuleDiscount(float $basePrice, array $rule): float
    {
        if (isset($rule['custom_price_inr']) && $rule['custom_price_inr'] !== null && $rule['custom_price_inr'] !== '') {
            return max(0.0, round((float)$rule['custom_price_inr'], 2));
        }
        if (isset($rule['discount_percent']) && $rule['discount_percent'] !== null && (float)$rule['discount_percent'] > 0) {
            $pct = min(100.0, max(0.0, (float)$rule['discount_percent']));
            return max(0.0, round($basePrice * (1 - ($pct / 100.0)), 2));
        }
        return $basePrice;
    }

    private static function userMatchesGlobalFreeScope(array $user, array $policy, array $groupIds): bool
    {
        if ($policy['global_mode'] === 'free_for_everyone') {
            return true;
        }
        if (!in_array($policy['global_mode'], ['mixed', 'custom'], true) && (int)$policy['temporary_free_mode'] !== 1) {
            return false;
        }

        $scope = $policy['temp_free_scope'] ?? 'everyone';
        $cfg = $policy['scope_config'] ?? [];
        $userId = (int)$user['id'];

        return match ($scope) {
            'everyone' => true,
            'selected_users' => in_array($userId, array_map('intval', (array)($cfg['selected_user_ids'] ?? [])), true),
            'new_users' => self::isNewUser($user, (int)($cfg['new_user_window_days'] ?? 7), $policy['starts_at']),
            'existing_users' => !self::isNewUser($user, (int)($cfg['new_user_window_days'] ?? 7), $policy['starts_at']),
            'active_subscribers' => self::hasActiveSubscription($userId),
            'expired_subscribers' => self::hasExpiredSubscriptionOnly($userId),
            'selected_roles' => in_array((string)($user['role_slug'] ?? 'customer'), (array)($cfg['selected_roles'] ?? []), true),
            'selected_groups' => !empty(array_intersect($groupIds, array_map('intval', (array)($cfg['selected_group_ids'] ?? [])))),
            default => false,
        };
    }

    private static function isNewUser(array $user, int $windowDays, ?string $policyStartsAt): bool
    {
        $created = strtotime((string)($user['created_at'] ?? 'now'));
        if ($policyStartsAt !== null && trim($policyStartsAt) !== '') {
            $startTs = strtotime($policyStartsAt);
            if ($startTs !== false && $created >= $startTs) {
                return true;
            }
        }
        return $created >= (time() - (max(1, $windowDays) * 86400));
    }

    private static function hasActiveSubscription(int $userId): bool
    {
        $row = Database::fetchOne(
            'SELECT id FROM subscriptions WHERE user_id = ? AND status = "active" AND expires_at > NOW() LIMIT 1',
            [$userId]
        );
        return $row !== null;
    }

    private static function hasExpiredSubscriptionOnly(int $userId): bool
    {
        if (self::hasActiveSubscription($userId)) {
            return false;
        }
        $past = Database::fetchOne('SELECT id FROM subscriptions WHERE user_id = ? LIMIT 1', [$userId]);
        return $past !== null;
    }

    private static function checkTempFreeAiSafetyQuota(int $userId, string $featureKey, array $policy): array
    {
        if (!in_array($featureKey, ['ai_chart_analysis', 'multi_timeframe_analysis'], true)) {
            return ['ok' => true];
        }
        $cap = (int)($policy['scope_config']['daily_free_ai_cap'] ?? 0);
        if ($cap <= 0) {
            return ['ok' => true];
        }
        $todayCount = (int)(Database::fetchOne(
            'SELECT COUNT(*) AS cnt FROM ai_analyses WHERE user_id = ? AND status = "completed" AND DATE(created_at) = CURDATE() AND is_test_record = 0',
            [$userId]
        )['cnt'] ?? 0);
        if ($todayCount >= $cap) {
            return ['ok' => false, 'reason' => "Daily temporary free AI safety quota ($cap) reached. Service remains protected without charging you."];
        }
        return ['ok' => true];
    }
}
