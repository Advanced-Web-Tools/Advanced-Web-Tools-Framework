<?php

namespace database\provider;

use database\interface\ICache;
use database\interface\IRecordProvider;
use database\interface\IRecordQuery;
use database\query\QueryBuilder;
use dbms\facade\DataBase;
use dbms\provider\sql\IPdoConnection;
use PDO;
use ReflectionClass;

class SqlRecordProvider implements IRecordProvider
{
    public function newQuery(ICache $cache, bool $cacheEnabled): IRecordQuery
    {
        // A legacy package may replace the SQL executor itself via the autoloader.
        if ((new ReflectionClass(DatabaseProvider::class))->getName() !== DatabaseProvider::class) {
            return new SqlRecordQuery(new DatabaseProvider(), new QueryBuilder(), $cache, $cacheEnabled);
        }

        $connection = DataBase::open()->connection();
        $pdo = $connection instanceof IPdoConnection ? $connection->pdo() : null;
        if ($pdo !== null) {
            $builder = new QueryBuilder($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            return new SqlRecordQuery(new DatabaseProvider($pdo), $builder, $cache, $cacheEnabled);
        }
        return new DBMSRecordQuery($connection, $cacheEnabled);
    }
}
