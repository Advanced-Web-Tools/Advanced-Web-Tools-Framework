<?php

namespace database\provider;

use database\exceptions\ProviderException;
use dbms\provider\sql\PdoTransaction;
use PDO;
use PDOException;
use PDOStatement;

/**
 * DatabaseProvider
 *
 * Manages the PDO connection and is the only class allowed to talk to the
 * database directly.  It reuses a single PDO instance stored in the global
 * $shared registry (the same strategy as the original DatabaseManager) so
 * that you never open more connections than necessary across a request.
 *
 * Throws RuntimeException on connection failure instead of calling die(),
 * allowing calling code to handle the error gracefully.
 */
class DatabaseProvider implements \database\interface\ITransactionalProvider
{
    /**
     * @throws ProviderException
     */
    public function __construct(private ?PDO $pdo = null) {}

    private function connection(): PDO
    {
        if ($this->pdo !== null) return $this->pdo;
        global $shared;
        if (!isset($shared['DBEngine']['PDO'])) {
            $sqlite = strtolower(DB_TYPE) === 'sqlite';
            $driver = strtolower(DB_TYPE) === 'postgresql' ? 'pgsql' : DB_TYPE;
            $dsn = $sqlite ? 'sqlite:' . DB_NAME : $driver . ':host=' . DB_HOSTNAME . ';dbname=' . DB_NAME;
            try {
                $pdo = new PDO($dsn, $sqlite ? null : DB_USERNAME, $sqlite ? null : DB_PASSWORD, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_PERSISTENT => !$sqlite,
                ]);
                if ($sqlite) $pdo->exec('PRAGMA foreign_keys = ON');
                $shared['DBEngine']['PDO'] = $pdo;
            } catch (PDOException $e) {
                throw new ProviderException("Default", $e);
            }
        }
        return $this->pdo = $shared['DBEngine']['PDO'];
    }

    /**
     * {@inheritdoc}
     *
     * Nulls, booleans and integers use their PDO types; other scalars use PARAM_STR.
     * @throws ProviderException
     */
    public function execute(string $sql, array $bindings = []): PDOStatement
    {
        $connection = $this->connection();
        $driver = $connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            // Released package hooks use MySQL's duplicate-tolerant insert syntax.
            $sql = preg_replace('/\A(\s*)INSERT\s+IGNORE\s+INTO\b/i', '$1INSERT OR IGNORE INTO', $sql);
        }
        $stmt = $connection->prepare($sql);

        foreach ($bindings as $placeholder => $value) {
            // Framework flags are integer columns, including on PostgreSQL.
            if (is_bool($value) && $driver === 'pgsql') $value = (int) $value;
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($placeholder, $value, $type);
        }

        try {
            $stmt->execute();
        } catch (PDOException $e) {
            $stmt->closeCursor();

            throw new ProviderException("Default", $e);
        }

        return $stmt;
    }

    public function inTransaction(): bool { return $this->connection()->inTransaction(); }

    public function transaction(callable $callback): mixed
    {
        return PdoTransaction::run($this->connection(), $callback);
    }

    public function afterCommit(callable $callback): void
    {
        PdoTransaction::afterCommit($this->connection(), $callback);
    }

    /** {@inheritdoc} */
    public function lastInsertId(): int
    {
        return (int) $this->connection()->lastInsertId();
    }
}
