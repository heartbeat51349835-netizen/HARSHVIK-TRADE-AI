<?php
/**
 * HARSHVIK AI - PDO MySQL Database Singleton
 */

declare(strict_types=1);

class Database
{
    private static ?PDO $instance = null;

    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            if (!extension_loaded('pdo_mysql')) {
                throw new RuntimeException('PHP pdo_mysql extension is not enabled on this server.');
            }

            require_once dirname(__DIR__) . '/config/config.php';
            $missing = hv_config_missing_db_keys();
            if (!empty($missing)) {
                throw new RuntimeException(
                    'Missing required database configuration in .env: ' . implode(', ', $missing)
                );
            }

            $config = hv_config();
            $db = $config['db'];

            // For localhost, MySQL pdo_mysql uses Unix domain socket; for TCP hosts/IPs include port
            if ($db['host'] === 'localhost') {
                $dsn = sprintf(
                    'mysql:host=localhost;dbname=%s;charset=%s',
                    $db['name'],
                    $db['charset']
                );
            } else {
                $dsn = sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                    $db['host'],
                    $db['port'],
                    $db['name'],
                    $db['charset']
                );
            }

            self::$instance = new PDO($dsn, $db['user'], $db['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]);
        }
        return self::$instance;
    }

    public static function ping(): bool
    {
        self::getConnection()->query('SELECT 1');
        return true;
    }

    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function execute(string $sql, array $params = []): int
    {
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public static function insert(string $sql, array $params = []): int
    {
        $pdo = self::getConnection();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$pdo->lastInsertId();
    }
}
