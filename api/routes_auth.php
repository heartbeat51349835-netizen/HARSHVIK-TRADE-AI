<?php
/**
 * HARSHVIK AI - Auth REST API Routes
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
        Response::success([
            'authenticated' => true,
            'user' => $user,
            'csrf_token' => $user['csrf_token'],
            'active_subscription' => $sub,
            'feature_statuses' => $features,
            'is_admin' => Auth::isAdmin($user),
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
            Response::error('Phone number is already registered. Please log in instead.', 409, 'PHONE_EXISTS');
        }
        if (in_array($purpose, ['login', 'recovery'], true) && $existing === null) {
            Response::error('No account found with this phone number.', 404, 'PHONE_NOT_FOUND');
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

        if ($purpose === 'register') {
            if ($user !== null) {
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
        Response::success(['csrf_token' => $session['csrf_token'], 'redirect' => '/dashboard/'], 'Authenticated successfully.');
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
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $state = bin2hex(random_bytes(16));
        $_SESSION['google_oauth_state'] = $state;
        Response::success(['url' => GoogleOAuthService::getAuthorizationUrl($state)]);
    }

    // --- Google OAuth Callback ---
    if ($route === 'auth/google/callback' && $method === 'GET') {
        if (!GoogleOAuthService::isConfigured()) {
            header('Location: /login.html?error=google_not_configured');
            exit;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $state = (string)($_GET['state'] ?? '');
        $code = (string)($_GET['code'] ?? '');
        if ($code === '' || empty($_SESSION['google_oauth_state']) || !hash_equals($_SESSION['google_oauth_state'], $state)) {
            header('Location: /login.html?error=google_state_invalid');
            exit;
        }
        unset($_SESSION['google_oauth_state']);

        $profile = GoogleOAuthService::exchangeCodeForProfile($code);

        // Prevent duplicate accounts: match by google_sub OR verified email
        $user = Database::fetchOne(
            'SELECT * FROM users WHERE google_sub = ? OR email = ? LIMIT 1',
            [$profile['sub'], $profile['email']]
        );

        if ($user === null) {
            $userId = Database::insert(
                'INSERT INTO users (uuid, role_id, full_name, email, email_verified_at, google_sub, avatar_url, signup_ip)
                 VALUES (?, 3, ?, ?, NOW(), ?, ?, ?)',
                [
                    Security::uuidv4(),
                    $profile['name'],
                    $profile['email'],
                    $profile['sub'],
                    $profile['picture'],
                    Security::getClientIp(),
                ]
            );
            AuditLogger::log($userId, 'customer', 'customer_registered_google', 'user', (string)$userId);
        } else {
            if ($user['account_status'] !== 'active') {
                header('Location: /login.html?error=account_inactive');
                exit;
            }
            $userId = (int)$user['id'];
            // Link google_sub securely if account existed by verified email
            Database::execute(
                'UPDATE users SET google_sub = COALESCE(google_sub, ?), email_verified_at = COALESCE(email_verified_at, NOW()),
                 avatar_url = COALESCE(avatar_url, ?) WHERE id = ?',
                [$profile['sub'], $profile['picture'], $userId]
            );
            AuditLogger::log($userId, 'customer', 'customer_login_google');
        }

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
            'sms_configured' => SmsOtpService::isConfigured($config['sms']),
            'sms_provider' => $config['sms']['provider'],
            'razorpay_configured' => RazorpayService::isConfigured(),
        ]);
    }

    return false;
}
