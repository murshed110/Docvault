<?php
declare(strict_types=1);

/**
 * Database - owns the one PDO connection used by the whole application.
 *
 * Usage:  $pdo = Database::connection();
 *         $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id');
 */
final class Database
{
    private static ?PDO $pdo = null;

    private function __construct()
    {
    }

    public static function connection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $file = BASE_PATH . '/config/database.php';
        if (!is_file($file)) {
            throw new RuntimeException('Missing config/database.php. Copy config/database.example.php to config/database.php.');
        }

        $c = require $file;
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $c['host'], $c['dbname'], $c['charset']);

        try {
            self::$pdo = new PDO($dsn, (string) $c['username'], (string) $c['password'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // errors become exceptions
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,                  // real prepared statements
            ]);
        } catch (PDOException $e) {
            // Log the real reason, but never show credentials or hostnames to the visitor.
            error_log('DocVault database connection failed: ' . $e->getMessage());
            throw new RuntimeException('Could not connect to the database.');
        }

        return self::$pdo;
    }
}
