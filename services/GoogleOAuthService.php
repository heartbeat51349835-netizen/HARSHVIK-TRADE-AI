<?php
/**
 * HARSHVIK GROUP - Google OAuth 2.0 Service (Authorization Code + RS256 ID Token Verification)
 * Zero external Composer dependencies; uses PHP curl + openssl + json.
 */

declare(strict_types=1);

class GoogleOAuthException extends RuntimeException
{
    private string $errorCode;

    public function __construct(string $message, string $errorCode = 'google_auth_failed')
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}

class GoogleOAuthService
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
    private const USERINFO_URL = 'https://www.googleapis.com/oauth2/v3/userinfo';
    private const JWKS_CACHE_TTL = 3600;

    public static function isConfigured(): bool
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $g = $config['google'];

        foreach (['client_id', 'client_secret', 'redirect_uri'] as $k) {
            $val = trim((string)($g[$k] ?? ''));
            if ($val === '' || str_contains($val, 'REPLACE_WITH') || str_contains($val, 'yourdomain.com') || str_starts_with($val, 'your_')) {
                return false;
            }
        }
        return true;
    }

    public static function getAuthorizationUrl(string $state, string $nonce = ''): string
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $g = $config['google'];
        $params = [
            'client_id' => $g['client_id'],
            'redirect_uri' => $g['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'online',
            'prompt' => 'select_account',
            'state' => $state,
        ];
        if ($nonce !== '') {
            $params['nonce'] = $nonce;
        }
        return self::AUTH_URL . '?' . http_build_query($params);
    }

    /**
     * Exchange authorization code for tokens, cryptographically verify Google ID token,
     * and return normalized verified identity claims.
     */
    public static function exchangeCodeForProfile(string $code, ?string $expectedNonce = null): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $g = $config['google'];

        $ch = curl_init(self::TOKEN_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'code' => $code,
                'client_id' => $g['client_id'],
                'client_secret' => $g['client_secret'],
                'redirect_uri' => $g['redirect_uri'],
                'grant_type' => 'authorization_code',
            ]),
        ]);
        $tokenResp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($httpCode !== 200 || $tokenResp === false) {
            error_log(sprintf('[HARSHVIK OAuth] Google token exchange failed (HTTP %d, curl=%s)', $httpCode, $curlErr ?: 'none'));
            throw new GoogleOAuthException('Google OAuth token exchange failed.', 'google_token_error');
        }

        $tokenData = json_decode($tokenResp, true);
        if (!is_array($tokenData) || empty($tokenData['id_token'])) {
            error_log('[HARSHVIK OAuth] Google token response missing id_token.');
            throw new GoogleOAuthException('Google ID token missing from authorization response.', 'google_id_token_missing');
        }

        $claims = self::verifyIdToken((string)$tokenData['id_token'], (string)$g['client_id'], $expectedNonce);

        $name = (string)($claims['name'] ?? '');
        $picture = (string)($claims['picture'] ?? '');

        // Optionally enrich profile fields from UserInfo if absent in ID token
        if (($name === '' || $picture === '') && !empty($tokenData['access_token'])) {
            $ui = self::fetchUserInfo((string)$tokenData['access_token']);
            if ($ui !== null && ($ui['sub'] ?? '') === $claims['sub']) {
                if ($name === '' && !empty($ui['name'])) {
                    $name = (string)$ui['name'];
                }
                if ($picture === '' && !empty($ui['picture'])) {
                    $picture = (string)$ui['picture'];
                }
            }
        }

        return [
            'sub' => (string)$claims['sub'],
            'email' => strtolower(trim((string)$claims['email'])),
            'email_verified' => true,
            'name' => Security::sanitizeText($name !== '' ? $name : 'HARSHVIK Trader', 120) ?: 'HARSHVIK Trader',
            'picture' => filter_var($picture, FILTER_VALIDATE_URL) ?: null,
        ];
    }

    /**
     * Cryptographically verify Google RS256 JWT ID token (signature, iss, aud/azp, exp, nonce, email_verified).
     */
    public static function verifyIdToken(string $idToken, string $expectedClientId, ?string $expectedNonce = null): array
    {
        if (!extension_loaded('openssl')) {
            error_log('[HARSHVIK OAuth] PHP openssl extension is required to verify Google ID tokens.');
            throw new GoogleOAuthException('Server cryptography extension unavailable.', 'google_server_error');
        }

        $parts = explode('.', trim($idToken));
        if (count($parts) !== 3) {
            throw new GoogleOAuthException('Malformed Google ID token.', 'google_id_token_invalid');
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $headerJson = self::base64UrlDecode($headerB64);
        $payloadJson = self::base64UrlDecode($payloadB64);
        $signature = self::base64UrlDecode($sigB64);

        $header = is_string($headerJson) ? json_decode($headerJson, true) : null;
        $claims = is_string($payloadJson) ? json_decode($payloadJson, true) : null;

        if (!is_array($header) || !is_array($claims) || !is_string($signature) || $signature === '') {
            throw new GoogleOAuthException('Unable to decode Google ID token.', 'google_id_token_invalid');
        }

        if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            throw new GoogleOAuthException('Unsupported Google ID token signature algorithm.', 'google_id_token_invalid');
        }

        $pem = self::resolveGooglePublicKeyPem((string)$header['kid']);
        if ($pem === null) {
            throw new GoogleOAuthException('Unable to match Google signing key.', 'google_id_token_invalid');
        }

        $pubKey = openssl_pkey_get_public($pem);
        if ($pubKey === false) {
            throw new GoogleOAuthException('Invalid Google signing key.', 'google_id_token_invalid');
        }

        $verified = openssl_verify($headerB64 . '.' . $payloadB64, $signature, $pubKey, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            error_log('[HARSHVIK OAuth] Google ID token RS256 signature verification failed.');
            throw new GoogleOAuthException('Google ID token signature verification failed.', 'google_id_token_invalid');
        }

        $now = time();
        $iss = (string)($claims['iss'] ?? '');
        if (!in_array($iss, ['https://accounts.google.com', 'accounts.google.com'], true)) {
            throw new GoogleOAuthException('Invalid Google ID token issuer.', 'google_id_token_invalid');
        }

        $aud = (string)($claims['aud'] ?? '');
        if ($aud === '' || !hash_equals($expectedClientId, $aud)) {
            throw new GoogleOAuthException('Google ID token audience mismatch.', 'google_id_token_invalid');
        }

        if (isset($claims['azp']) && !hash_equals($expectedClientId, (string)$claims['azp'])) {
            throw new GoogleOAuthException('Google ID token authorized party mismatch.', 'google_id_token_invalid');
        }

        $exp = isset($claims['exp']) && is_numeric($claims['exp']) ? (int)$claims['exp'] : 0;
        if ($exp <= ($now - 60)) {
            throw new GoogleOAuthException('Google ID token has expired.', 'google_token_expired');
        }

        if (isset($claims['iat']) && is_numeric($claims['iat']) && (int)$claims['iat'] > ($now + 300)) {
            throw new GoogleOAuthException('Google ID token issued-at timestamp invalid.', 'google_id_token_invalid');
        }

        if ($expectedNonce !== null && $expectedNonce !== '') {
            $tokenNonce = (string)($claims['nonce'] ?? '');
            if ($tokenNonce === '' || !hash_equals($expectedNonce, $tokenNonce)) {
                throw new GoogleOAuthException('Google OAuth nonce verification failed.', 'google_state_invalid');
            }
        }

        $sub = trim((string)($claims['sub'] ?? ''));
        $email = strtolower(trim((string)($claims['email'] ?? '')));
        $emailVerified = $claims['email_verified'] ?? false;
        $isEmailVerified = ($emailVerified === true || $emailVerified === 'true' || $emailVerified === 1 || $emailVerified === '1');

        if ($sub === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$isEmailVerified) {
            throw new GoogleOAuthException('Verified Google account email is required.', 'google_unverified_email');
        }

        return $claims;
    }

    private static function resolveGooglePublicKeyPem(string $kid): ?string
    {
        $jwks = self::loadJwks(false);
        $jwk = self::findKeyByKid($jwks, $kid);
        if ($jwk === null) {
            // Key may have rotated; force-refresh Google JWKS once
            $jwks = self::loadJwks(true);
            $jwk = self::findKeyByKid($jwks, $kid);
        }
        if ($jwk === null) {
            return null;
        }

        $n = self::base64UrlDecode((string)($jwk['n'] ?? ''));
        $e = self::base64UrlDecode((string)($jwk['e'] ?? ''));
        if (!is_string($n) || $n === '' || !is_string($e) || $e === '') {
            return null;
        }
        return self::rsaJwkToPem($n, $e);
    }

    private static function loadJwks(bool $forceRefresh): array
    {
        $cacheDir = defined('STORAGE_PATH') ? STORAGE_PATH . DIRECTORY_SEPARATOR . 'cache' : dirname(__DIR__) . '/storage/cache';
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'google_jwks.json';

        if (!$forceRefresh && is_file($cacheFile)) {
            $mtime = @filemtime($cacheFile);
            if ($mtime !== false && (time() - $mtime) < self::JWKS_CACHE_TTL) {
                $cached = json_decode((string)@file_get_contents($cacheFile), true);
                if (is_array($cached) && !empty($cached['keys'])) {
                    return $cached;
                }
            }
        }

        $ch = curl_init(self::JWKS_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && is_string($resp)) {
            $decoded = json_decode($resp, true);
            if (is_array($decoded) && !empty($decoded['keys'])) {
                if (!is_dir($cacheDir)) {
                    @mkdir($cacheDir, 0755, true);
                }
                @file_put_contents($cacheFile, $resp);
                return $decoded;
            }
        }

        if (is_file($cacheFile)) {
            $stale = json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($stale)) {
                return $stale;
            }
        }
        return ['keys' => []];
    }

    private static function findKeyByKid(array $jwks, string $kid): ?array
    {
        foreach ($jwks['keys'] ?? [] as $k) {
            if (is_array($k) && ($k['kid'] ?? '') === $kid && ($k['kty'] ?? '') === 'RSA') {
                return $k;
            }
        }
        return null;
    }

    private static function fetchUserInfo(string $accessToken): ?array
    {
        $ch = curl_init(self::USERINFO_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !is_string($resp)) {
            return null;
        }
        $decoded = json_decode($resp, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function base64UrlDecode(string $input): string|false
    {
        $pad = strlen($input) % 4;
        if ($pad !== 0) {
            $input .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($input, '-_', '+/'), true);
    }

    private static function rsaJwkToPem(string $modulus, string $exponent): string
    {
        $modInt = self::asn1UnsignedInt($modulus);
        $expInt = self::asn1UnsignedInt($exponent);
        $rsaSeq = "\x30" . self::asn1Length(strlen($modInt . $expInt)) . $modInt . $expInt;
        $bitString = "\x03" . self::asn1Length(1 + strlen($rsaSeq)) . "\x00" . $rsaSeq;
        $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $spki = "\x30" . self::asn1Length(strlen($algId . $bitString)) . $algId . $bitString;

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function asn1UnsignedInt(string $bytes): string
    {
        $trimmed = ltrim($bytes, "\x00");
        if ($trimmed === '') {
            $trimmed = "\x00";
        }
        if ((ord($trimmed[0]) & 0x80) !== 0) {
            $trimmed = "\x00" . $trimmed;
        }
        return "\x02" . self::asn1Length(strlen($trimmed)) . $trimmed;
    }

    private static function asn1Length(int $len): string
    {
        if ($len <= 0x7F) {
            return chr($len);
        }
        $bytes = ltrim(pack('N', $len), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }
}
