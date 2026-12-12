<?php
/**
 * HARSHVIK AI - Razorpay Server-Side Payment & Webhook Verification Service
 */

declare(strict_types=1);

class RazorpayService
{
    public static function isConfigured(): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        return !empty($config['razorpay']['key_id']) && !empty($config['razorpay']['key_secret']);
    }

    public static function createOrder(float $amountInr, string $receiptId, array $notes = []): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $rzp = $config['razorpay'];

        if (!self::isConfigured()) {
            Response::error(
                'Razorpay payment gateway is not configured in .env (RAZORPAY_KEY_ID / RAZORPAY_KEY_SECRET).',
                503,
                'PAYMENT_GATEWAY_NOT_CONFIGURED'
            );
        }

        $amountPaise = (int)round($amountInr * 100);
        $payload = json_encode([
            'amount' => $amountPaise,
            'currency' => 'INR',
            'receipt' => $receiptId,
            'notes' => $notes,
        ]);

        $ch = curl_init('https://api.razorpay.com/v1/orders');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERPWD => $rzp['key_id'] . ':' . $rzp['key_secret'],
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $payload,
        ]);

        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '' || $httpCode < 200 || $httpCode >= 300) {
            Response::error('Failed to create Razorpay order.', 502, 'RAZORPAY_ORDER_FAILED', $err ?: $resp);
        }

        $decoded = json_decode((string)$resp, true);
        if (empty($decoded['id'])) {
            Response::error('Invalid order response from Razorpay.', 502, 'RAZORPAY_INVALID_ORDER');
        }

        return [
            'order_id' => $decoded['id'],
            'amount_paise' => $amountPaise,
            'currency' => 'INR',
            'key_id' => $rzp['key_id'],
        ];
    }

    public static function verifySignature(string $orderId, string $paymentId, string $signature): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $secret = $config['razorpay']['key_secret'];
        if ($secret === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);
        return hash_equals($expected, $signature);
    }

    public static function verifyWebhookSignature(string $rawBody, string $headerSignature): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $secret = $config['razorpay']['webhook_secret'];
        if ($secret === '' || $headerSignature === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, $headerSignature);
    }
}
