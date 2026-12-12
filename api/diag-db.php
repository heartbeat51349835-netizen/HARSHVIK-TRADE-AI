<?php
/**
 * HARSHVIK AI - TEMPORARY SECURE DATABASE DIAGNOSTIC ENDPOINT
 *
 * Protected by a temporary access token.
 * NEVER outputs passwords, usernames, DB names, host strings, or .env values.
 * Performs read-only PDO connection checks without modifying the database.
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
        'has_whitespace' => (preg_match('/\s/', $val) === 1),
        'host_env_pre_existed' => !empty($meta['host_pre_existing_keys'][$k]),
    ];
}

$db = $config['db'];

$runPdoTest = static function (string $host, bool $includeDbName) use ($db): array {
    $res = [
        'connected' => false,
        'sqlstate' => null,
        'mysql_error_code' => null,
        'sanitized_error' => null,
        'configured_db_visible' => null,
    ];
    try {
        $dsn = $includeDbName
            ? sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $db['port'], $db['name'], $db['charset'])
            : sprintf('mysql:host=%s;port=%s;charset=%s', $host, $db['port'], $db['charset']);
        $pdo = new PDO($dsn, $db['user'], $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $res['connected'] = true;
        if (!$includeDbName) {
            $dbs = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
            $res['configured_db_visible'] = in_array($db['name'], $dbs ?: [], true);
        }
        $pdo = null;
    } catch (PDOException $e) {
        $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        $driverCode = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : null;
        $rawMsg = $e->getMessage();

        $sanitized = preg_replace("/'[^']*'@'[^']*'/u", "'[REDACTED_USER]'@'[REDACTED_HOST]'", $rawMsg);
        if ($db['user'] !== '') {
            $sanitized = str_replace($db['user'], '[REDACTED_USER]', (string)$sanitized);
        }
        if ($db['name'] !== '') {
            $sanitized = str_replace($db['name'], '[REDACTED_DB]', (string)$sanitized);
        }
        if ($host !== '') {
            $sanitized = str_replace($host, '[REDACTED_HOST]', (string)$sanitized);
        }

        $res['sqlstate'] = $sqlState;
        $res['mysql_error_code'] = $driverCode;
        $res['sanitized_error'] = $sanitized;
    }
    return $res;
};

$pdoWithDb = $runPdoTest($db['host'], true);
$pdoServerOnly = $runPdoTest($db['host'], false);
$altHost = ($db['host'] === '127.0.0.1') ? 'localhost' : (($db['host'] === 'localhost') ? '127.0.0.1' : null);
$altPdoResult = $altHost !== null ? $runPdoTest($altHost, true) : null;

$userFirstChar = $db['user'] !== '' ? $db['user'][0] : null;
$nameFirstChar = $db['name'] !== '' ? $db['name'][0] : null;
$hostType = ($db['host'] === 'localhost') ? 'localhost' : (($db['host'] === '127.0.0.1') ? '127.0.0.1' : 'custom_hostname');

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
    'db_user_checks' => [
        'starts_with_lowercase_u' => ($userFirstChar === 'u'),
        'starts_with_uppercase_u' => ($userFirstChar === 'U'),
        'first_char' => $userFirstChar,
        'length' => strlen($db['user']),
        'contains_underscore' => str_contains($db['user'], '_'),
        'contains_whitespace' => (preg_match('/\s/', $db['user']) === 1),
    ],
    'db_name_checks' => [
        'starts_with_lowercase_u' => ($nameFirstChar === 'u'),
        'first_char' => $nameFirstChar,
        'length' => strlen($db['name']),
        'contains_underscore' => str_contains($db['name'], '_'),
        'contains_whitespace' => (preg_match('/\s/', $db['name']) === 1),
    ],
    'db_pass_checks' => [
        'length' => strlen($db['pass']),
        'contains_hash' => str_contains($db['pass'], '#'),
        'contains_dollar' => str_contains($db['pass'], '$'),
        'contains_quote' => (str_contains($db['pass'], '"') || str_contains($db['pass'], "'")),
        'contains_whitespace' => (preg_match('/\s/', $db['pass']) === 1),
    ],
    'db_host_checks' => [
        'host_type' => $hostType,
        'port' => (string)$db['port'],
    ],
    'db_keys' => $keyPresence,
    'pdo_test_with_dbname' => $pdoWithDb,
    'pdo_test_server_only_no_dbname' => $pdoServerOnly,
    'pdo_test_alternate_loopback_host' => $altPdoResult,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
