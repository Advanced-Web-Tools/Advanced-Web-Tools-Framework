<?php

namespace dbms\provider\sqlite;

use dbms\exceptions\ProviderException;
use dbms\provider\sql\PdoAdapterFactory;
use dbms\query\LikePattern;
use PDO;
use Pdo\Sqlite;

class SqliteAdapterFactory extends PdoAdapterFactory implements ISqliteAdapterFactory
{
    protected function driver(): string
    {
        return 'sqlite';
    }

    protected function dsn(array $options): string
    {
        $path = $options['path'] ?? null;
        if (!is_string($path) || $path === '' || str_contains($path, "\0")) {
            throw new ProviderException('Provide a SQLite path or DSN.');
        }
        return 'sqlite:' . $path;
    }

    protected function configurePdo(PDO $pdo): void
    {
        $pdo->exec('PRAGMA foreign_keys = ON');
        $matcher = LikePattern::matches(...);
        $registered = $pdo instanceof Sqlite
            ? $pdo->createFunction('awt_dbms_like', $matcher, 2, Sqlite::DETERMINISTIC)
            : $pdo->sqliteCreateFunction('awt_dbms_like', $matcher, 2, PDO::SQLITE_DETERMINISTIC);
        if (!$registered) {
            throw new ProviderException('Unable to register the SQLite LIKE implementation.');
        }
    }
}
