<?php
/**
 * HARSHVIK AI - TEMPORARY SECURE DATABASE DIAGNOSTIC ENDPOINT
 *
 * Protected by a temporary access token.
 * NEVER outputs passwords, usernames, DB names, host strings, or .env values.
 * Performs a read-only PDO connection check without modifying the database.
 * DELETE THIS FILE IMMEDIATELY AFTER DEBUGGING IS COMPLETE.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

const HV_DIAG_TEMP_TOKEN = '47bc56af3c734276e17449155f4840ad490a693940246fcb';

$providedToken = (string)($_SERVER['HTTP_X_DIAG_TOKEN'] ?? ($_GET['token'] ?? ''));
if ($providedToken === '' || !hash_equals(HV_DIAG_TEMP_TOKEN, $providedToken)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'Forbidden: invalid or missing diagnostic token.',
    ]);
    exit;
}

require_once dirname(__DIR__) . '/config/config.php';
$config = hv_config();
$meta = hv_env_meta();
$dotenv = $GLOBALS['__hv_dotenv'] ?? [];

$dbKeys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'];
$keyPresence = [];
foreach ($dbKeys as $k) {
    $inDotenv = array_key_exists($k, $dotenv);
    $val = hv_env($k, '');
    $keyPresence[$k] = [
        'present_in_dotenv' => $inDotenv,
        'non_empty_loaded' => ($val !== ''),
        'length' => strlen($val),
        'host_env_pre_existed' => !empty($meta['host_pre_existing_keys'][$k]),
    ];
}

// Also report if fallback defaults are active (which commonly triggers MySQL 1045 on Hostinger)
$db = $config['db'];
$usingDefaultUser = ($db['user'] === 'root');
$usingEmptyPass = ($db['pass'] === '');
$usingDefaultName = ($db['name'] === 'harshvik_ai');

$pdoResult = [
    'connected' => false,
    'sqlstate' => null,
    'mysql_error_code' => null,
    'sanitized_error' => null,
];

try {
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $db['host'],
        $db['port'],
        $db['name'],
        $db['charset']
    );
    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $pdoResult['connected'] = true;
    $pdo = null;
} catch (PDOException $e) {
    $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
    $driverCode = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : null;
    $rawMsg = $e->getMessage();

    // Strip any username/host/database literals from PDO error message before returning
    $sanitized = preg_replace("/'[^']*'@'[^']*'/u", "'[REDACTED_USER]'@'[REDACTED_HOST]'", $rawMsg);
    if ($db['user'] !== '') {
        $sanitized = str_replace($db['user'], '[REDACTED_USER]', (string)$sanitized);
    }
    if ($db['name'] !== '') {
        $sanitized = str_replace($db['name'], '[REDACTED_DB]', (string)$sanitized);
    }
    if ($db['host'] !== '') {
        $sanitized = str_replace($db['host'], '[REDACTED_HOST]', (string)$sanitized);
    }

    $pdoResult['sqlstate'] = $sqlState;
    $pdoResult['mysql_error_code'] = $driverCode;
    $pdoResult['sanitized_error'] = $sanitized;
}

echo json_encode([
    'success' => true,
    'php_version' => PHP_VERSION,
    'pdo_mysql_loaded' => extension_loaded('pdo_mysql'),
    'root_path_structure_valid' => is_dir(ROOT_PATH . '/config') && is_dir(ROOT_PATH . '/api'),
    'env_file' => [
        'exists' => (bool)($meta['env_file_exists'] ?? false),
        'readable' => (bool)($meta['env_file_readable'] ?? false),
        'had_utf8_bom' => (bool)($meta['had_utf8_bom'] ?? false),
    ],
    'fallback_defaults_active' => [
        'using_default_root_user' => $usingDefaultUser,
        'using_empty_password' => $usingEmptyPass,
        'using_default_db_name' => $usingDefaultName,
        'db_host_is_localhost' => ($db['host'] === 'localhost'),
        'db_host_is_loopback_ip' => ($db['host'] === '127.0.0.1'),
    ],
    'db_keys' => $keyPresence,
    'pdo_test' => $pdoResult,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
