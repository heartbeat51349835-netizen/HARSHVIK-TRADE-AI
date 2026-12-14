<?php
/**
 * HARSHVIK AI - SMS OTP Verification Service
 * Primary Provider: MessageCentral VerifyNow API v3 (https://cpaas.messagecentral.com)
 * Optional Legacy Providers: MSG91, Twilio
 * Never fakes live SMS delivery and never logs passwords, tokens, or OTP values.
 */

declare(strict_types=1);

class SmsOtpService
{
    private const TOKEN_CACHE_FILE = 'mc_token.json';
    private const TOKEN_DEFAULT_TTL_SECONDS = 3600;

    public static function isConfigured(?array $sms = null): bool
    {
        if ($sms === null) {
            require_once dirname(__DIR__) . '/config/config.php';
            $config = hv_config();
            $sms = $config['sms'];
        }

        $provider = strtolower((string)($sms['provider'] ?? 'none'));
        if ($provider === 'messagecentral') {
            return !empty($sms['mc_customer_id'])
                && !empty($sms['mc_password'])
                && !empty($sms['mc_base_url']);
        }
        if (in_array($provider, ['msg91', 'twilio'], true)) {
            return !empty($sms['api_key']);
        }
        return false;
    }

    public static function sendOtp(string $phoneE164, string $purpose): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $sms = $config['sms'];
        $ip = Security::getClientIp();

        // Rate limiting per IP & per phone
        Security::enforceRateLimit('otp_ip_' . $ip, 12, 600);
        Security::enforceRateLimit('otp_phone_' . $phoneE164, 5, 600);

        // Enforce resend cooldown using DB clock so PHP/MySQL timezones never skew
        $recent = Database::fetchOne(
            'SELECT id, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS elapsed_sec, resend_count FROM otp_verifications
             WHERE phone_e164 = ? AND purpose = ? AND verified_at IS NULL
             ORDER BY id DESC LIMIT 1',
            [$phoneE164, $purpose]
        );
        if ($recent !== null) {
            $elapsed = max(0, (int)($recent['elapsed_sec'] ?? 0));
            if ($elapsed < (int)$sms['resend_cooldown']) {
                $wait = (int)$sms['resend_cooldown'] - $elapsed;
                Response::error("Please wait {$wait}s before requesting another OTP.", 429, 'OTP_COOLDOWN');
            }
        }

        // Check provider configuration
        if (!self::isConfigured($sms)) {
            return [
                'dispatched' => false,
                'reason' => 'SMS_PROVIDER_NOT_CONFIGURED',
                'message' => 'SMS OTP provider is not configured in .env. Configure MESSAGECENTRAL_CUSTOMER_ID and MESSAGECENTRAL_PASSWORD (with SMS_PROVIDER=messagecentral) to send live OTPs.',
            ];
        }

        self::ensureOtpSchema();

        $provider = strtolower((string)$sms['provider']);
        $expirySec = max(60, (int)$sms['expiry_seconds']);

        if ($provider === 'messagecentral') {
            $mcResult = self::sendViaMessageCentral($sms, $phoneE164);
            if (!$mcResult['ok']) {
                Response::error('Failed to deliver SMS OTP: ' . $mcResult['error'], 502, 'SMS_DELIVERY_FAILED');
            }

            Database::execute(
                'INSERT INTO otp_verifications (phone_e164, purpose, provider, verification_id, otp_hash, ip_address, expires_at)
                 VALUES (?, ?, "messagecentral", ?, "PROVIDER_MANAGED", ?, DATE_ADD(NOW(), INTERVAL ? SECOND))',
                [$phoneE164, $purpose, $mcResult['verification_id'], $ip, $expirySec]
            );
        } else {
            $otpCode = (string)random_int(100000, 999999);
            $otpHash = password_hash($otpCode, PASSWORD_BCRYPT);

            $delivered = self::dispatchLegacyProvider($sms, $phoneE164, $otpCode);
            if (!$delivered['ok']) {
                Response::error('Failed to deliver SMS OTP: ' . $delivered['error'], 502, 'SMS_DELIVERY_FAILED');
            }

            Database::execute(
                'INSERT INTO otp_verifications (phone_e164, purpose, provider, verification_id, otp_hash, ip_address, expires_at)
                 VALUES (?, ?, ?, NULL, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))',
                [$phoneE164, $purpose, $provider, $otpHash, $ip, $expirySec]
            );
        }

        return [
            'dispatched' => true,
            'expires_in_seconds' => $sms['expiry_seconds'],
            'masked_phone' => substr($phoneE164, 0, 4) . '****' . substr($phoneE164, -3),
        ];
    }

    public static function verifyOtp(string $phoneE164, string $purpose, string $otpCode): bool
    {
        $row = Database::fetchOne(
            'SELECT *, (expires_at < NOW()) AS is_expired FROM otp_verifications
             WHERE phone_e164 = ? AND purpose = ? AND verified_at IS NULL
             ORDER BY id DESC LIMIT 1',
            [$phoneE164, $purpose]
        );

        if ($row === null) {
            return false;
        }
        if (!empty($row['is_expired'])) {
            return false;
        }
        if ((int)$row['attempts'] >= (int)$row['max_attempts']) {
            Response::error('Maximum OTP attempts exceeded. Request a new OTP.', 429, 'OTP_LOCKED');
        }

        Database::execute('UPDATE otp_verifications SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);

        $provider = strtolower((string)($row['provider'] ?? 'local'));
        if ($provider === 'messagecentral') {
            $verificationId = trim((string)($row['verification_id'] ?? ''));
            if ($verificationId === '') {
                return false;
            }
            require_once dirname(__DIR__) . '/config/config.php';
            $config = hv_config();
            $verified = self::verifyViaMessageCentral($config['sms'], $verificationId, trim($otpCode));
            if (!$verified) {
                return false;
            }
        } else {
            if (!password_verify(trim($otpCode), $row['otp_hash'])) {
                return false;
            }
        }

        // Mark verified ONLY after provider confirmation succeeds
        Database::execute('UPDATE otp_verifications SET verified_at = NOW() WHERE id = ?', [$row['id']]);
        return true;
    }

    /**
     * Split E.164 phone number into countryCode and local mobileNumber.
     */
    public static function splitPhoneNumber(string $phoneE164): array
    {
        $digits = ltrim($phoneE164, '+');
        if (str_starts_with($digits, '91') && strlen($digits) === 12) {
            return ['country_code' => '91', 'mobile' => substr($digits, 2)];
        }
        if (str_starts_with($digits, '1') && strlen($digits) === 11) {
            return ['country_code' => '1', 'mobile' => substr($digits, 1)];
        }
        if (strlen($digits) > 10) {
            $ccLen = strlen($digits) - 10;
            return [
                'country_code' => substr($digits, 0, $ccLen),
                'mobile' => substr($digits, $ccLen),
            ];
        }
        return ['country_code' => '91', 'mobile' => $digits];
    }

    /**
     * MessageCentral VerifyNow Step 1: Generate / Cache / Auto-Refresh Auth Token
     */
    private static function getMessageCentralToken(array $sms, bool $forceRefresh = false): string
    {
        if (!$forceRefresh) {
            $cached = self::readCachedToken();
            if ($cached !== null) {
                return $cached;
            }
        }

        $phoneCountry = '91';
        $params = [
            'customerId' => (string)$sms['mc_customer_id'],
            'key' => base64_encode((string)$sms['mc_password']),
            'scope' => 'NEW',
            'country' => $phoneCountry,
        ];
        if (!empty($sms['mc_email'])) {
            $params['email'] = (string)$sms['mc_email'];
        }

        $url = $sms['mc_base_url'] . '/auth/v1/authentication/token?' . http_build_query($params);
        $resp = self::httpRequest('GET', $url, ['Accept: application/json']);

        if (!$resp['ok']) {
            error_log('[HARSHVIK OTP] MessageCentral auth token request failed: HTTP ' . $resp['http_code']);
            Response::error('Unable to authenticate with MessageCentral OTP gateway.', 502, 'OTP_AUTH_FAILED');
        }

        $decoded = $resp['json'];
        $statusCode = (int)($decoded['status'] ?? ($decoded['responseCode'] ?? 200));
        $token = $decoded['data']['authToken']
            ?? ($decoded['authToken']
            ?? ($decoded['token']
            ?? ($decoded['data']['token'] ?? '')));
        if ($statusCode !== 200 || !is_string($token) || $token === '') {
            error_log('[HARSHVIK OTP] MessageCentral auth missing authToken, responseCode=' . $statusCode);
            Response::error('MessageCentral authentication response missing authToken.', 502, 'OTP_AUTH_FAILED');
        }

        self::writeCachedToken($token);
        return $token;
    }

    /**
     * MessageCentral VerifyNow Step 2: Send OTP (/verification/v3/send)
     */
    private static function sendViaMessageCentral(array $sms, string $phoneE164): array
    {
        $parts = self::splitPhoneNumber($phoneE164);
        $otpLength = max(4, min(8, (int)($sms['mc_otp_length'] ?? 6)));

        $query = http_build_query([
            'countryCode' => $parts['country_code'],
            'flowType' => 'SMS',
            'mobileNumber' => $parts['mobile'],
            'otpLength' => $otpLength,
        ]);
        $url = $sms['mc_base_url'] . '/verification/v3/send?' . $query;

        $token = self::getMessageCentralToken($sms, false);
        $resp = self::httpRequest('POST', $url, [
            'authToken: ' . $token,
            'Accept: application/json',
        ]);

        // Auto-refresh expired token and retry once
        if (self::isTokenExpiredResponse($resp)) {
            self::clearCachedToken();
            $token = self::getMessageCentralToken($sms, true);
            $resp = self::httpRequest('POST', $url, [
                'authToken: ' . $token,
                'Accept: application/json',
            ]);
        }

        if (!$resp['ok']) {
            error_log('[HARSHVIK OTP] MessageCentral send failed: ' . ($resp['error'] ?? 'unknown'));
            return ['ok' => false, 'error' => $resp['error'] ?? 'OTP gateway error'];
        }

        $json = $resp['json'];
        $respCode = (int)($json['responseCode'] ?? ($json['status'] ?? 0));
        $verificationId = (string)($json['data']['verificationId'] ?? '');

        if ($respCode === 506 && $verificationId !== '') {
            return ['ok' => true, 'verification_id' => $verificationId];
        }

        if ($respCode !== 200 || $verificationId === '') {
            $errMsg = (string)($json['message'] ?? ($json['data']['errorMessage'] ?? 'MessageCentral rejected send request'));
            error_log('[HARSHVIK OTP] MessageCentral rejected send: code=' . $respCode . ' msg=' . $errMsg);
            return ['ok' => false, 'error' => $errMsg];
        }

        return ['ok' => true, 'verification_id' => $verificationId];
    }

    /**
     * MessageCentral VerifyNow Step 3: Validate OTP (/verification/v3/validateOtp)
     */
    private static function verifyViaMessageCentral(array $sms, string $verificationId, string $code): bool
    {
        $query = http_build_query([
            'verificationId' => $verificationId,
            'code' => $code,
        ]);
        $urlGet = $sms['mc_base_url'] . '/verification/v3/validateOtp?' . $query;
        $urlPost = $sms['mc_base_url'] . '/verification/v3/validateOtp/?' . $query;

        $token = self::getMessageCentralToken($sms, false);
        $headers = [
            'authToken: ' . $token,
            'Accept: application/json',
        ];

        $resp = self::httpRequest('GET', $urlGet, $headers);
        if ($resp['http_code'] === 405 || $resp['http_code'] === 404) {
            $resp = self::httpRequest('POST', $urlPost, $headers);
        }

        // Auto-refresh expired token and retry once
        if (self::isTokenExpiredResponse($resp)) {
            self::clearCachedToken();
            $token = self::getMessageCentralToken($sms, true);
            $headers = [
                'authToken: ' . $token,
                'Accept: application/json',
            ];
            $resp = self::httpRequest('GET', $urlGet, $headers);
            if ($resp['http_code'] === 405 || $resp['http_code'] === 404) {
                $resp = self::httpRequest('POST', $urlPost, $headers);
            }
        }

        if ($resp['transport_error']) {
            Response::error('OTP verification service unreachable. Please try again.', 502, 'OTP_NETWORK_ERROR');
        }

        $json = $resp['json'];
        if (!is_array($json)) {
            return false;
        }

        $outerCode = (int)($json['responseCode'] ?? ($json['status'] ?? 0));
        $innerCode = (int)($json['data']['responseCode'] ?? $outerCode);
        $status = strtoupper((string)($json['data']['verificationStatus'] ?? ($json['verificationStatus'] ?? '')));
        $errMsg = $json['data']['errorMessage'] ?? null;

        if ($resp['http_code'] === 200 && $outerCode === 200 && $innerCode === 200 && empty($errMsg)) {
            if ($status === '' || $status === 'VERIFICATION_COMPLETED') {
                return true;
            }
        }

        return false;
    }

    private static function isTokenExpiredResponse(array $resp): bool
    {
        if (in_array($resp['http_code'], [401, 403], true)) {
            return true;
        }
        $json = $resp['json'] ?? [];
        if (!is_array($json)) {
            return false;
        }
        $code = (int)($json['responseCode'] ?? 0);
        $msg = strtolower((string)($json['message'] ?? ''));
        return $code === 401 || $code === 505 || str_contains($msg, 'token') || str_contains($msg, 'unauthorized') || str_contains($msg, 'expired');
    }

    private static function httpRequest(string $method, string $url, array $headers = []): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }

        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr !== '') {
            return [
                'ok' => false,
                'transport_error' => true,
                'http_code' => $httpCode,
                'json' => null,
                'error' => 'Network timeout or connection failure',
            ];
        }

        $decoded = json_decode((string)$raw, true);
        $ok = ($httpCode >= 200 && $httpCode < 300 && is_array($decoded));
        return [
            'ok' => $ok,
            'transport_error' => false,
            'http_code' => $httpCode,
            'json' => is_array($decoded) ? $decoded : null,
            'error' => $ok ? null : "Gateway HTTP {$httpCode}",
        ];
    }

    private static function getTokenCachePath(): string
    {
        $cacheDir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        return $cacheDir . DIRECTORY_SEPARATOR . self::TOKEN_CACHE_FILE;
    }

    private static function readCachedToken(): ?string
    {
        $path = self::getTokenCachePath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        $data = $raw ? json_decode($raw, true) : null;
        if (!is_array($data) || empty($data['token']) || empty($data['expires_at'])) {
            return null;
        }
        if ((int)$data['expires_at'] <= (time() + 60)) {
            return null;
        }
        return (string)$data['token'];
    }

    private static function writeCachedToken(string $token): void
    {
        $path = self::getTokenCachePath();
        $payload = json_encode([
            'token' => $token,
            'expires_at' => time() + self::TOKEN_DEFAULT_TTL_SECONDS,
        ]);
        @file_put_contents($path, $payload, LOCK_EX);
        @chmod($path, 0600);
    }

    private static function clearCachedToken(): void
    {
        $path = self::getTokenCachePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function ensureOtpSchema(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            if (Database::fetchOne("SHOW COLUMNS FROM otp_verifications LIKE 'provider'") === null) {
                Database::execute(
                    "ALTER TABLE `otp_verifications` ADD COLUMN `provider` VARCHAR(32) NOT NULL DEFAULT 'messagecentral' AFTER `purpose`"
                );
            }
            if (Database::fetchOne("SHOW COLUMNS FROM otp_verifications LIKE 'verification_id'") === null) {
                Database::execute(
                    "ALTER TABLE `otp_verifications` ADD COLUMN `verification_id` VARCHAR(128) NULL AFTER `provider`"
                );
            }
            if (Database::fetchOne("SHOW INDEX FROM otp_verifications WHERE Key_name = 'idx_otp_verification_id'") === null) {
                Database::execute(
                    "ALTER TABLE `otp_verifications` ADD INDEX `idx_otp_verification_id` (`verification_id`)"
                );
            }
        } catch (Throwable $e) {
            // Do not expose internal DB errors; surface cleanly if ALTER lacks privilege
        }
    }

    private static function dispatchLegacyProvider(array $sms, string $phoneE164, string $otp): array
    {
        $provider = strtolower((string)$sms['provider']);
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
        } elseif ($provider === 'twilio') {
            $parts = explode(':', $sms['api_key'], 2);
            if (count($parts) !== 2) {
                curl_close($ch);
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
            return ['ok' => false, 'error' => "HTTP {$httpCode}"];
        }
        return ['ok' => true];
    }
}
