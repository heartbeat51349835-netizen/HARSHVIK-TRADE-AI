<?php
/**
 * HARSHVIK AI - Billing, Subscriptions, Feature Purchases & Razorpay Webhook Routes
 */

declare(strict_types=1);

function handle_billing_routes(string $method, string $route): bool
{
    // Public plans & feature pricing catalog
    if ($route === 'billing/catalog' && $method === 'GET') {
        $plans = Database::fetchAll('SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY sort_order ASC');
        foreach ($plans as &$p) {
            $p['price_inr'] = (float)$p['price_inr'];
            $p['features'] = json_decode((string)$p['features_json'], true) ?: [];
            unset($p['features_json']);
        }
        $features = Database::fetchAll('SELECT feature_key, name, description, first_use_free, single_use_price_inr, promo_price_inr, is_enabled FROM features_catalog WHERE is_enabled = 1 ORDER BY id ASC');
        $policy = AccessControlService::getGlobalPolicy();
        Response::success([
            'plans' => $plans,
            'features' => $features,
            'access_policy' => [
                'global_mode' => $policy['global_mode'],
                'temporary_free_mode' => $policy['temporary_free_mode'],
                'temp_free_scope' => $policy['temp_free_scope'],
                'is_free_window_active' => $policy['is_free_window_active'],
                'expires_at' => $policy['expires_at'],
                'maintenance_message' => $policy['maintenance_message'],
            ],
        ]);
    }

    // Customer feature entitlement status check
    if ($route === 'billing/entitlements' && $method === 'GET') {
        $user = Auth::requireUser();
        Response::success([
            'features' => EntitlementService::getAllFeatureStatuses($user),
            'is_admin' => Auth::isAdmin($user),
        ]);
    }

    // Create Razorpay order (Subscription or Single Feature Credit)
    if ($route === 'billing/create-order' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);

        if (Auth::isAdmin($user)) {
            Response::error('Administrators have unlimited free access and cannot be billed.', 400, 'ADMIN_FREE_ACCESS');
        }

        $maint = AccessControlService::getMaintenanceState($user);
        if ($maint['blocked']) {
            Response::error($maint['message'], 503, 'MAINTENANCE_MODE');
        }

        $body = Security::readJsonBody();
        $paymentType = $body['payment_type'] ?? '';
        $targetSlug = Security::sanitizeText($body['target_slug'] ?? '', 64);

        if ($paymentType === 'subscription') {
            $plan = Database::fetchOne('SELECT * FROM subscription_plans WHERE slug = ? AND is_active = 1 LIMIT 1', [$targetSlug]);
            if ($plan === null || (float)$plan['price_inr'] <= 0) {
                Response::error('Invalid paid subscription plan selected.', 422, 'INVALID_PLAN');
            }
            $baseAmount = (float)$plan['price_inr'];
        } elseif ($paymentType === 'feature_purchase') {
            $feature = Database::fetchOne('SELECT * FROM features_catalog WHERE feature_key = ? AND is_enabled = 1 LIMIT 1', [$targetSlug]);
            if ($feature === null) {
                Response::error('Invalid feature selected.', 422, 'INVALID_FEATURE');
            }
            $baseAmount = (float)($feature['promo_price_inr'] ?? $feature['single_use_price_inr']);
        } else {
            Response::error('Invalid payment_type.', 422, 'INVALID_PAYMENT_TYPE');
        }

        $priced = AccessControlService::resolveEffectiveCheckoutPrice($user, $paymentType, $targetSlug, $baseAmount);
        $amountInr = $priced['amount_inr'];
        if ($amountInr <= 0) {
            Response::error('This item is currently free or ₹0 and does not require checkout.', 400, 'NO_PAYMENT_REQUIRED');
        }

        $receipt = 'HV_' . $user['id'] . '_' . time();
        $order = RazorpayService::createOrder($amountInr, $receipt, [
            'user_id' => (string)$user['id'],
            'payment_type' => $paymentType,
            'target_slug' => $targetSlug,
        ]);

        Database::insert(
            'INSERT INTO payments (user_id, payment_type, target_slug, amount_inr, currency, gateway, gateway_order_id, status)
             VALUES (?, ?, ?, ?, "INR", "razorpay", ?, "created")',
            [(int)$user['id'], $paymentType, $targetSlug, $amountInr, $order['order_id']]
        );

        Response::success($order, 'Payment order created.');
    }

    // Server-side payment verification (never trust frontend alone)
    if ($route === 'billing/verify-payment' && $method === 'POST') {
        $user = Auth::requireUser();
        Auth::verifyCsrf($user);

        $body = Security::readJsonBody();
        $orderId = Security::sanitizeText($body['razorpay_order_id'] ?? '', 128);
        $paymentId = Security::sanitizeText($body['razorpay_payment_id'] ?? '', 128);
        $signature = Security::sanitizeText($body['razorpay_signature'] ?? '', 255);

        $payment = Database::fetchOne(
            'SELECT * FROM payments WHERE gateway_order_id = ? AND user_id = ? LIMIT 1',
            [$orderId, (int)$user['id']]
        );
        if ($payment === null) {
            Response::error('Payment order not found.', 404, 'ORDER_NOT_FOUND');
        }
        if ($payment['status'] === 'verified') {
            Response::success(['already_verified' => true], 'Payment already verified.');
        }

        if (!RazorpayService::verifySignature($orderId, $paymentId, $signature)) {
            Database::execute('UPDATE payments SET status = "failed" WHERE id = ?', [$payment['id']]);
            AuditLogger::log((int)$user['id'], $user['role_slug'], 'payment_signature_failed', 'payment', (string)$payment['id']);
            Response::error('Payment signature verification failed.', 400, 'SIGNATURE_INVALID');
        }

        grant_verified_payment_benefits($payment, $paymentId, $signature, false);
        Response::success(['verified' => true], 'Payment verified and access unlocked.');
    }

    // Razorpay Server-to-Server Webhook
    if ($route === 'billing/webhook/razorpay' && $method === 'POST') {
        $rawBody = file_get_contents('php://input') ?: '';
        $sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';

        if (!RazorpayService::verifyWebhookSignature($rawBody, $sig)) {
            Response::error('Invalid webhook signature.', 401, 'WEBHOOK_SIGNATURE_INVALID');
        }

        $event = json_decode($rawBody, true);
        $eventName = $event['event'] ?? '';
        if ($eventName === 'payment.captured') {
            $entity = $event['payload']['payment']['entity'] ?? [];
            $orderId = $entity['order_id'] ?? '';
            $paymentId = $entity['id'] ?? '';
            if ($orderId !== '') {
                $payment = Database::fetchOne('SELECT * FROM payments WHERE gateway_order_id = ? LIMIT 1', [$orderId]);
                if ($payment !== null && $payment['status'] !== 'verified') {
                    grant_verified_payment_benefits($payment, $paymentId, $sig, true, $rawBody);
                }
            }
        } elseif ($eventName === 'payment.failed') {
            $entity = $event['payload']['payment']['entity'] ?? [];
            $orderId = $entity['order_id'] ?? '';
            if ($orderId !== '') {
                Database::execute('UPDATE payments SET status = "failed", raw_payload_json = ? WHERE gateway_order_id = ?', [$rawBody, $orderId]);
            }
        }
        Response::success(['received' => true]);
    }

    // Payment & Subscription History
    if ($route === 'billing/history' && $method === 'GET') {
        $user = Auth::requireUser();
        $payments = Database::fetchAll(
            'SELECT id, payment_type, target_slug, amount_inr, currency, gateway_order_id, gateway_payment_id, status, created_at
             FROM payments WHERE user_id = ? ORDER BY id DESC LIMIT 50',
            [(int)$user['id']]
        );
        $subs = Database::fetchAll(
            'SELECT s.*, p.name AS plan_name, p.slug AS plan_slug
             FROM subscriptions s INNER JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.user_id = ? ORDER BY s.id DESC LIMIT 20',
            [(int)$user['id']]
        );
        Response::success(['payments' => $payments, 'subscriptions' => $subs]);
    }

    return false;
}

function grant_verified_payment_benefits(array $payment, string $paymentId, string $signature, bool $fromWebhook, ?string $rawJson = null): void
{
    $pdo = Database::getConnection();
    $pdo->beginTransaction();
    try {
        Database::execute(
            'UPDATE payments SET status = "verified", gateway_payment_id = ?, gateway_signature = ?, webhook_verified = ?, raw_payload_json = COALESCE(?, raw_payload_json)
             WHERE id = ?',
            [$paymentId, $signature, $fromWebhook ? 1 : 0, $rawJson, $payment['id']]
        );

        $userId = (int)$payment['user_id'];
        if ($payment['payment_type'] === 'subscription') {
            $plan = Database::fetchOne('SELECT * FROM subscription_plans WHERE slug = ? LIMIT 1', [$payment['target_slug']]);
            if ($plan !== null) {
                Database::execute('UPDATE subscriptions SET status = "expired" WHERE user_id = ? AND status = "active"', [$userId]);
                $days = max(1, (int)$plan['billing_cycle_days']);
                Database::insert(
                    'INSERT INTO subscriptions (user_id, plan_id, status, gateway, gateway_subscription_id, starts_at, expires_at)
                     VALUES (?, ?, "active", "razorpay", ?, NOW(), DATE_ADD(NOW(), INTERVAL ? DAY))',
                    [$userId, (int)$plan['id'], $paymentId, $days]
                );
            }
        } elseif ($payment['payment_type'] === 'feature_purchase') {
            Database::insert(
                'INSERT INTO feature_entitlements (user_id, feature_key, entitlement_type, credits_remaining, source_payment_id)
                 VALUES (?, ?, "single_credit", 1, ?)',
                [$userId, $payment['target_slug'], (int)$payment['id']]
            );
        }

        Database::insert(
            'INSERT INTO notifications (user_id, category, title, message) VALUES (?, "billing", ?, ?)',
            [$userId, 'Payment Verified', "Your payment of INR {$payment['amount_inr']} for {$payment['target_slug']} has been verified."]
        );

        AuditLogger::log($userId, 'customer', 'payment_verified', 'payment', (string)$payment['id'], ['type' => $payment['payment_type'], 'target' => $payment['target_slug']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
