<?php

namespace dbms\facade;

use dbms\DBMS;
use dbms\interfaces\IAffectedRows;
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

    public function updateMatching(ISourceQuery $query, array $data): bool
    {
        $connection = $this->connection();
        $count = $connection instanceof IAffectedRows ? $connection->updateRows($query->build(), $data) : null;
        if ($count !== null) {
            return $count > 0;
        }

        $matched = $query->first() !== null;
        $query->update($data);
        return $matched;
    }

    public function deleteMatching(ISourceQuery $query): bool
    {
        $connection = $this->connection();
        $count = $connection instanceof IAffectedRows ? $connection->deleteRows($query->build()) : null;
        if ($count !== null) {
            return $count > 0;
        }

        $matched = $query->first() !== null;
        $query->delete();
        return $matched;
    }

    public function schema(): ISchemaManager { return $this->connection()->schema(); }

    public function transaction(callable $callback): mixed
    {
        return $this->connection()->transaction(fn() => $callback($this));
    }
}
