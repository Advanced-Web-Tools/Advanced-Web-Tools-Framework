<?php

namespace dbms\provider\postgresql;

use dbms\provider\sql\PdoAdapterFactory;
use PDO;

class PostgreSqlAdapterFactory extends PdoAdapterFactory implements IPostgreSqlAdapterFactory
{
    protected function driver(): string
    {
        return 'pgsql';
    }

    protected function dsn(array $options): string
    {
        return $this->serverDsn($options);
    }

    protected function configurePdo(PDO $pdo): void
    {
        $pdo->exec("SET client_encoding TO 'UTF8'");
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }
}
