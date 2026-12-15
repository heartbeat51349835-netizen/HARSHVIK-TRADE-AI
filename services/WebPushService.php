<?php
/**
 * HARSHVIK GROUP - Standards-Compliant Web Push Service (RFC 8291 & RFC 8292)
 * Uses PHP OpenSSL (EC prime256v1 + AES-128-GCM + HKDF-SHA256) and cURL.
 * Never exposes VAPID private keys to frontend responses or logs.
 */

declare(strict_types=1);

class WebPushService
{
    private const RECORD_SIZE = 4096;

    public static function b64uEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $str): string
    {
        $clean = trim($str);
        if ($clean === '') {
            return '';
        }
        $pad = strlen($clean) % 4;
        if ($pad !== 0) {
            $clean .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($clean, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }

    public static function isSupportedByRuntime(): bool
    {
        return function_exists('openssl_pkey_new')
            && function_exists('openssl_pkey_derive')
            && function_exists('openssl_sign')
            && function_exists('openssl_encrypt')
            && function_exists('curl_init')
            && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }

    /**
     * Resolve VAPID configuration from .env first, or encrypted website_settings fallback.
     * Private key stays strictly server-side in return value of this internal method.
     */
    public static function getVapidConfig(): array
    {
        $cfg = hv_config();
        $wp = $cfg['web_push'] ?? [];
        $appUrl = rtrim((string)($cfg['app']['url'] ?? 'https://harshvikgroup.com'), '/');
        $host = parse_url($appUrl, PHP_URL_HOST) ?: 'harshvikgroup.com';
        $defaultSubject = 'mailto:support@' . preg_replace('/^www\./i', '', $host);

        $pub = trim((string)($wp['vapid_public_key'] ?? ''));
        $priv = trim((string)($wp['vapid_private_key'] ?? ''));
        $subject = trim((string)($wp['vapid_subject'] ?? '')) ?: $defaultSubject;
        $source = 'env';

        if ($pub === '' || $priv === '') {
            try {
                $rows = Database::fetchAll(
                    "SELECT setting_key, setting_value FROM website_settings WHERE setting_key IN ('vapid_public_key', 'vapid_private_key_enc', 'vapid_subject')"
                );
                $map = [];
                foreach ($rows as $r) {
                    $map[(string)$r['setting_key']] = (string)($r['setting_value'] ?? '');
                }
                if (!empty($map['vapid_public_key']) && !empty($map['vapid_private_key_enc'])) {
                    $decrypted = self::decryptSecret((string)$map['vapid_private_key_enc']);
                    if ($decrypted !== '') {
                        $pub = trim((string)$map['vapid_public_key']);
                        $priv = $decrypted;
                        if (!empty($map['vapid_subject'])) {
                            $subject = trim((string)$map['vapid_subject']);
                        }
                        $source = 'database';
                    }
                }
            } catch (Throwable $e) {
                error_log('[HARSHVIK_PUSH] Unable to inspect stored VAPID settings.');
            }
        }

        if ($subject !== '' && !str_starts_with($subject, 'mailto:') && !str_starts_with($subject, 'https://')) {
            $subject = 'mailto:' . $subject;
        }

        $pubRaw = self::b64uDecode($pub);
        $validPub = strlen($pubRaw) === 65 && $pubRaw[0] === "\x04";
        $privPem = self::normalizePrivateKeyToPem($priv, $pubRaw);
        $configured = $validPub && $privPem !== '' && self::isSupportedByRuntime();

        return [
            'configured' => $configured,
            'runtime_supported' => self::isSupportedByRuntime(),
            'source' => $configured ? $source : 'none',
            'public_key' => $validPub ? $pub : '',
            'public_key_raw' => $validPub ? $pubRaw : '',
            'private_pem' => $privPem,
            'subject' => $subject,
        ];
    }

    /**
     * Public safe readiness metadata (never exposes private key).
     */
    public static function getPublicStatus(): array
    {
        $cfg = self::getVapidConfig();
        return [
            'configured' => $cfg['configured'],
            'runtime_supported' => $cfg['runtime_supported'],
            'source' => $cfg['source'],
            'public_key' => $cfg['public_key'],
            'subject' => $cfg['subject'],
        ];
    }

    /**
     * Generate a fresh P-256 VAPID keypair and persist encrypted private key in website_settings.
     */
    public static function generateAndStoreVapidKeys(): array
    {
        if (!self::isSupportedByRuntime()) {
            throw new RuntimeException('Server OpenSSL/cURL runtime does not support EC P-256 / AES-128-GCM.');
        }

        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if ($key === false) {
            throw new RuntimeException('Unable to generate P-256 EC keypair via OpenSSL.');
        }

        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            throw new RuntimeException('OpenSSL did not return EC curve parameters.');
        }

        $x = str_pad((string)$details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad((string)$details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $d = str_pad((string)$details['ec']['d'], 32, "\x00", STR_PAD_LEFT);

        $pubRaw = "\x04" . $x . $y;
        $pubB64 = self::b64uEncode($pubRaw);
        $privB64 = self::b64uEncode($d);
        $encPriv = self::encryptSecret($privB64);

        $appUrl = rtrim((string)(hv_config()['app']['url'] ?? 'https://harshvikgroup.com'), '/');
        $host = parse_url($appUrl, PHP_URL_HOST) ?: 'harshvikgroup.com';
        $subject = 'mailto:support@' . preg_replace('/^www\./i', '', $host);

        $pairs = [
            'vapid_public_key' => $pubB64,
            'vapid_private_key_enc' => $encPriv,
            'vapid_subject' => $subject,
        ];
        foreach ($pairs as $k => $v) {
            Database::execute(
                'INSERT INTO website_settings (setting_key, setting_value, setting_group) VALUES (?, ?, "notifications")
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                [$k, $v]
            );
        }

        return self::getPublicStatus();
    }

    /**
     * Validate subscription keys from browser PushSubscription.toJSON().
     */
    public static function validateSubscriptionPayload(array $sub): array
    {
        $endpoint = trim((string)($sub['endpoint'] ?? ''));
        if ($endpoint === '' || strlen($endpoint) > 700 || !str_starts_with($endpoint, 'https://')) {
            throw new InvalidArgumentException('Push subscription endpoint must be a valid HTTPS URL.');
        }
        $host = parse_url($endpoint, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new InvalidArgumentException('Invalid push service host.');
        }

        $keys = is_array($sub['keys'] ?? null) ? $sub['keys'] : [];
        $p256dhB64 = trim((string)($keys['p256dh'] ?? $sub['p256dh'] ?? ''));
        $authB64 = trim((string)($keys['auth'] ?? $sub['auth'] ?? ''));

        $p256dhRaw = self::b64uDecode($p256dhB64);
        $authRaw = self::b64uDecode($authB64);
        if (strlen($p256dhRaw) !== 65 || $p256dhRaw[0] !== "\x04") {
            throw new InvalidArgumentException('Invalid browser P-256 public key.');
        }
        if (strlen($authRaw) < 16) {
            throw new InvalidArgumentException('Invalid browser authentication secret.');
        }

        $encoding = strtolower(trim((string)($sub['content_encoding'] ?? 'aes128gcm')));
        if ($encoding !== 'aes128gcm') {
            $encoding = 'aes128gcm';
        }

        $expiresAt = null;
        if (!empty($sub['expirationTime']) && is_numeric($sub['expirationTime'])) {
            $ms = (float)$sub['expirationTime'];
            if ($ms > 1000000000000) {
                $expiresAt = gmdate('Y-m-d H:i:s', (int)round($ms / 1000));
            } elseif ($ms > 1000000000) {
                $expiresAt = gmdate('Y-m-d H:i:s', (int)round($ms));
            }
        }

        return [
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => self::b64uEncode($p256dhRaw),
            'auth_key' => self::b64uEncode($authRaw),
            'content_encoding' => $encoding,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Send one encrypted Web Push notification directly to a subscriber endpoint.
     */
    public static function sendToSubscription(array $subscription, array $payload): array
    {
        $vapid = self::getVapidConfig();
        if (!$vapid['configured']) {
            return [
                'status' => 'failed',
                'http_status' => 0,
                'error' => 'Web Push VAPID keys are not configured on server.',
            ];
        }

        $endpoint = (string)($subscription['endpoint'] ?? '');
        $p256dhRaw = self::b64uDecode((string)($subscription['p256dh'] ?? ''));
        $authRaw = self::b64uDecode((string)($subscription['auth_key'] ?? ''));

        if ($endpoint === '' || strlen($p256dhRaw) !== 65 || strlen($authRaw) < 16) {
            return [
                'status' => 'expired',
                'http_status' => 410,
                'error' => 'Stored push subscription keys are malformed or incomplete.',
            ];
        }

        try {
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new RuntimeException('JSON encode failed for push payload.');
            }
            $encryptedBody = self::encryptAes128GcmPayload($json, $p256dhRaw, $authRaw);
            $jwt = self::createVapidJwt($endpoint, $vapid['subject'], $vapid['private_pem']);
        } catch (Throwable $e) {
            return [
                'status' => 'failed',
                'http_status' => 0,
                'error' => 'Push encryption failed: ' . substr($e->getMessage(), 0, 180),
            ];
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encryptedBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/octet-stream',
                'Content-Encoding: aes128gcm',
                'TTL: 86400',
                'Urgency: high',
                'Authorization: vapid t=' . $jwt . ', k=' . $vapid['public_key'],
            ],
        ]);

        $respBody = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($respBody === false && $httpCode === 0) {
            return [
                'status' => 'failed',
                'http_status' => 0,
                'error' => substr('Network error: ' . $curlErr, 0, 220),
            ];
        }

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'status' => 'sent',
                'http_status' => $httpCode,
                'error' => '',
            ];
        }

        if (in_array($httpCode, [404, 410], true)) {
            return [
                'status' => 'expired',
                'http_status' => $httpCode,
                'error' => "Push subscription gone/expired (HTTP {$httpCode}).",
            ];
        }

        return [
            'status' => 'failed',
            'http_status' => $httpCode,
            'error' => "Push gateway returned HTTP {$httpCode}.",
        ];
    }

    /**
     * Encrypt payload according to RFC 8291 (Content-Encoding: aes128gcm).
     */
    private static function encryptAes128GcmPayload(string $payload, string $uaPublic65, string $authSecret): string
    {
        $asKey = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if ($asKey === false) {
            throw new RuntimeException('Ephemeral EC key generation failed.');
        }

        $asDetails = openssl_pkey_get_details($asKey);
        if (!is_array($asDetails) || empty($asDetails['ec']['x']) || empty($asDetails['ec']['y'])) {
            throw new RuntimeException('Unable to read ephemeral EC coordinates.');
        }
        $asPublic65 = "\x04"
            . str_pad((string)$asDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad((string)$asDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $uaPubPem = self::rawPublic65ToPem($uaPublic65);
        $uaPubKey = openssl_pkey_get_public($uaPubPem);
        if ($uaPubKey === false) {
            throw new RuntimeException('Invalid subscriber public key.');
        }

        $sharedSecret = openssl_pkey_derive($uaPubKey, $asKey, 32);
        if (!is_string($sharedSecret) || $sharedSecret === '') {
            throw new RuntimeException('ECDH key derivation failed.');
        }
        if (strlen($sharedSecret) < 32) {
            $sharedSecret = str_pad($sharedSecret, 32, "\x00", STR_PAD_LEFT);
        }

        $ikm = self::hkdfSha256($sharedSecret, $authSecret, "WebPush: info\x00" . $uaPublic65 . $asPublic65, 32);
        $salt = random_bytes(16);
        $cek = self::hkdfSha256($ikm, $salt, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = self::hkdfSha256($ikm, $salt, "Content-Encoding: nonce\x00", 12);

        $paddedPlaintext = $payload . "\x02";
        $tag = '';
        $ciphertext = openssl_encrypt($paddedPlaintext, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('AES-128-GCM encryption failed.');
        }

        return $salt . pack('N', self::RECORD_SIZE) . chr(65) . $asPublic65 . $ciphertext . $tag;
    }

    private static function hkdfSha256(string $ikm, string $salt, string $info, int $length): string
    {
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $t = '';
        $okm = '';
        $block = 1;
        while (strlen($okm) < $length) {
            $t = hash_hmac('sha256', $t . $info . chr($block), $prk, true);
            $okm .= $t;
            $block++;
        }
        return substr($okm, 0, $length);
    }

    /**
     * Build signed ES256 VAPID JWT (RFC 8292).
     */
    private static function createVapidJwt(string $endpoint, string $subject, string $privatePem): string
    {
        $parts = parse_url($endpoint);
        $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
        $host = (string)($parts['host'] ?? '');
        $port = isset($parts['port']) ? (':' . (int)$parts['port']) : '';
        $aud = "{$scheme}://{$host}{$port}";

        $header = self::b64uEncode((string)json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64uEncode((string)json_encode([
            'aud' => $aud,
            'exp' => time() + 43200,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $claims;
        $privKey = openssl_pkey_get_private($privatePem);
        if ($privKey === false) {
            throw new RuntimeException('Invalid VAPID EC private key.');
        }

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('VAPID JWT signing failed.');
        }

        $rawSig = self::derToRawEcdsaSig($derSig, 32);
        return $signingInput . '.' . self::b64uEncode($rawSig);
    }

    private static function derToRawEcdsaSig(string $der, int $partLength = 32): string
    {
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) {
            throw new RuntimeException('Invalid ECDSA DER sequence.');
        }
        $seqLen = ord($der[$offset++]);
        if (($seqLen & 0x80) !== 0) {
            $lenBytes = $seqLen & 0x7f;
            $offset += $lenBytes;
        }
        if (ord($der[$offset++]) !== 0x02) {
            throw new RuntimeException('Invalid ECDSA DER R tag.');
        }
        $rLen = ord($der[$offset++]);
        $r = substr($der, $offset, $rLen);
        $offset += $rLen;

        if (ord($der[$offset++]) !== 0x02) {
            throw new RuntimeException('Invalid ECDSA DER S tag.');
        }
        $sLen = ord($der[$offset++]);
        $s = substr($der, $offset, $sLen);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        $r = str_pad(substr($r, -$partLength), $partLength, "\x00", STR_PAD_LEFT);
        $s = str_pad(substr($s, -$partLength), $partLength, "\x00", STR_PAD_LEFT);
        return $r . $s;
    }

    private static function rawPublic65ToPem(string $raw65): string
    {
        $spkiHeader = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $b64 = chunk_split(base64_encode($spkiHeader . $raw65), 64, "\n");
        return "-----BEGIN PUBLIC KEY-----\n" . $b64 . "-----END PUBLIC KEY-----\n";
    }

    private static function normalizePrivateKeyToPem(string $privInput, string $pubRaw65): string
    {
        $trimmed = trim($privInput);
        if ($trimmed === '') {
            return '';
        }
        if (str_contains($trimmed, 'BEGIN EC PRIVATE KEY') || str_contains($trimmed, 'BEGIN PRIVATE KEY')) {
            return str_replace('\n', "\n", $trimmed);
        }
        $d = self::b64uDecode($trimmed);
        if (strlen($d) !== 32 || strlen($pubRaw65) !== 65) {
            return '';
        }
        $sec1 = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $pubRaw65;
        $b64 = chunk_split(base64_encode($sec1), 64, "\n");
        return "-----BEGIN EC PRIVATE KEY-----\n" . $b64 . "-----END EC PRIVATE KEY-----\n";
    }

    private static function encryptSecret(string $plain): string
    {
        $key = hash('sha256', (string)(hv_config()['app']['key'] ?? 'harshvik-vapid-fallback'), true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('Unable to encrypt server VAPID secret.');
        }
        return self::b64uEncode($iv . $tag . $cipher);
    }

    private static function decryptSecret(string $encoded): string
    {
        $bin = self::b64uDecode($encoded);
        if (strlen($bin) <= 28) {
            return '';
        }
        $iv = substr($bin, 0, 12);
        $tag = substr($bin, 12, 16);
        $cipher = substr($bin, 28);
        $key = hash('sha256', (string)(hv_config()['app']['key'] ?? 'harshvik-vapid-fallback'), true);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return is_string($plain) ? $plain : '';
    }
}
