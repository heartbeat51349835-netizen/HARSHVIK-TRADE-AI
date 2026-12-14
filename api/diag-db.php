<?php
/**
 * HARSHVIK AI - TEMPORARY SECURE DATABASE DIAGNOSTIC ENDPOINT
 *
 * Protected by a temporary access token.
 * NEVER outputs passwords, usernames, DB names, host strings, or .env values.
 * Performs read-only PDO & mysqli connection checks without modifying the database.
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

if (($_GET['check'] ?? '') === 'gemini') {
    require_once ROOT_PATH . '/core/Database.php';
    require_once ROOT_PATH . '/core/Response.php';
    require_once ROOT_PATH . '/core/Security.php';
    require_once ROOT_PATH . '/services/GeminiService.php';
    $diagResult = GeminiService::runLiveDiagnostic(ROOT_PATH . '/assets/images/ai-vision-scan.jpg');
    echo json_encode($diagResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

$dotenv = $GLOBALS['__hv_dotenv'] ?? [];
$db = $config['db'];

$redactError = static function (string $rawMsg, string $host) use ($db): string {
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
    if ($db['pass'] !== '') {
        $sanitized = str_replace($db['pass'], '[REDACTED_PASS]', (string)$sanitized);
    }
    return (string)$sanitized;
};

// 1. Inspect .env file fingerprint, duplicate keys, and raw vs parsed DB_PASS length (in memory only)
$envScope = (string)($meta['env_file_scope'] ?? 'none');
$envPath = ($envScope === 'parent')
    ? dirname(ROOT_PATH) . DIRECTORY_SEPARATOR . '.env'
    : ROOT_PATH . DIRECTORY_SEPARATOR . '.env';
$realRoot = realpath(ROOT_PATH) ?: ROOT_PATH;
$rootSegments = array_values(array_filter(explode(DIRECTORY_SEPARATOR, str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $realRoot))));
$rootPathTail = implode('/', array_slice($rootSegments, -2));

$envSizeBytes = null;
$envModifiedUtc = null;
$dbKeyOccurrences = ['DB_HOST' => 0, 'DB_PORT' => 0, 'DB_NAME' => 0, 'DB_USER' => 0, 'DB_PASS' => 0];
$rawPassInspect = [
    'raw_value_length' => null,
    'parsed_value_length' => strlen($db['pass']),
    'trim_or_quotes_altered_length' => null,
    'raw_started_with_quote' => false,
    'raw_ended_with_quote' => false,
    'raw_had_leading_or_trailing_space' => false,
];

if (is_file($envPath) && is_readable($envPath)) {
    $sz = @filesize($envPath);
    $mt = @filemtime($envPath);
    $envSizeBytes = $sz !== false ? (int)$sz : null;
    $envModifiedUtc = $mt !== false ? gmdate('Y-m-d H:i:s', $mt) . ' UTC' : null;

    $rawContent = @file_get_contents($envPath);
    if ($rawContent !== false) {
        if (str_starts_with($rawContent, "\xEF\xBB\xBF")) {
            $rawContent = substr($rawContent, 3);
        }
        $lines = preg_split("/\r\n|\n|\r/", $rawContent) ?: [];
        foreach ($lines as $line) {
            $trimmedLine = trim($line);
            if ($trimmedLine === '' || str_starts_with($trimmedLine, '#')) {
                continue;
            }
            if (str_starts_with($trimmedLine, 'export ')) {
                $trimmedLine = trim(substr($trimmedLine, 7));
            }
            $eqPos = strpos($trimmedLine, '=');
            if ($eqPos === false) {
                continue;
            }
            $k = trim(substr($trimmedLine, 0, $eqPos));
            if (array_key_exists($k, $dbKeyOccurrences)) {
                $dbKeyOccurrences[$k]++;
            }
            if ($k === 'DB_PASS') {
                // Compare un-trimmed raw value after '=' against parsed $db['pass']
                $eqInOrig = strpos($line, '=');
                $rawAfterEq = $eqInOrig !== false ? substr($line, $eqInOrig + 1) : '';
                $rawLen = strlen($rawAfterEq);
                $rawTrimmed = trim($rawAfterEq);
                $rawPassInspect['raw_value_length'] = $rawLen;
                $rawPassInspect['trim_or_quotes_altered_length'] = ($rawLen !== strlen($db['pass']));
                $rawPassInspect['raw_started_with_quote'] = ($rawTrimmed !== '' && ($rawTrimmed[0] === '"' || $rawTrimmed[0] === "'"));
                $rawPassInspect['raw_ended_with_quote'] = ($rawTrimmed !== '' && (str_ends_with($rawTrimmed, '"') || str_ends_with($rawTrimmed, "'")));
                $rawPassInspect['raw_had_leading_or_trailing_space'] = ($rawLen !== strlen($rawTrimmed));
            }
        }
    }
}

$duplicateDbKeys = array_filter($dbKeyOccurrences, static fn(int $cnt): bool => $cnt > 1);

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
        'occurrences_in_dotenv' => $dbKeyOccurrences[$k],
        'host_env_pre_existed' => !empty($meta['host_pre_existing_keys'][$k]),
    ];
}

// 2. Read-only PDO tests
$runPdoTest = static function (string $host, bool $includeDbName) use ($db, $redactError): array {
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
        $res['sqlstate'] = (string)($e->errorInfo[0] ?? $e->getCode());
        $res['mysql_error_code'] = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : null;
        $res['sanitized_error'] = $redactError($e->getMessage(), $host);
    }
    return $res;
};

// 3. Read-only mysqli parity test
$runMysqliTest = static function (string $host) use ($db, $redactError): array {
    if (!extension_loaded('mysqli') || !function_exists('mysqli_connect')) {
        return ['extension_loaded' => false];
    }
    mysqli_report(MYSQLI_REPORT_OFF);
    $link = @mysqli_connect($host, $db['user'], $db['pass'], $db['name'], (int)$db['port']);
    if ($link instanceof mysqli) {
        $serverInfo = mysqli_get_server_info($link);
        mysqli_close($link);
        return [
            'extension_loaded' => true,
            'connected' => true,
            'mysql_errno' => 0,
            'server_version' => $serverInfo,
            'sanitized_error' => null,
        ];
    }
    return [
        'extension_loaded' => true,
        'connected' => false,
        'mysql_errno' => mysqli_connect_errno(),
        'sanitized_error' => $redactError((string)mysqli_connect_error(), $host),
    ];
};

$pdoWithDb = $runPdoTest($db['host'], true);
$pdoServerOnly = $runPdoTest($db['host'], false);
$altHost = ($db['host'] === '127.0.0.1') ? 'localhost' : (($db['host'] === 'localhost') ? '127.0.0.1' : null);
$altPdoResult = $altHost !== null ? $runPdoTest($altHost, true) : null;

$mysqliPrimary = $runMysqliTest($db['host']);
$mysqliAlt = $altHost !== null ? $runMysqliTest($altHost) : null;

$userFirstChar = $db['user'] !== '' ? $db['user'][0] : null;
$nameFirstChar = $db['name'] !== '' ? $db['name'][0] : null;
$hostType = ($db['host'] === 'localhost') ? 'localhost' : (($db['host'] === '127.0.0.1') ? '127.0.0.1' : 'custom_hostname');
$defaultSocket = (string)ini_get('pdo_mysql.default_socket');

echo json_encode([
    'success' => true,
    'php_version' => PHP_VERSION,
    'pdo_mysql_loaded' => extension_loaded('pdo_mysql'),
    'pdo_default_socket_configured' => ($defaultSocket !== ''),
    'pdo_default_socket_basename' => $defaultSocket !== '' ? basename($defaultSocket) : null,
    'root_path_structure_valid' => is_dir(ROOT_PATH . '/config') && is_dir(ROOT_PATH . '/api'),
    'root_path_tail' => $rootPathTail,
    'env_file' => [
        'exists' => (bool)($meta['env_file_exists'] ?? false),
        'readable' => (bool)($meta['env_file_readable'] ?? false),
        'scope' => $envScope,
        'had_utf8_bom' => (bool)($meta['had_utf8_bom'] ?? false),
        'size_bytes' => $envSizeBytes,
        'modified_at_utc' => $envModifiedUtc,
        'duplicate_db_keys_detected' => !empty($duplicateDbKeys),
        'missing_required_db_keys' => hv_config_missing_db_keys(),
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
    'db_pass_checks' => array_merge($rawPassInspect, [
        'contains_hash' => str_contains($db['pass'], '#'),
        'contains_dollar' => str_contains($db['pass'], '$'),
        'contains_quote' => (str_contains($db['pass'], '"') || str_contains($db['pass'], "'")),
        'contains_whitespace' => (preg_match('/\s/', $db['pass']) === 1),
    ]),
    'db_host_checks' => [
        'host_type' => $hostType,
        'port' => (string)$db['port'],
    ],
    'db_keys' => $keyPresence,
    'pdo_test_with_dbname' => $pdoWithDb,
    'pdo_test_server_only_no_dbname' => $pdoServerOnly,
    'pdo_test_alternate_loopback_host' => $altPdoResult,
    'mysqli_test_configured_host' => $mysqliPrimary,
    'mysqli_test_alternate_loopback_host' => $mysqliAlt,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
