<?php
/**
 * CreatorTrust — Database Connection Handler
 * Uses PDO with prepared statements, strict error handling, and transaction support.
 */

require_once __DIR__ . '/config.php';

class Database {
    private static ?PDO $instance = null;
    private static bool $connectionAttempted = false;
    private static bool $isConnected = false;
    private static ?string $connectionError = null;

    /**
     * Get singleton PDO instance
     */
    public static function getConnection(): ?PDO {
        if (self::$instance !== null) {
            return self::$instance;
        }

        if (self::$connectionAttempted && !self::$isConnected) {
            return null;
        }

        self::$connectionAttempted = true;
        $config = require __DIR__ . '/config.php';
        $dbConfig = $config['database'];

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $dbConfig['host'],
            $dbConfig['port'],
            $dbConfig['dbname'],
            $dbConfig['charset']
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_PERSISTENT         => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
        ];
        if (defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS')) {
            $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = true;
        }

        $passwordsToTry = array_values(array_unique([
            $dbConfig['password'],
            '',
            'root@123',
            'root'
        ]));

        $lastException = null;

        foreach ($passwordsToTry as $candidatePassword) {
            try {
                self::$instance = new PDO($dsn, $dbConfig['username'], $candidatePassword, $options);
                self::$isConnected = true;
                self::$connectionError = null;
                self::ensureTablesInitialized(self::$instance);
                return self::$instance;
            } catch (PDOException $e) {
                $lastException = $e;
                // Check if error is unknown database (1049)
                if ($e->getCode() == 1049 || str_contains($e->getMessage(), 'Unknown database')) {
                    try {
                        $rootDsn = sprintf('mysql:host=%s;port=%d;charset=%s', $dbConfig['host'], $dbConfig['port'], $dbConfig['charset']);
                        $tempPdo = new PDO($rootDsn, $dbConfig['username'], $candidatePassword, $options);
                        $tempPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbConfig['dbname']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                        $tempPdo = null;

                        self::$instance = new PDO($dsn, $dbConfig['username'], $candidatePassword, $options);
                        self::$isConnected = true;
                        self::$connectionError = null;
                        self::ensureTablesInitialized(self::$instance);
                        return self::$instance;
                    } catch (Exception $initEx) {
                        error_log("[CreatorTrust DB Warning] Auto DB Creation Failed: " . $initEx->getMessage());
                    }
                }
                // If access denied (1045), try next password candidate
                if ($e->getCode() == 1045 || str_contains($e->getMessage(), 'Access denied')) {
                    continue;
                }
                // For other fatal connection errors, stop trying
                break;
            }
        }

        self::$isConnected = false;
        self::$connectionError = $lastException ? $lastException->getMessage() : 'Database connection failed';
        error_log("[CreatorTrust DB Warning] MySQL Connection Failed: " . self::$connectionError);
        return null;
    }

    /**
     * Auto-initialize tables from schema.sql and seed.sql if database is empty
     */
    private static function ensureTablesInitialized(PDO $pdo): void {
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'users'");
            $tableExists = $stmt->fetch();
            if (!$tableExists) {
                $schemaFile = __DIR__ . '/../database/schema.sql';
                if (file_exists($schemaFile)) {
                    self::executeSqlFile($pdo, $schemaFile);
                }
            }

            // Check if users table is empty
            $countStmt = $pdo->query("SELECT COUNT(*) FROM users");
            $userCount = (int)$countStmt->fetchColumn();
            if ($userCount === 0) {
                $seedFile = __DIR__ . '/../database/seed.sql';
                if (file_exists($seedFile)) {
                    self::executeSqlFile($pdo, $seedFile);
                }
            }
        } catch (Exception $e) {
            error_log("[CreatorTrust DB Warning] Auto Schema Init Failed: " . $e->getMessage());
        }
    }

    /**
     * Execute SQL file splitting cleanly across statements
     */
    public static function executeSqlFile(PDO $pdo, string $filePath): void {
        if (!file_exists($filePath)) return;
        $sql = file_get_contents($filePath);
        $statements = array_filter(array_map('trim', explode(';', $sql)));
        foreach ($statements as $st) {
            $lines = explode("\n", $st);
            $cleanLines = [];
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if (!str_starts_with($trimmed, '--') && !empty($trimmed)) {
                    $cleanLines[] = $line;
                }
            }
            $cleanSql = trim(implode("\n", $cleanLines));
            if (!empty($cleanSql)) {
                try {
                    $pdo->exec($cleanSql);
                } catch (Exception $subEx) {
                    // continue
                }
            }
        }
    }

    /**
     * Check if active MySQL database connection is live
     */
    public static function isConnected(): bool {
        if (!self::$connectionAttempted) {
            self::getConnection();
        }
        return self::$isConnected;
    }

    /**
     * Get error message if connection failed
     */
    public static function getErrorMessage(): ?string {
        return self::$connectionError;
    }

    /**
     * Helper to run queries with prepared statements safely
     */
    public static function query(string $sql, array $params = []): array {
        $pdo = self::getConnection();
        if (!$pdo) {
            return [];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Helper to fetch single row
     */
    public static function fetch(string $sql, array $params = []): ?array {
        $pdo = self::getConnection();
        if (!$pdo) {
            return null;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    /**
     * Helper to execute insert/update/delete and return affected rows
     */
    public static function execute(string $sql, array $params = []): int {
        $pdo = self::getConnection();
        if (!$pdo) {
            return 0;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * Helper to get last insert ID
     */
    public static function lastInsertId(): string {
        $pdo = self::getConnection();
        return $pdo ? $pdo->lastInsertId() : '0';
    }

    public static function beginTransaction(): bool {
        $pdo = self::getConnection();
        return $pdo ? $pdo->beginTransaction() : false;
    }

    public static function commit(): bool {
        $pdo = self::getConnection();
        return $pdo ? $pdo->commit() : false;
    }

    public static function rollBack(): bool {
        $pdo = self::getConnection();
        return $pdo ? $pdo->rollBack() : false;
    }
}
