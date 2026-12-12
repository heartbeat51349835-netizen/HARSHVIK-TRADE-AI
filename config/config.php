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
     * Parse .env file into $_ENV and getenv() if present.
     */
    function hv_load_env(string $envFile): void
    {
        if (!is_file($envFile) || !is_readable($envFile)) {
            return;
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
                $val = substr($val, 1, -1);
            }
            if (!array_key_exists($key, $_ENV)) {
                $_ENV[$key] = $val;
                putenv("$key=$val");
            }
        }
    }
}

if (!function_exists('hv_env')) {
    function hv_env(string $key, string $default = ''): string
    {
        $val = $_ENV[$key] ?? getenv($key);
        return ($val !== false && $val !== null && $val !== '') ? (string)$val : $default;
    }
}

if (!defined('HV_CONFIG_BOOTSTRAPPED')) {
    define('HV_CONFIG_BOOTSTRAPPED', true);
    hv_load_env(ROOT_PATH . DIRECTORY_SEPARATOR . '.env');
    date_default_timezone_set(hv_env('APP_TIMEZONE', 'Asia/Kolkata'));
}

if (!function_exists('hv_config')) {
    /**
     * Return cached platform configuration array safely without re-including config.php.
     */
    function hv_config(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $cached = [
            'app' => [
                'name' => 'HARSHVIK AI',
                'env' => hv_env('APP_ENV', 'production'),
                'url' => rtrim(hv_env('APP_URL', 'http://localhost'), '/'),
                'key' => hv_env('APP_KEY', 'change-this-fallback-dev-key-in-env'),
                'session_lifetime' => (int)hv_env('SESSION_LIFETIME_SECONDS', '86400'),
                'max_upload_bytes' => (int)hv_env('MAX_UPLOAD_BYTES', '8388608'),
            ],
            'db' => [
                'host' => hv_env('DB_HOST', '127.0.0.1'),
                'port' => hv_env('DB_PORT', '3306'),
                'name' => hv_env('DB_NAME', 'harshvik_ai'),
                'user' => hv_env('DB_USER', 'root'),
                'pass' => hv_env('DB_PASS', ''),
                'charset' => 'utf8mb4',
            ],
            'openai' => [
                'api_key' => hv_env('OPENAI_API_KEY', ''),
                'base_url' => rtrim(hv_env('OPENAI_BASE_URL', 'https://api.openai.com/v1'), '/'),
                'default_model' => hv_env('OPENAI_DEFAULT_MODEL', 'gpt-4o'),
            ],
            'google' => [
                'client_id' => hv_env('GOOGLE_CLIENT_ID', ''),
                'client_secret' => hv_env('GOOGLE_CLIENT_SECRET', ''),
                'redirect_uri' => hv_env('GOOGLE_REDIRECT_URI', ''),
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
        ];

        return $cached;
    }
}

return hv_config();
