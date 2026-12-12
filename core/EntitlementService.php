<?php
/**
 * HARSHVIK AI - First-Time Free Usage & Paid Feature Entitlement Engine
 *
 * Business Rules enforced strictly on server:
 * 1. Admins & Super Admins ALWAYS have unlimited free access (never charged).
 * 2. Every customer receives ONE successful free use per eligible feature.
 * 3. Failed requests NEVER consume the free trial.
 * 4. Anti-abuse check prevents duplicate free trials across same device fingerprint.
 * 5. After first successful use, checks active Subscription Plan OR individual Feature Credits.
 */

declare(strict_types=1);

class EntitlementService
{
    public static function evaluateFeatureAccess(array $user, string $featureKey): array
    {
        $userId = (int)$user['id'];

        // 1. Admin unlimited free access
        if (Auth::isAdmin($user)) {
            $testingMode = !empty($user['testing_mode_enabled']);
            return [
                'allowed' => true,
                'status' => 'ADMIN_UNLIMITED',
                'billing_mode' => $testingMode ? 'admin_test' : 'admin_free',
                'banner' => $testingMode
                    ? 'Admin Testing Mode Active — Unlimited Free Access (Test records isolated).'
                    : 'Administrator Account — Unlimited Free Access.',
                'is_test_record' => $testingMode ? 1 : 0,
            ];
        }

        // 2. Check feature catalog configuration
        $feature = Database::fetchOne(
            'SELECT * FROM features_catalog WHERE feature_key = ? LIMIT 1',
            [$featureKey]
        );

        if ($feature === null || !(int)$feature['is_enabled']) {
            return [
                'allowed' => false,
                'status' => 'LOCKED',
                'billing_mode' => null,
                'banner' => 'This feature is currently disabled by the platform administrator.',
                'single_use_price_inr' => 0,
            ];
        }

        $priceInr = (float)($feature['promo_price_inr'] ?? $feature['single_use_price_inr']);

        // 3. Check active subscription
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
                    'single_use_price_inr' => $priceInr,
                    'is_test_record' => 0,
                ];
            }
            return [
                'allowed' => false,
                'status' => 'QUOTA_EXCEEDED',
                'billing_mode' => null,
                'banner' => $usageOk['reason'],
                'single_use_price_inr' => $priceInr,
            ];
        }

        // 4. Check individual purchased feature credit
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
                'single_use_price_inr' => $priceInr,
                'is_test_record' => 0,
            ];
        }

        // 5. Check First-Time Free eligibility (must not have been consumed by this user or device fingerprint)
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
                    'banner' => 'Your first use of this feature is FREE.',
                    'single_use_price_inr' => $priceInr,
                    'is_test_record' => 0,
                ];
            }
        }

        // 6. Trial already consumed and no paid plan/credit
        return [
            'allowed' => false,
            'status' => 'USED',
            'billing_mode' => null,
            'banner' => 'You have used your free trial for this feature. Upgrade to continue.',
            'single_use_price_inr' => $priceInr,
            'feature_name' => $feature['name'],
        ];
    }

    /**
     * Record successful feature usage ONLY AFTER the operation succeeds.
     * Failed requests do not reach this method.
     */
    public static function consumeAfterSuccess(array $user, array $evaluation, string $featureKey, ?int $entityId = null): void
    {
        if (Auth::isAdmin($user)) {
            return; // Admins are never charged or restricted
        }

        $userId = (int)$user['id'];
        $mode = $evaluation['billing_mode'] ?? '';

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
        $features = Database::fetchAll('SELECT * FROM features_catalog ORDER BY id ASC');
        $result = [];
        foreach ($features as $f) {
            $eval = self::evaluateFeatureAccess($user, $f['feature_key']);
            $result[] = [
                'feature_key' => $f['feature_key'],
                'name' => $f['name'],
                'description' => $f['description'],
                'single_use_price_inr' => (float)$f['single_use_price_inr'],
                'promo_price_inr' => $f['promo_price_inr'] !== null ? (float)$f['promo_price_inr'] : null,
                'status' => $eval['status'],
                'allowed' => $eval['allowed'],
                'banner' => $eval['banner'],
            ];
        }
        return $result;
    }

    private static function planCoversFeature(array $sub, string $featureKey): bool
    {
        return match ($featureKey) {
            'ai_chart_analysis', 'risk_calculator' => true,
            'chart_annotation' => (int)$sub['allows_annotations'] === 1,
            'multi_timeframe_analysis' => (int)$sub['allows_mtf'] === 1,
            'ai_trading_assistant' => (int)$sub['allows_assistant'] === 1,
            'trading_journal' => (int)$sub['allows_journal'] === 1,
            'market_scanner', 'watchlist_alerts' => (int)$sub['allows_scanner'] === 1,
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
