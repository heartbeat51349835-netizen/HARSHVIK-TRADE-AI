<?php
/**
 * HARSHVIK GROUP - Feature Entitlement & Paid/Free Access Engine
 *
 * Delegates global modes, Temporary Free Mode, user/group/role/feature overrides,
 * and priority checks to AccessControlService while preserving all existing
 * subscription plans, single-use credits, and First-Time Free rules.
 */

declare(strict_types=1);

class EntitlementService
{
    public static function evaluateFeatureAccess(array $user, string $featureKey): array
    {
        return AccessControlService::resolveFeatureAccess($user, $featureKey);
    }

    /**
     * Evaluate preserved subscription, feature credit, and First-Time Free eligibility.
     */
    public static function evaluateStandardSubscriptionAndTrials(array $user, array $feature, float $priceInr): array
    {
        $userId = (int)$user['id'];
        $featureKey = (string)$feature['feature_key'];

        // 1. Active subscription check
        $activeSub = Database::fetchOne(
            'SELECT s.*, p.slug AS plan_slug, p.name AS plan_name, p.monthly_analysis_limit, p.daily_analysis_limit,
                    p.allows_advanced_smc, p.allows_mtf, p.allows_annotations, p.allows_assistant, p.allows_journal, p.allows_scanner
             FROM subscriptions s
             INNER JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.user_id = ? AND s.status = "active" AND s.expires_at > NOW()
             ORDER BY s.expires_at DESC LIMIT 1',
            [$userId]
        );

        if ($activeSub !== null && self::planCoversFeature($activeSub, $featureKey)) {
            $usageOk = self::checkPlanUsageQuota($user, $activeSub, $featureKey);
            if ($usageOk['ok']) {
                return [
                    'allowed' => true,
                    'status' => 'SUBSCRIBED',
                    'billing_mode' => 'subscription',
                    'plan_name' => $activeSub['plan_name'],
                    'remaining_today' => $usageOk['remaining_today'],
                    'remaining_month' => $usageOk['remaining_month'],
                    'banner' => sprintf('Included in your active %s.', $activeSub['plan_name']),
                    'reason' => "Active subscription plan '{$activeSub['plan_name']}'.",
                    'rule_source' => 'subscription',
                    'expires_at' => $activeSub['expires_at'],
                    'single_use_price_inr' => $priceInr,
                    'is_test_record' => 0,
                ];
            }
            return [
                'allowed' => false,
                'status' => 'QUOTA_EXCEEDED',
                'billing_mode' => null,
                'banner' => $usageOk['reason'],
                'reason' => $usageOk['reason'],
                'rule_source' => 'subscription_quota',
                'expires_at' => $activeSub['expires_at'],
                'single_use_price_inr' => $priceInr,
            ];
        }

        // 2. Individual purchased feature credit / time pass check
        $credit = Database::fetchOne(
            'SELECT * FROM feature_entitlements
             WHERE user_id = ? AND feature_key = ?
               AND (credits_remaining > 0 OR (entitlement_type = "time_pass" AND expires_at > NOW()))
             ORDER BY id ASC LIMIT 1',
            [$userId, $featureKey]
        );

        if ($credit !== null) {
            return [
                'allowed' => true,
                'status' => 'PAID',
                'billing_mode' => 'feature_credit',
                'entitlement_id' => (int)$credit['id'],
                'credits_remaining' => (int)$credit['credits_remaining'],
                'banner' => sprintf('Paid Feature Credit available (%d remaining).', (int)$credit['credits_remaining']),
                'reason' => 'Purchased single-use credit or time pass available.',
                'rule_source' => 'feature_credit',
                'expires_at' => $credit['expires_at'],
                'single_use_price_inr' => $priceInr,
                'is_test_record' => 0,
            ];
        }

        // 3. First-Time Free eligibility
        $globalTrialEnabled = Database::fetchOne(
            'SELECT setting_value FROM website_settings WHERE setting_key = "first_use_free_global"'
        );
        $trialGloballyOn = ($globalTrialEnabled['setting_value'] ?? '1') === '1';

        if ($trialGloballyOn && (int)$feature['first_use_free'] === 1) {
            $usedTrial = Database::fetchOne(
                'SELECT id FROM free_trial_records WHERE user_id = ? AND feature_key = ? LIMIT 1',
                [$userId, $featureKey]
            );

            $fingerprintUsed = null;
            if (!empty($user['device_fingerprint_hash'])) {
                $fingerprintUsed = Database::fetchOne(
                    'SELECT id FROM free_trial_records WHERE device_fingerprint_hash = ? AND feature_key = ? AND user_id != ? LIMIT 1',
                    [$user['device_fingerprint_hash'], $featureKey, $userId]
                );
            }

            if ($usedTrial === null && $fingerprintUsed === null) {
                return [
                    'allowed' => true,
                    'status' => 'FREE',
                    'billing_mode' => 'first_use_free',
                    'banner' => 'Included in your HARSHVIK GROUP workspace.',
                    'reason' => 'Eligible for First-Time Free trial.',
                    'rule_source' => 'first_use_free',
                    'expires_at' => null,
                    'single_use_price_inr' => $priceInr,
                    'is_test_record' => 0,
                ];
            }
        }

        // 4. Trial already consumed and no paid plan/credit
        return [
            'allowed' => false,
            'status' => 'USED',
            'billing_mode' => null,
            'banner' => 'Active plan or module access required to continue.',
            'reason' => 'Free trial consumed and no active paid plan or feature credit.',
            'rule_source' => 'paid_gate',
            'expires_at' => null,
            'single_use_price_inr' => $priceInr,
            'feature_name' => $feature['name'],
        ];
    }

    /**
     * Map runtime billing_mode safely onto ai_analyses.billing_mode ENUM without altering schema.
     */
    public static function mapAnalysisBillingMode(string $runtimeMode): string
    {
        return match ($runtimeMode) {
            'admin_free', 'first_use_free', 'subscription', 'feature_credit', 'admin_test' => $runtimeMode,
            'temporary_free', 'override_free', 'passive_included' => 'admin_free',
            default => 'first_use_free',
        };
    }

    /**
     * Record successful feature usage ONLY AFTER the operation succeeds.
     * Temporary Free Mode & Admin Overrides NEVER deduct purchased credits or consume free trials.
     */
    public static function consumeAfterSuccess(array $user, array $evaluation, string $featureKey, ?int $entityId = null): void
    {
        if (Auth::isAdmin($user)) {
            return;
        }

        $userId = (int)$user['id'];
        $mode = $evaluation['billing_mode'] ?? '';

        // Preserve paid credits and free trials during Temporary Free Mode / Overrides
        if (in_array($mode, ['temporary_free', 'override_free', 'admin_free', 'passive_included'], true)) {
            return;
        }

        if ($mode === 'first_use_free') {
            Database::execute(
                'INSERT IGNORE INTO free_trial_records (user_id, feature_key, consumed_at, reference_entity_id, ip_address, device_fingerprint_hash)
                 VALUES (?, ?, NOW(), ?, ?, ?)',
                [
                    $userId,
                    $featureKey,
                    $entityId,
                    Security::getClientIp(),
                    $user['device_fingerprint_hash'] ?? null,
                ]
            );
            AuditLogger::log($userId, $user['role_slug'], 'first_use_free_consumed', $featureKey, (string)$entityId);
        } elseif ($mode === 'feature_credit' && !empty($evaluation['entitlement_id'])) {
            Database::execute(
                'UPDATE feature_entitlements SET credits_remaining = GREATEST(0, credits_remaining - 1)
                 WHERE id = ? AND user_id = ? AND entitlement_type = "single_credit"',
                [(int)$evaluation['entitlement_id'], $userId]
            );
        }
    }

    public static function getAllFeatureStatuses(array $user): array
    {
        if (class_exists('SchemaHelper')) {
            SchemaHelper::ensureFeaturesCatalog();
        }
        $policy = AccessControlService::getGlobalPolicy();
        $features = Database::fetchAll('SELECT * FROM features_catalog ORDER BY id ASC');
        $result = [];
        foreach ($features as $f) {
            $eval = AccessControlService::resolveFeatureAccess($user, $f['feature_key'], $policy);
            $result[] = [
                'feature_key' => $f['feature_key'],
                'name' => $f['name'],
                'description' => $f['description'],
                'single_use_price_inr' => (float)$f['single_use_price_inr'],
                'promo_price_inr' => $f['promo_price_inr'] !== null ? (float)$f['promo_price_inr'] : null,
                'effective_price_inr' => (float)($eval['single_use_price_inr'] ?? $f['single_use_price_inr']),
                'status' => $eval['status'],
                'allowed' => $eval['allowed'],
                'temporarily_free' => !empty($eval['temporarily_free']),
                'banner' => $eval['banner'],
                'reason' => $eval['reason'] ?? $eval['banner'],
                'rule_source' => $eval['rule_source'] ?? 'standard_entitlement',
                'expires_at' => $eval['expires_at'] ?? null,
            ];
        }
        return $result;
    }

    private static function planCoversFeature(array $sub, string $featureKey): bool
    {
        return match ($featureKey) {
            'ai_chart_analysis', 'risk_calculator', 'analysis_history', 'technical_indicators', 'trading_education', 'user_dashboard' => true,
            'chart_annotation' => (int)$sub['allows_annotations'] === 1,
            'multi_timeframe_analysis' => (int)$sub['allows_mtf'] === 1,
            'ai_trading_assistant' => (int)$sub['allows_assistant'] === 1,
            'trading_journal' => (int)$sub['allows_journal'] === 1,
            'market_scanner', 'watchlist_alerts', 'market_intelligence', 'trading_signals' => (int)$sub['allows_scanner'] === 1,
            default => false,
        };
    }

    private static function checkPlanUsageQuota(array $user, array $sub, string $featureKey): array
    {
        if (!in_array($featureKey, ['ai_chart_analysis', 'multi_timeframe_analysis'], true)) {
            return ['ok' => true, 'remaining_today' => null, 'remaining_month' => null];
        }

        $userId = (int)$user['id'];
        $dailyLimit = (int)($user['daily_analysis_limit_override'] ?: $sub['daily_analysis_limit']);
        $monthlyLimit = (int)($user['monthly_analysis_limit_override'] ?: $sub['monthly_analysis_limit']);

        $todayCount = (int)(Database::fetchOne(
            'SELECT COUNT(*) AS cnt FROM ai_analyses WHERE user_id = ? AND status = "completed" AND DATE(created_at) = CURDATE() AND is_test_record = 0',
            [$userId]
        )['cnt'] ?? 0);

        if ($todayCount >= $dailyLimit) {
            return ['ok' => false, 'reason' => "Daily analysis limit ($dailyLimit) reached for your plan."];
        }

        $monthCount = (int)(Database::fetchOne(
            'SELECT COUNT(*) AS cnt FROM ai_analyses WHERE user_id = ? AND status = "completed" AND YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE()) AND is_test_record = 0',
            [$userId]
        )['cnt'] ?? 0);

        if ($monthCount >= $monthlyLimit) {
            return ['ok' => false, 'reason' => "Monthly analysis limit ($monthlyLimit) reached for your plan."];
        }

        return [
            'ok' => true,
            'remaining_today' => max(0, $dailyLimit - $todayCount),
            'remaining_month' => max(0, $monthlyLimit - $monthCount),
        ];
    }
}
