<?php

namespace dbms\provider\sql;

use dbms\exceptions\ProviderException;
use dbms\interfaces\IAdapterFactory;
use dbms\interfaces\IDatabaseAdapter;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISourcesList;
use dbms\provider\mariadb\IMariaDbAdapterFactory;
use dbms\provider\postgresql\IPostgreSqlAdapterFactory;
use dbms\provider\sqlite\ISqliteAdapterFactory;
use PDO;

class SqlAdapterFactory implements IAdapterFactory
{
    public function connect(array $options, IServiceResolver $services, ISourcesList $sources): IDatabaseAdapter
    {
        global $shared;
        $frameworkConnection = $options === [] || ($options['reuseFrameworkConnection'] ?? false) === true;
        unset($options['reuseFrameworkConnection']);
        if ($frameworkConnection && isset($shared['DBEngine']['PDO'])) {
            $options['pdo'] = $shared['DBEngine']['PDO'];
        }
        $pdo = $options['pdo'] ?? null;
        if ($pdo !== null && !$pdo instanceof PDO) {
            throw new ProviderException('The SQL connection expects a PDO instance.');
        }

        $driver = $options['driver']
            ?? $pdo?->getAttribute(PDO::ATTR_DRIVER_NAME)
            ?? (isset($options['dsn']) ? strstr($options['dsn'], ':', true) : null)
            ?? (isset($options['path']) ? 'sqlite' : null)
            ?? (defined('DB_TYPE') ? DB_TYPE : '');

        $contract = match (strtolower((string) $driver)) {
            'sqlite' => ISqliteAdapterFactory::class,
            'mysql', 'mariadb' => IMariaDbAdapterFactory::class,
            'pgsql', 'postgresql' => IPostgreSqlAdapterFactory::class,
            default => throw new ProviderException('Configure a SQLite, MariaDB or PostgreSQL connection, or register an adapter factory.'),
        };

        $factory = $services->implementation($contract);
        $adapter = (new $factory())->connect($options, $services, $sources);
        if ($frameworkConnection && $adapter instanceof IPdoConnection && $adapter->pdo() !== null) {
            $shared['DBEngine']['PDO'] ??= $adapter->pdo();
        }
        return $adapter;
    }
}
