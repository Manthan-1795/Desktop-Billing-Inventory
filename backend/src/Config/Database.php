<?php

declare(strict_types=1);

namespace App\Config;

use PDO;
use Throwable;

final class Database
{
    private static ?PDO $connection = null;
    private static int $transactionDepth = 0;

    public static function connect(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $host = Env::get('DB_HOST', '127.0.0.1');
        $port = Env::get('DB_PORT', '3306');
        $dbName = Env::get('DB_NAME', '');
        $user = Env::get('DB_USER', 'root');
        $pass = Env::get('DB_PASS', '');
        $charset = Env::get('DB_CHARSET', 'utf8mb4');

        $dsn = sprintf('mysql:host=%s;port=%s;charset=%s', $host, $port, $charset);
        if ($dbName !== '') {
            $dsn .= ';dbname=' . $dbName;
        }

        self::$connection = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);

        return self::$connection;
    }

    /**
     * Reset the cached PDO connection (useful in tests or after config reload).
     */
    public static function disconnect(): void
    {
        self::$connection = null;
        self::$transactionDepth = 0;
    }

    /**
     * Execute a callback inside a database transaction (or SAVEPOINT if nested)
     * with automatic rollback on failure.
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::connect();
        $isRoot = self::$transactionDepth === 0 && !$pdo->inTransaction();
        $savepoint = null;

        if ($isRoot) {
            $pdo->beginTransaction();
        } else {
            $savepoint = 'sp_' . self::$transactionDepth;
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }

        self::$transactionDepth++;

        try {
            $result = $callback($pdo);
            self::$transactionDepth--;

            if ($isRoot && $pdo->inTransaction()) {
                $pdo->commit();
            } elseif ($savepoint !== null && $pdo->inTransaction()) {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return $result;
        } catch (Throwable $e) {
            self::$transactionDepth = max(0, self::$transactionDepth - 1);

            if ($isRoot && $pdo->inTransaction()) {
                $pdo->rollBack();
            } elseif ($savepoint !== null && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            }

            throw $e;
        }
    }
}
