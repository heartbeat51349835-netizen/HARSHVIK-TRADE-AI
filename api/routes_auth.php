<?php
/**
 * HARSHVIK GROUP - Auth REST API Routes
 */

declare(strict_types=1);

function handle_auth_routes(string $method, string $route): bool
{
    if ($route === 'auth/me' && $method === 'GET') {
        $user = Auth::currentUser();
        if ($user === null) {
            Response::success(['authenticated' => false, 'user' => null]);
        }
        $features = EntitlementService::getAllFeatureStatuses($user);
        $sub = Database::fetchOne(
            'SELECT s.status, s.starts_at, s.expires_at, p.slug, p.name, p.monthly_analysis_limit, p.daily_analysis_limit
             FROM subscriptions s
             INNER JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.user_id = ? AND s.status = "active" AND s.expires_at > NOW()
             ORDER BY s.expires_at DESC LIMIT 1',
            [(int)$user['id']]
        );
        $policy = AccessControlService::getGlobalPolicy();
        Response::success([
            'authenticated' => true,
            'user' => $user,
            'csrf_token' => $user['csrf_token'],
            'active_subscription' => $sub,
            'feature_statuses' => $features,
            'is_admin' => Auth::isAdmin($user),
            'access_policy' => [
                'global_mode' => $policy['global_mode'],
                'temporary_free_mode' => $policy['temporary_free_mode'],
                'is_free_window_active' => $policy['is_free_window_active'],
                'expires_at' => $policy['expires_at'],
                'maintenance_message' => $policy['maintenance_message'],
            ],
        ]);
    }

    if ($route === 'auth/logout' && $method === 'POST') {
        $user = Auth::currentUser();
        if ($user !== null) {
            Auth::verifyCsrf($user);
            AuditLogger::log((int)$user['id'], $user['role_slug'], 'user_logout');
        }
        Auth::logout();
        Response::success(null, 'Logged out successfully.');
    }

    // --- Phone OTP Request ---
    if ($route === 'auth/otp/send' && $method === 'POST') {
        $body = Security::readJsonBody();
        $phone = Security::normalizePhoneE164((string)($body['phone'] ?? ''));
        $purpose = in_array($body['purpose'] ?? 'login', ['register', 'login', 'recovery', 'link_phone'], true)
            ? $body['purpose'] : 'login';

        if ($phone === null) {
            Response::error('Enter a valid phone number with country code (e.g. +919876543210).', 422, 'INVALID_PHONE');
        }

        $existing = Database::fetchOne('SELECT id, account_status FROM users WHERE phone_e164 = ? LIMIT 1', [$phone]);
        if ($purpose === 'register' && $existing !== null) {
            Response::error('Phone number is already registered. Please sign in instead.', 409, 'PHONE_EXISTS');
        }
        if ($purpose === 'recovery' && $existing === null) {
            Response::error('No account found with this phone number.', 404, 'PHONE_NOT_FOUND');
        }
        if ($existing !== null && $existing['account_status'] !== 'active') {
            Response::error('Account is suspended or deactivated. Contact support.', 403, 'ACCOUNT_INACTIVE');
        }

        $result = SmsOtpService::sendOtp($phone, $purpose);
        if (!$result['dispatched']) {
            Response::error($result['message'], 503, $result['reason']);
        }
        Response::success($result, 'OTP sent successfully.');
    }

    // --- Phone OTP Verify (Register / Login / Recovery) ---
    if ($route === 'auth/otp/verify' && $method === 'POST') {
        $body = Security::readJsonBody();
        $phone = Security::normalizePhoneE164((string)($body['phone'] ?? ''));
        $otp = trim((string)($body['otp'] ?? ''));
        $purpose = in_array($body['purpose'] ?? 'login', ['register', 'login', 'recovery'], true)
            ? $body['purpose'] : 'login';
        $fullName = Security::sanitizeText($body['full_name'] ?? 'HARSHVIK Trader', 120);
        $fingerprint = Security::sanitizeText($body['device_fingerprint'] ?? '', 128);

        if ($phone === null || !preg_match('/^\d{4,8}$/', $otp)) {
            Response::error('Valid phone number and OTP code are required.', 422, 'INVALID_INPUT');
        }

        Security::enforceRateLimit('otp_verify_' . $phone, 10, 600);

        if (!SmsOtpService::verifyOtp($phone, $purpose, $otp)) {
            Response::error('Invalid or expired OTP.', 401, 'OTP_INVALID');
        }

        $user = Database::fetchOne('SELECT * FROM users WHERE phone_e164 = ? LIMIT 1', [$phone]);

        if ($purpose === 'register' || ($purpose === 'login' && $user === null)) {
            if ($purpose === 'register' && $user !== null) {
                Response::error('Account already exists.', 409, 'ACCOUNT_EXISTS');
            }
            $userId = Database::insert(
                'INSERT INTO users (uuid, role_id, full_name, phone_e164, phone_verified_at, device_fingerprint_hash, signup_ip)
                 VALUES (?, 3, ?, ?, NOW(), ?, ?)',
                [Security::uuidv4(), $fullName ?: 'HARSHVIK Trader', $phone, $fingerprint ?: null, Security::getClientIp()]
            );
            AuditLogger::log($userId, 'customer', 'customer_registered_phone', 'user', (string)$userId);
        } else {
            if ($user === null) {
                Response::error('Account not found.', 404, 'USER_NOT_FOUND');
            }
            if ($user['account_status'] !== 'active') {
                Response::error('Account is suspended or deactivated. Contact support.', 403, 'ACCOUNT_INACTIVE');
            }
            $userId = (int)$user['id'];
            Database::execute('UPDATE users SET phone_verified_at = COALESCE(phone_verified_at, NOW()) WHERE id = ?', [$userId]);
            AuditLogger::log($userId, 'customer', 'customer_login_phone');
        }

        $session = Auth::createSession($userId, 'phone_otp');
        $isAdminUser = $user !== null && in_array((int)$user['role_id'], [1, 2], true)
            && Database::fetchOne('SELECT id FROM admins WHERE user_id = ? LIMIT 1', [$userId]) !== null;
        Response::success([
            'csrf_token' => $session['csrf_token'],
            'redirect' => $isAdminUser ? '/admin/' : '/dashboard/',
        ], 'Authenticated successfully.');
    }

    // --- Google OAuth Start ---
    if ($route === 'auth/google/url' && $method === 'GET') {
        if (!GoogleOAuthService::isConfigured()) {
            Response::error(
                'Google Sign-In is not configured in .env (GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET / GOOGLE_REDIRECT_URI).',
                503,
                'GOOGLE_NOT_CONFIGURED'
            );
        }
        Auth::startHardenedPhpSession();
        $mode = (($_GET['mode'] ?? 'login') === 'register') ? 'register' : 'login';
        $fingerprint = Security::sanitizeText((string)($_GET['fp'] ?? ''), 128);
        $state = bin2hex(random_bytes(24));
        $nonce = bin2hex(random_bytes(24));

        $txPayload = [
            'state' => $state,
            'nonce' => $nonce,
            'expires_at' => time() + 600,
            'mode' => $mode,
            'fp' => $fingerprint,
        ];
        $_SESSION['google_oauth'] = $txPayload;
        Auth::setSignedOAuthCookie($txPayload, 600);
        Response::success(['url' => GoogleOAuthService::getAuthorizationUrl($state, $nonce)]);
    }

    // --- Google OAuth Callback ---
    if ($route === 'auth/google/callback' && $method === 'GET') {
        Auth::startHardenedPhpSession();
        $sessionMeta = is_array($_SESSION['google_oauth'] ?? null) ? $_SESSION['google_oauth'] : null;
        $cookieMeta = Auth::readAndClearSignedOAuthCookie();
        $oauthMeta = $sessionMeta ?? ($cookieMeta ?? []);
        $returnPage = (($oauthMeta['mode'] ?? 'login') === 'register') ? 'register.html' : 'login.html';

        $redirectErr = static function (string $code, string $reason = '') use ($returnPage): void {
            $loc = '/' . $returnPage . '?error=' . rawurlencode($code);
            if ($reason !== '') {
                $loc .= '&reason=' . rawurlencode($reason);
            }
            header('Location: ' . $loc);
            exit;
        };

        if (!GoogleOAuthService::isConfigured()) {
            $redirectErr('google_not_configured');
        }

        // Consume session state immediately
        unset($_SESSION['google_oauth']);

        // Handle user cancellation or upstream provider error before validating code
        if (isset($_GET['error']) && $_GET['error'] !== '') {
            $errParam = Security::sanitizeText((string)$_GET['error'], 64);
            AuditLogger::log(null, 'anonymous', 'google_oauth_cancelled', 'oauth', $errParam);
            $redirectErr($errParam === 'access_denied' ? 'google_cancelled' : 'google_auth_failed', $errParam);
        }

        $state = (string)($_GET['state'] ?? '');
        $code = (string)($_GET['code'] ?? '');
        $expectedState = (string)($oauthMeta['state'] ?? '');
        $expectedNonce = (string)($oauthMeta['nonce'] ?? '');
        $expiresAt = (int)($oauthMeta['expires_at'] ?? 0);
        $fingerprint = Security::sanitizeText((string)($oauthMeta['fp'] ?? ''), 128);

        if ($code === '' || $expectedState === '' || $state === '' || !hash_equals($expectedState, $state) || $expiresAt < time()) {
            AuditLogger::log(null, 'anonymous', 'google_oauth_state_invalid');
            $redirectErr('google_state_invalid');
        }

        // Replay guard in DB so signed cookie state is strictly single-use
        try {
            $txKey = 'oauth_tx_' . hash('sha256', $state);
            $usedTx = Database::fetchOne('SELECT id FROM rate_limits WHERE rate_key = ? LIMIT 1', [$txKey]);
            if ($usedTx !== null) {
                AuditLogger::log(null, 'anonymous', 'google_oauth_replay_blocked');
                $redirectErr('google_state_invalid');
            }
            Database::execute(
                'INSERT INTO rate_limits (rate_key, hit_count, window_expires_at) VALUES (?, 1, DATE_ADD(NOW(), INTERVAL 600 SECOND))',
                [$txKey]
            );
        } catch (Throwable) {
        }

        try {
            $profile = GoogleOAuthService::exchangeCodeForProfile($code, $expectedNonce);
        } catch (GoogleOAuthException $e) {
            AuditLogger::log(null, 'anonymous', 'google_oauth_exchange_failed', 'oauth', $e->getErrorCode());
            $redirectErr($e->getErrorCode());
        }

        $userId = null;
        $hasOAuthTable = hv_oauth_table_ready();

        try {
            // 1. Primary lookup: existing linked identity in oauth_accounts (when migrated)
            $linked = $hasOAuthTable ? Database::fetchOne(
                'SELECT oa.id AS oauth_id, u.id AS user_id, u.role_id, u.account_status
                 FROM oauth_accounts oa
                 INNER JOIN users u ON u.id = oa.user_id
                 WHERE oa.provider = "google" AND oa.provider_user_id = ?
                 LIMIT 1',
                [$profile['sub']]
            ) : null;

            if ($linked !== null) {
                if (in_array((int)$linked['role_id'], [1, 2], true)) {
                    $redirectErr('google_admin_blocked');
                }
                if ($linked['account_status'] !== 'active') {
                    $redirectErr('account_inactive');
                }
                $userId = (int)$linked['user_id'];
                Database::execute(
                    'UPDATE oauth_accounts SET email = ?, email_verified = 1, full_name = ?, avatar_url = ?, last_login_at = NOW() WHERE id = ?',
                    [$profile['email'], $profile['name'], $profile['picture'], (int)$linked['oauth_id']]
                );
                Database::execute(
                    'UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()), avatar_url = COALESCE(avatar_url, ?) WHERE id = ?',
                    [$profile['picture'], $userId]
                );
                AuditLogger::log($userId, 'customer', 'customer_login_google');
            } else {
                // 2. Fallback lookup: legacy users.google_sub -> backfill oauth_accounts if available
                $legacyUser = Database::fetchOne('SELECT * FROM users WHERE google_sub = ? LIMIT 1', [$profile['sub']]);
                if ($legacyUser !== null) {
                    if (in_array((int)$legacyUser['role_id'], [1, 2], true)) {
                        $redirectErr('google_admin_blocked');
                    }
                    if ($legacyUser['account_status'] !== 'active') {
                        $redirectErr('account_inactive');
                    }
                    $userId = (int)$legacyUser['id'];
                    if ($hasOAuthTable) {
                        Database::execute(
                            'INSERT INTO oauth_accounts (user_id, provider, provider_user_id, email, email_verified, full_name, avatar_url, last_login_at)
                             VALUES (?, "google", ?, ?, 1, ?, ?, NOW())
                             ON DUPLICATE KEY UPDATE email = VALUES(email), full_name = VALUES(full_name), avatar_url = VALUES(avatar_url), last_login_at = NOW()',
                            [$userId, $profile['sub'], $profile['email'], $profile['name'], $profile['picture']]
                        );
                    }
                    Database::execute(
                        'UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()), avatar_url = COALESCE(avatar_url, ?) WHERE id = ?',
                        [$profile['picture'], $userId]
                    );
                    AuditLogger::log($userId, 'customer', 'customer_login_google');
                } else {
                    // 3. Verified-email conflict/linking lookup
                    $existing = Database::fetchOne('SELECT * FROM users WHERE email = ? LIMIT 1', [$profile['email']]);
                    if ($existing !== null) {
                        if (in_array((int)$existing['role_id'], [1, 2], true)) {
                            AuditLogger::log((int)$existing['id'], 'anonymous', 'google_admin_link_blocked');
                            $redirectErr('google_admin_blocked');
                        }
                        if ($existing['account_status'] !== 'active') {
                            $redirectErr('account_inactive');
                        }
                        $existingOauth = $hasOAuthTable ? Database::fetchOne(
                            'SELECT provider_user_id FROM oauth_accounts WHERE user_id = ? AND provider = "google" LIMIT 1',
                            [(int)$existing['id']]
                        ) : null;
                        if (($existingOauth !== null && $existingOauth['provider_user_id'] !== $profile['sub'])
                            || (!empty($existing['google_sub']) && $existing['google_sub'] !== $profile['sub'])) {
                            AuditLogger::log((int)$existing['id'], 'customer', 'google_account_conflict');
                            $redirectErr('google_account_conflict');
                        }
                        if (!empty($existing['password_hash']) && empty($existing['email_verified_at'])) {
                            AuditLogger::log((int)$existing['id'], 'customer', 'google_unverified_target_blocked');
                            $redirectErr('google_account_conflict');
                        }

                        $userId = (int)$existing['id'];
                        if ($hasOAuthTable) {
                            Database::execute(
                                'INSERT INTO oauth_accounts (user_id, provider, provider_user_id, email, email_verified, full_name, avatar_url, last_login_at)
                                 VALUES (?, "google", ?, ?, 1, ?, ?, NOW())',
                                [$userId, $profile['sub'], $profile['email'], $profile['name'], $profile['picture']]
                            );
                        }
                        Database::execute(
                            'UPDATE users SET google_sub = COALESCE(google_sub, ?), email_verified_at = COALESCE(email_verified_at, NOW()), avatar_url = COALESCE(avatar_url, ?) WHERE id = ?',
                            [$profile['sub'], $profile['picture'], $userId]
                        );
                        AuditLogger::log($userId, 'customer', 'customer_linked_google', 'user', (string)$userId);
                    } else {
                        // 4. Create new customer account + oauth_accounts record atomically
                        $pdo = Database::getConnection();
                        $pdo->beginTransaction();
                        try {
                            $userId = Database::insert(
                                'INSERT INTO users (uuid, role_id, full_name, email, email_verified_at, google_sub, avatar_url, device_fingerprint_hash, signup_ip)
                                 VALUES (?, 3, ?, ?, NOW(), ?, ?, ?, ?)',
                                [
                                    Security::uuidv4(),
                                    $profile['name'],
                                    $profile['email'],
                                    $profile['sub'],
                                    $profile['picture'],
                                    $fingerprint !== '' ? $fingerprint : null,
                                    Security::getClientIp(),
                                ]
                            );
                            if ($hasOAuthTable) {
                                Database::execute(
                                    'INSERT INTO oauth_accounts (user_id, provider, provider_user_id, email, email_verified, full_name, avatar_url, last_login_at)
                                     VALUES (?, "google", ?, ?, 1, ?, ?, NOW())',
                                    [$userId, $profile['sub'], $profile['email'], $profile['name'], $profile['picture']]
                                );
                            }
                            $pdo->commit();
                        } catch (Throwable $txErr) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            throw $txErr;
                        }
                        AuditLogger::log($userId, 'customer', 'customer_registered_google', 'user', (string)$userId);
                    }
                }
            }
        } catch (Throwable $dbErr) {
            error_log('[HARSHVIK OAuth] Database resolution error: ' . $dbErr->getMessage());
            $redirectErr('google_server_error');
        }

        Auth::regeneratePhpSession();
        Auth::createSession($userId, 'google_oauth');
        header('Location: /dashboard/');
        exit;
    }

    // --- Super Admin One-Time Setup Status & Initialization (No hardcoded password in Git) ---
    if ($route === 'auth/admin/status' && $method === 'GET') {
        $admin = Database::fetchOne(
            'SELECT u.password_hash FROM admins adm INNER JOIN users u ON u.id = adm.user_id WHERE adm.admin_level = "super_admin" LIMIT 1'
        );
        Response::success(['initialized' => $admin !== null && !empty($admin['password_hash'])]);
    }

    if ($route === 'auth/admin/initialize' && $method === 'POST') {
        $ip = Security::getClientIp();
        Security::enforceRateLimit('admin_init_' . $ip, 5, 900);

        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        $appKey = $config['app']['key'];
        if ($appKey === '' || $appKey === 'change-this-fallback-dev-key-in-env' || strlen($appKey) < 24) {
            Response::error('Configure a strong APP_KEY (>= 24 chars) in server .env before initializing Super Admin.', 503, 'APP_KEY_NOT_SET');
        }

        $admin = Database::fetchOne(
            'SELECT u.id, u.password_hash FROM admins adm INNER JOIN users u ON u.id = adm.user_id WHERE adm.admin_level = "super_admin" LIMIT 1'
        );
        if ($admin === null) {
            Response::error('Seeded Super Admin record not found. Import database/seed.sql first.', 404, 'ADMIN_MISSING');
        }
        if (!empty($admin['password_hash'])) {
            Response::error('Super Admin password is already initialized.', 403, 'ALREADY_INITIALIZED');
        }

        $body = Security::readJsonBody();
        $setupKey = (string)($body['setup_key'] ?? '');
        $newPassword = (string)($body['password'] ?? '');

        if (!hash_equals($appKey, $setupKey)) {
            AuditLogger::log(null, 'anonymous', 'admin_init_invalid_key');
            Response::error('Invalid Server APP_KEY.', 403, 'INVALID_SETUP_KEY');
        }
        if (strlen($newPassword) < 12) {
            Response::error('Password must be at least 12 characters long.', 422, 'WEAK_PASSWORD');
        }

        Database::execute(
            'UPDATE users SET password_hash = ? WHERE id = ?',
            [Security::hashPassword($newPassword), (int)$admin['id']]
        );
        AuditLogger::log((int)$admin['id'], 'super_admin', 'super_admin_password_initialized');
        Response::success(null, 'Super Admin password initialized. You can now sign in.');
    }

    // --- Separate Administrator Login ---
    if ($route === 'auth/admin/login' && $method === 'POST') {
        $ip = Security::getClientIp();
        Security::enforceRateLimit('admin_login_' . $ip, 6, 900);

        $body = Security::readJsonBody();
        $identifier = trim((string)($body['identifier'] ?? ''));
        $password = (string)($body['password'] ?? '');

        if ($identifier === '' || $password === '') {
            Response::error('Admin username/email and password are required.', 422, 'INVALID_CREDENTIALS');
        }

        $admin = Database::fetchOne(
            'SELECT u.*, r.slug AS role_slug, adm.id AS admin_record_id, adm.admin_level
             FROM admins adm
             INNER JOIN users u ON u.id = adm.user_id
             INNER JOIN user_roles r ON r.id = u.role_id
             WHERE (adm.admin_username = ? OR u.email = ?) AND r.slug IN ("super_admin", "admin")
             LIMIT 1',
            [$identifier, $identifier]
        );

        if ($admin === null || empty($admin['password_hash']) || !Security::verifyPassword($password, $admin['password_hash'])) {
            AuditLogger::log(null, 'anonymous', 'admin_login_failed', 'admin', $identifier);
            Response::error('Invalid administrator credentials.', 401, 'ADMIN_AUTH_FAILED');
        }

        if ($admin['account_status'] !== 'active') {
            Response::error('Administrator account is disabled.', 403, 'ACCOUNT_INACTIVE');
        }

        $session = Auth::createSession((int)$admin['id'], 'admin_password');
        AuditLogger::log((int)$admin['id'], $admin['role_slug'], 'admin_login_success');
        Response::success([
            'csrf_token' => $session['csrf_token'],
            'admin_level' => $admin['admin_level'],
            'redirect' => '/admin/',
        ], 'Administrator authenticated.');
    }

    // --- Auth Provider Status (for UI) ---
    if ($route === 'auth/providers' && $method === 'GET') {
        require_once dirname(__DIR__) . '/config/config.php';
        $config = hv_config();
        Response::success([
            'google_configured' => GoogleOAuthService::isConfigured(),
            'gemini_configured' => GeminiService::isConfigured(),
            'sms_configured' => SmsOtpService::isConfigured($config['sms']),
            'sms_provider' => $config['sms']['provider'],
            'razorpay_configured' => RazorpayService::isConfigured(),
        ]);
    }

    return false;
}

function hv_oauth_table_ready(): bool
{
    try {
        return Database::fetchOne('SHOW TABLES LIKE "oauth_accounts"') !== null;
    } catch (Throwable) {
        return false;
    }
}
