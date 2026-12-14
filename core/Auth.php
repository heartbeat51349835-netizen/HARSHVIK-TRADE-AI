<?php
/**
 * HARSHVIK GROUP - Authentication, Session & Role-Based Access Control (RBAC)
 * Roles: super_admin (1), admin (2), customer (3)
 * Customers can NEVER elevate or alter their own role.
 */

declare(strict_types=1);

class Auth
{
    private const COOKIE_NAME = 'hv_session';

    public static function isHttpsRequest(): bool
    {
        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
        $fwdProto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        return ($https !== '' && $https !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || $fwdProto === 'https';
    }

    public static function startHardenedPhpSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => self::isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function regeneratePhpSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
    }

    public static function setSignedOAuthCookie(array $payload, int $ttlSeconds = 600): void
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $secret = self::oauthCookieSecret();
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $b64 = rtrim(strtr(base64_encode((string)$json), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $b64, $secret);
        setcookie('hv_oauth_tx', $b64 . '.' . $sig, [
            'expires' => time() + $ttlSeconds,
            'path' => '/',
            'secure' => self::isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function readAndClearSignedOAuthCookie(): ?array
    {
        $raw = (string)($_COOKIE['hv_oauth_tx'] ?? '');
        setcookie('hv_oauth_tx', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => self::isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if ($raw === '' || !str_contains($raw, '.')) {
            return null;
        }
        [$b64, $sig] = explode('.', $raw, 2);
        $expectedSig = hash_hmac('sha256', $b64, self::oauthCookieSecret());
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }
        $pad = strlen($b64) % 4;
        if ($pad !== 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $decoded = json_decode((string)base64_decode(strtr($b64, '-_', '+/'), true), true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function oauthCookieSecret(): string
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $cfg = hv_config();
        $key = (string)($cfg['app']['key'] ?? '');
        if ($key !== '') {
            return hash('sha256', 'hv_oauth_tx|' . $key);
        }
        return hash('sha256', 'hv_oauth_tx|' . ($cfg['db']['name'] ?? '') . '|' . ($cfg['google']['client_secret'] ?? ''));
    }

    public static function createSession(int $userId, string $provider): array
    {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $csrfToken = bin2hex(random_bytes(32));
        $lifetime = (int)$config['app']['session_lifetime'];
        $expiresAt = date('Y-m-d H:i:s', time() + $lifetime);

        Database::execute(
            'INSERT INTO authentication_records (user_id, auth_provider, session_token_hash, csrf_token, ip_address, user_agent, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))',
            [
                $userId,
                $provider,
                $tokenHash,
                $csrfToken,
                Security::getClientIp(),
                substr($_SERVER['HTTP_USER_AGENT'] ?? 'unknown', 0, 500),
                $lifetime,
            ]
        );

        Database::execute(
            'UPDATE users SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?',
            [Security::getClientIp(), $userId]
        );

        $isHttps = self::isHttpsRequest();
        setcookie(self::COOKIE_NAME, $rawToken, [
            'expires' => time() + $lifetime,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        return [
            'session_token' => $rawToken,
            'csrf_token' => $csrfToken,
            'expires_at' => $expiresAt,
        ];
    }

    public static function currentUser(): ?array
    {
        $rawToken = self::extractToken();
        if ($rawToken === null) {
            return null;
        }
        $tokenHash = hash('sha256', $rawToken);

        $row = Database::fetchOne(
            'SELECT u.*, r.slug AS role_slug, r.name AS role_name,
                    ar.id AS session_id, ar.csrf_token, ar.auth_provider, ar.expires_at AS session_expires_at,
                    adm.id AS admin_record_id, adm.admin_level, adm.testing_mode_enabled
             FROM authentication_records ar
             INNER JOIN users u ON u.id = ar.user_id
             INNER JOIN user_roles r ON r.id = u.role_id
             LEFT JOIN admins adm ON adm.user_id = u.id
             WHERE ar.session_token_hash = ?
               AND ar.revoked_at IS NULL
               AND ar.expires_at > NOW()
             LIMIT 1',
            [$tokenHash]
        );

        if ($row === null || $row['account_status'] !== 'active') {
            return null;
        }

        unset($row['password_hash']);
        return $row;
    }

    public static function requireUser(): array
    {
        $user = self::currentUser();
        if ($user === null) {
            Response::error('Authentication required.', 401, 'UNAUTHORIZED');
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireUser();
        if (!in_array($user['role_slug'], ['super_admin', 'admin'], true) || empty($user['admin_record_id'])) {
            AuditLogger::log((int)$user['id'], $user['role_slug'], 'unauthorized_admin_access_attempt');
            Response::error('Administrator privileges required.', 403, 'FORBIDDEN');
        }
        return $user;
    }

    public static function verifyCsrf(array $user): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
        if (!is_string($headerToken) || $headerToken === '' || !hash_equals($user['csrf_token'], $headerToken)) {
            Response::error('Invalid or missing CSRF token.', 403, 'CSRF_INVALID');
        }
    }

    public static function isAdmin(array $user): bool
    {
        return in_array($user['role_slug'] ?? '', ['super_admin', 'admin'], true) && !empty($user['admin_record_id']);
    }

    public static function logout(): void
    {
        $rawToken = self::extractToken();
        if ($rawToken !== null) {
            Database::execute(
                'UPDATE authentication_records SET revoked_at = NOW() WHERE session_token_hash = ?',
                [hash('sha256', $rawToken)]
            );
        }
        setcookie(self::COOKIE_NAME, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => self::isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function extractToken(): ?string
    {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $authHeader, $matches)) {
            return $matches[1];
        }
        $cookie = $_COOKIE[self::COOKIE_NAME] ?? '';
        if (preg_match('/^[a-f0-9]{64}$/i', $cookie)) {
            return $cookie;
        }
        return null;
    }
}
