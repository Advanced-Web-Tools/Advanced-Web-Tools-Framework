<?php

namespace dbms\facade;

use database\interface\ICache;
use database\interface\IProvider;
use database\interface\IRecordProvider;
use database\interface\IRecordQuery;
use database\provider\DatabaseProvider;
use database\provider\RecordProvider;
use database\provider\SqlRecordQuery;
use database\query\QueryBuilder;
use dbms\DBMS;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDBMS;
use dbms\interfaces\ISchemaManager;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourceQuery;

class DataBase
{
    public function __construct(private ?IDatabaseConnection $connection = null) {}

    public static function open(string $name = 'default', ?IDBMS $dbms = null): self
    {
        return new self(($dbms ?? DBMS::configure())->open($name));
    }

    public function connection(): IDatabaseConnection
    {
        return $this->connection ??= DBMS::configure()->open();
    }

    public function source(string|ISourceDefinition $source): ISourceQuery
    {
        $connection = $this->connection();
        $builder = $connection->query()->from($source);
        return $builder instanceof ISourceQuery ? $builder : new SourceQuery($connection, $builder);
    }

    public function schema(): ISchemaManager { return $this->connection()->schema(); }

    public function transaction(callable $callback): mixed
    {
        return $this->connection()->transaction(fn() => $callback($this));
    }

    /** @internal Entry point for DatabaseManager and its existing provider contracts. */
    public static function legacyQuery(
        ICache $cache,
        bool $cacheEnabled,
        IProvider|IRecordProvider|null $provider = null,
        ?QueryBuilder $builder = null,
    ): IRecordQuery {
        if ($provider instanceof IProvider || ($provider === null && $builder !== null)) {
            return new SqlRecordQuery($provider ?? new DatabaseProvider(), $builder ?? new QueryBuilder(), $cache, $cacheEnabled);
        }

        return ($provider ?? new RecordProvider())->newQuery($cache, $cacheEnabled);
    }
}
