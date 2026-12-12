<?php
/**
 * HARSHVIK AI - SMS OTP Verification Service
 * Supports MSG91, Twilio, Fast2SMS. Never silently fakes live SMS delivery.
 */

declare(strict_types=1);

class SmsOtpService
{
    public static function sendOtp(string $phoneE164, string $purpose): array
    {
        $config = require dirname(__DIR__) . '/config/config.php';
        $sms = $config['sms'];
        $ip = Security::getClientIp();

        // Rate limiting per IP & per phone
        Security::enforceRateLimit('otp_ip_' . $ip, 12, 600);
        Security::enforceRateLimit('otp_phone_' . $phoneE164, 5, 600);

        // Enforce resend cooldown
        $recent = Database::fetchOne(
            'SELECT id, created_at, resend_count FROM otp_verifications
             WHERE phone_e164 = ? AND purpose = ? AND verified_at IS NULL
             ORDER BY id DESC LIMIT 1',
            [$phoneE164, $purpose]
        );
        if ($recent !== null) {
            $elapsed = time() - strtotime($recent['created_at']);
            if ($elapsed < $sms['resend_cooldown']) {
                $wait = $sms['resend_cooldown'] - $elapsed;
                Response::error("Please wait {$wait}s before requesting another OTP.", 429, 'OTP_COOLDOWN');
            }
        }

        // Check provider configuration
        if (empty($sms['provider']) || $sms['provider'] === 'none' || empty($sms['api_key'])) {
            return [
                'dispatched' => false,
                'reason' => 'SMS_PROVIDER_NOT_CONFIGURED',
                'message' => 'SMS OTP provider is not configured in .env (SMS_PROVIDER / SMS_API_KEY). Configure MSG91, Twilio, or Fast2SMS to send live OTPs.',
            ];
        }

        $otpCode = (string)random_int(100000, 999999);
        $otpHash = password_hash($otpCode, PASSWORD_BCRYPT);
        $expiresAt = date('Y-m-d H:i:s', time() + $sms['expiry_seconds']);

        $delivered = self::dispatchViaProvider($sms, $phoneE164, $otpCode);
        if (!$delivered['ok']) {
            Response::error('Failed to deliver SMS OTP: ' . $delivered['error'], 502, 'SMS_DELIVERY_FAILED');
        }

        Database::execute(
            'INSERT INTO otp_verifications (phone_e164, purpose, otp_hash, ip_address, expires_at)
             VALUES (?, ?, ?, ?, ?)',
            [$phoneE164, $purpose, $otpHash, $ip, $expiresAt]
        );

        return [
            'dispatched' => true,
            'expires_in_seconds' => $sms['expiry_seconds'],
            'masked_phone' => substr($phoneE164, 0, 4) . '****' . substr($phoneE164, -3),
        ];
    }

    public static function verifyOtp(string $phoneE164, string $purpose, string $otpCode): bool
    {
        $row = Database::fetchOne(
            'SELECT * FROM otp_verifications
             WHERE phone_e164 = ? AND purpose = ? AND verified_at IS NULL
             ORDER BY id DESC LIMIT 1',
            [$phoneE164, $purpose]
        );

        if ($row === null) {
            return false;
        }
        if (strtotime($row['expires_at']) < time()) {
            return false;
        }
        if ((int)$row['attempts'] >= (int)$row['max_attempts']) {
            Response::error('Maximum OTP attempts exceeded. Request a new OTP.', 429, 'OTP_LOCKED');
        }

        Database::execute('UPDATE otp_verifications SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);

        if (!password_verify(trim($otpCode), $row['otp_hash'])) {
            return false;
        }

        Database::execute('UPDATE otp_verifications SET verified_at = NOW() WHERE id = ?', [$row['id']]);
        return true;
    }

    private static function dispatchViaProvider(array $sms, string $phoneE164, string $otp): array
    {
        $provider = strtolower($sms['provider']);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        if ($provider === 'msg91') {
            $mobile = ltrim($phoneE164, '+');
            $payload = json_encode([
                'template_id' => $sms['template_id'],
                'recipients' => [['mobiles' => $mobile, 'var1' => $otp]],
            ]);
            curl_setopt($ch, CURLOPT_URL, 'https://control.msg91.com/api/v5/flow/');
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'authkey: ' . $sms['api_key'],
                'content-type: application/json',
            ]);
        } elseif ($provider === 'fast2sms') {
            $mobile = preg_replace('/^\+91/', '', $phoneE164);
            $payload = json_encode([
                'route' => 'otp',
                'variables_values' => $otp,
                'numbers' => $mobile,
            ]);
            curl_setopt($ch, CURLOPT_URL, 'https://www.fast2sms.com/dev/bulkV2');
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'authorization: ' . $sms['api_key'],
                'content-type: application/json',
            ]);
        } elseif ($provider === 'twilio') {
            // Expects SMS_API_KEY as "ACCOUNT_SID:AUTH_TOKEN" and SMS_SENDER_ID as Twilio From Number
            $parts = explode(':', $sms['api_key'], 2);
            if (count($parts) !== 2) {
                return ['ok' => false, 'error' => 'Invalid Twilio credentials format'];
            }
            curl_setopt($ch, CURLOPT_URL, "https://api.twilio.com/2010-04-01/Accounts/{$parts[0]}/Messages.json");
            curl_setopt($ch, CURLOPT_USERPWD, $sms['api_key']);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
                'To' => $phoneE164,
                'From' => $sms['sender_id'],
                'Body' => "Your HARSHVIK AI verification code is {$otp}. Valid for 5 minutes.",
            ]));
        } else {
            curl_close($ch);
            return ['ok' => false, 'error' => 'Unsupported SMS provider: ' . $provider];
        }

        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr !== '') {
            return ['ok' => false, 'error' => $curlErr];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return ['ok' => false, 'error' => "HTTP {$httpCode}: " . substr((string)$resp, 0, 180)];
        }
        return ['ok' => true];
    }
}
