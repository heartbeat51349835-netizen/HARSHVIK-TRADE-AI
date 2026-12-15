<?php
/**
 * HARSHVIK AI - Core Configuration Loader
 * Loads .env variables securely without external Composer dependencies.
 * Safe against multiple inclusions via require_once and function_exists guards.
 */

declare(strict_types=1);

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
}
if (!defined('STORAGE_PATH')) {
    define('STORAGE_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'storage');
}
if (!defined('UPLOAD_PATH')) {
    define('UPLOAD_PATH', STORAGE_PATH . DIRECTORY_SEPARATOR . 'uploads');
}
if (!defined('LOG_PATH')) {
    define('LOG_PATH', STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs');
}

if (!function_exists('hv_load_env')) {
    /**
     * Parse .env file into authoritative $__hv_dotenv map, $_ENV, and getenv().
     * Strips UTF-8 BOM, handles quotes cleanly, and prevents stale host env vars
     * from overriding explicit values in .env.
     */
    function hv_load_env(string $envFile, string $scope = 'root'): void
    {
        if (!isset($GLOBALS['__hv_dotenv']) || !is_array($GLOBALS['__hv_dotenv'])) {
            $GLOBALS['__hv_dotenv'] = [];
        }
        if (!isset($GLOBALS['__hv_env_meta']) || !is_array($GLOBALS['__hv_env_meta'])) {
            $GLOBALS['__hv_env_meta'] = [
                'env_file_exists' => false,
                'env_file_readable' => false,
                'env_file_scope' => 'none',
                'had_utf8_bom' => false,
                'host_pre_existing_keys' => [],
                'dotenv_keys' => [],
            ];
        }

        $exists = @is_file($envFile);
        $readable = $exists && @is_readable($envFile);
        $GLOBALS['__hv_env_meta']['env_file_exists'] = $exists;
        $GLOBALS['__hv_env_meta']['env_file_readable'] = $readable;
        $GLOBALS['__hv_env_meta']['env_file_scope'] = $exists ? $scope : 'none';

        if (!$readable) {
            return;
        }

        $rawContent = @file_get_contents($envFile);
        if ($rawContent === false) {
            return;
        }

        // Strip UTF-8 BOM if present (common when created via File Manager / Windows editors)
        if (str_starts_with($rawContent, "\xEF\xBB\xBF")) {
            $rawContent = substr($rawContent, 3);
            $GLOBALS['__hv_env_meta']['had_utf8_bom'] = true;
        }

        $lines = preg_split("/\r\n|\n|\r/", $rawContent);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = trim(substr($trimmed, 7));
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));

            if ($key === '') {
                continue;
            }

            if ((str_starts_with($val, '"') && str_ends_with($val, '"') && strlen($val) >= 2) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'") && strlen($val) >= 2)) {
                $val = substr($val, 1, -1);
            }

            if (array_key_exists($key, $_ENV) || getenv($key) !== false) {
                $GLOBALS['__hv_env_meta']['host_pre_existing_keys'][$key] = true;
            }

            $GLOBALS['__hv_dotenv'][$key] = $val;
            $GLOBALS['__hv_env_meta']['dotenv_keys'][$key] = true;

            // Let explicit .env values take precedence over stale/empty host environment variables
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
            putenv("$key=$val");
        }
    }
}

if (!function_exists('hv_env')) {
    function hv_env(string $key, string $default = ''): string
    {
        if (isset($GLOBALS['__hv_dotenv'][$key]) && $GLOBALS['__hv_dotenv'][$key] !== '') {
            return (string)$GLOBALS['__hv_dotenv'][$key];
        }
        $val = $_ENV[$key] ?? ($_SERVER[$key] ?? getenv($key));
        return ($val !== false && $val !== null && $val !== '') ? (string)$val : $default;
    }
}

if (!function_exists('hv_env_meta')) {
    /**
     * Safe non-secret metadata about .env loading for diagnostics.
     */
    function hv_env_meta(): array
    {
        return $GLOBALS['__hv_env_meta'] ?? [];
    }
}

if (!defined('HV_CONFIG_BOOTSTRAPPED')) {
    define('HV_CONFIG_BOOTSTRAPPED', true);
    $rootEnv = ROOT_PATH . DIRECTORY_SEPARATOR . '.env';
    $parentEnv = dirname(ROOT_PATH) . DIRECTORY_SEPARATOR . '.env';
    if (@is_file($rootEnv)) {
        hv_load_env($rootEnv, 'root');
    } elseif (@is_file($parentEnv)) {
        hv_load_env($parentEnv, 'parent');
    } else {
        hv_load_env($rootEnv, 'none');
    }

    $tz = hv_env('APP_TIMEZONE', 'Asia/Kolkata');
    if (!@date_default_timezone_set($tz)) {
        date_default_timezone_set('Asia/Kolkata');
    }
}

if (!function_exists('hv_config')) {
    /**
     * Return cached platform configuration array safely without re-including config.php.
     * Never falls back to localhost, root, or placeholder DB names in production.
     */
    function hv_config(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $appEnv = strtolower(hv_env('APP_ENV', 'production'));
        $isProduction = ($appEnv === 'production');

        $appUrl = rtrim(hv_env('APP_URL', $isProduction ? '' : 'http://localhost'), '/');
        $googleRedirect = hv_env('GOOGLE_REDIRECT_URI', '');
        if (($googleRedirect === '' || str_contains($googleRedirect, 'yourdomain.com'))
            && $appUrl !== '' && !str_contains($appUrl, 'yourdomain.com') && str_starts_with($appUrl, 'https://')) {
            $googleRedirect = $appUrl . '/api/auth/google/callback';
        }

        $cached = [
            'app' => [
                'name' => 'HARSHVIK GROUP',
                'env' => $appEnv,
                'url' => $appUrl,
                'key' => hv_env('APP_KEY', ''),
                'session_lifetime' => max(300, (int)hv_env('SESSION_LIFETIME_SECONDS', '86400')),
                'max_upload_bytes' => max(1048576, (int)hv_env('MAX_UPLOAD_BYTES', '8388608')),
            ],
            'db' => [
                'host' => hv_env('DB_HOST', $isProduction ? '' : '127.0.0.1'),
                'port' => hv_env('DB_PORT', '3306'),
                'name' => hv_env('DB_NAME', ''),
                'user' => hv_env('DB_USER', ''),
                'pass' => hv_env('DB_PASS', ''),
                'charset' => 'utf8mb4',
            ],
            'openai' => [
                'api_key' => hv_env('OPENAI_API_KEY', ''),
                'base_url' => rtrim(hv_env('OPENAI_BASE_URL', 'https://api.openai.com/v1'), '/'),
                'default_model' => hv_env('OPENAI_DEFAULT_MODEL', 'gpt-4o'),
            ],
            'gemini' => [
                'api_key' => hv_env('GEMINI_API_KEY', ''),
                'base_url' => rtrim(hv_env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'), '/'),
                'default_model' => hv_env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
            ],
            'google' => [
                'client_id' => hv_env('GOOGLE_CLIENT_ID', ''),
                'client_secret' => hv_env('GOOGLE_CLIENT_SECRET', ''),
                'redirect_uri' => $googleRedirect,
            ],
            'sms' => [
                'provider' => hv_env('SMS_PROVIDER', 'none'),
                'api_key' => hv_env('SMS_API_KEY', ''),
                'sender_id' => hv_env('SMS_SENDER_ID', 'HRSHVK'),
                'template_id' => hv_env('SMS_TEMPLATE_ID', ''),
                'mc_customer_id' => hv_env('MESSAGECENTRAL_CUSTOMER_ID', ''),
                'mc_password' => hv_env('MESSAGECENTRAL_PASSWORD', ''),
                'mc_email' => hv_env('MESSAGECENTRAL_EMAIL', ''),
                'mc_base_url' => rtrim(hv_env('MESSAGECENTRAL_BASE_URL', 'https://cpaas.messagecentral.com'), '/'),
                'mc_otp_length' => (int)hv_env('MESSAGECENTRAL_OTP_LENGTH', '6'),
                'expiry_seconds' => (int)hv_env('OTP_EXPIRY_SECONDS', '300'),
                'resend_cooldown' => (int)hv_env('OTP_RESEND_COOLDOWN_SECONDS', '45'),
            ],
            'razorpay' => [
                'key_id' => hv_env('RAZORPAY_KEY_ID', ''),
                'key_secret' => hv_env('RAZORPAY_KEY_SECRET', ''),
                'webhook_secret' => hv_env('RAZORPAY_WEBHOOK_SECRET', ''),
            ],
            'market_data' => [
                'twelve_data_key' => hv_env('TWELVE_DATA_API_KEY', ''),
                'finnhub_key' => hv_env('FINNHUB_API_KEY', ''),
                'trading_economics_key' => hv_env('TRADING_ECONOMICS_KEY', ''),
            ],
            'telegram' => [
                'bot_token' => hv_env('TELEGRAM_BOT_TOKEN', ''),
                'webhook_secret' => hv_env('TELEGRAM_WEBHOOK_SECRET', ''),
                'allowed_chat_ids' => hv_env('TELEGRAM_ALLOWED_CHAT_IDS', ''),
            ],
            'whatsapp' => [
                'api_token' => hv_env('WHATSAPP_API_TOKEN', ''),
                'phone_number_id' => hv_env('WHATSAPP_PHONE_NUMBER_ID', ''),
                'verify_token' => hv_env('WHATSAPP_VERIFY_TOKEN', ''),
                'app_secret' => hv_env('WHATSAPP_APP_SECRET', ''),
                'graph_version' => hv_env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
            ],
            'web_push' => [
                'vapid_public_key' => hv_env('VAPID_PUBLIC_KEY', ''),
                'vapid_private_key' => hv_env('VAPID_PRIVATE_KEY', ''),
                'vapid_subject' => hv_env('VAPID_SUBJECT', ''),
            ],
        ];

        return $cached;
    }
}

if (!function_exists('hv_config_missing_db_keys')) {
    /**
     * Return names of required DB environment variables that are empty/missing.
     */
    function hv_config_missing_db_keys(): array
    {
        $db = hv_config()['db'];
        $required = [
            'DB_HOST' => $db['host'],
            'DB_NAME' => $db['name'],
            'DB_USER' => $db['user'],
            'DB_PASS' => $db['pass'],
        ];
        $missing = [];
        foreach ($required as $envKey => $val) {
            if ($val === '') {
                $missing[] = $envKey;
            }
        }
        return $missing;
    }
}

return hv_config();
