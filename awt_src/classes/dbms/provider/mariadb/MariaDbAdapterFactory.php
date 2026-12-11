<?php

namespace dbms\provider\mariadb;

use dbms\provider\sql\PdoAdapterFactory;
use PDO;

class MariaDbAdapterFactory extends PdoAdapterFactory implements IMariaDbAdapterFactory
{
    protected function driver(): string
    {
        return 'mysql';
    }

    protected function dsn(array $options): string
    {
        return $this->serverDsn($options) . ';charset=utf8mb4';
    }

    protected function configurePdo(PDO $pdo): void
    {
        $pdo->exec('SET NAMES utf8mb4');
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }
}
