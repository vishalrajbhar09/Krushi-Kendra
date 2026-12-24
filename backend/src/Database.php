<?php

declare(strict_types=1);

namespace KrushiKendra;

use PDO;
use PDOException;
use Throwable;

/**
 * Pure-PDO MySQL/MariaDB connection and ACID transaction helper with deadlock retry.
 */
final class Database
{
    private ?PDO $pdo = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $this->config->dbHost,
            $this->config->dbPort,
            $this->config->dbName,
        );

        $this->pdo = new PDO($dsn, $this->config->dbUser, $this->config->dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'",
        ]);

        return $this->pdo;
    }

    /**
     * Executes $fn inside an InnoDB transaction; retries deadlock (1213 / 40001) up to 2x with jitter.
     *
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        return self::runTransaction($this->pdo(), $fn);
    }

    /**
     * Static transaction runner for domain services receiving PDO directly.
     *
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
    public static function runTransaction(PDO $pdo, callable $fn): mixed
    {
        if ($pdo->inTransaction()) {
            return $fn($pdo);
        }

        $maxAttempts = 3;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $pdo->beginTransaction();
                $result = $fn($pdo);
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
                return $result;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $isDeadlock = $e instanceof PDOException
                    && (((int) ($e->errorInfo[1] ?? 0) === 1213) || $e->getCode() === '40001');

                if ($isDeadlock && $attempt < $maxAttempts) {
                    usleep(random_int(10_000, 50_000));
                    continue;
                }

                throw $e;
            }
        }

        throw new AppException('transaction_failed', 'Transaction failed after retries', 500, true);
    }
}
