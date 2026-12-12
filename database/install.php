<?php
/**
 * HARSHVIK AI - Database Installer Script
 * Run via CLI: php database/install.php
 * Automatically imports schema.sql and seed.sql into the configured MySQL database.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

require_once dirname(__DIR__) . '/config/config.php';
$config = hv_config();
$db = $config['db'];

try {
    $dsnNoDb = sprintf('mysql:host=%s;port=%s;charset=%s', $db['host'], $db['port'], $db['charset']);
    $pdo = new PDO($dsnNoDb, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    $pdo->exec(sprintf(
        'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        str_replace('`', '', $db['name'])
    ));
    $pdo->exec(sprintf('USE `%s`', str_replace('`', '', $db['name'])));

    $schemaSql = file_get_contents(__DIR__ . '/schema.sql');
    $seedSql = file_get_contents(__DIR__ . '/seed.sql');

    if ($schemaSql === false || $seedSql === false) {
        throw new RuntimeException('Unable to read schema.sql or seed.sql');
    }

    $pdo->exec($schemaSql);
    echo "[OK] Database schema imported successfully.\n";

    $pdo->exec($seedSql);
    echo "[OK] Seed data imported successfully.\n";
    echo "[IMPORTANT] Default Super Admin email: admin@harshvik.ai | Change password immediately after first login.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "[ERROR] " . $e->getMessage() . "\n");
    exit(1);
}
