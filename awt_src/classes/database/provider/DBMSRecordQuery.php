<?php

namespace database\provider;

use database\interface\IJoinableRecordQuery;
use database\interface\IRecordQuery;
use database\query\BoundValue;
use database\query\GeneratedValue;
use database\query\SqlExpression;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDatabaseQueryBuilder;
use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;
use dbms\interfaces\IUncachedReads;
use InvalidArgumentException;
use LogicException;

/** Adapts the legacy record API for DBMS backends that accept structured queries. */
final class DBMSRecordQuery implements IJoinableRecordQuery
{
    private string $source = '';
    private array $fields = [];
    private ?IFilter $filter = null;
    private array $data = [];
    private array $joins = [];
    private array $order = [];
    private string $lastQuery = '';

    public function __construct(
        private readonly IDatabaseConnection $connection,
        private readonly bool $cacheEnabled,
    ) {}

    public function newQuery(bool $cacheEnabled): IRecordQuery { return new self($this->connection, $cacheEnabled); }
    public function source(string $name): void { $this->source = $name; }
    public function getSource(): string { return $this->source; }
    public function insert(array $data): void { $this->data = array_replace($this->data, $data); }
    public function select(array $columns = ['*']): void
    {
        $this->fields = [];
        foreach ($columns as $column) {
            if ($column === '*') {
                continue;
            }
            if (preg_match('/\A(\S+)\s+AS\s+(\w+)\z/i', $column, $alias)) {
                $this->fields[$alias[2]] = $alias[1];
            } else {
                $this->fields[] = $column;
            }
        }
    }

    public function where(array $conditions, bool $useNot = false, string $conjunction = 'AND'): void
    {
        $this->filter = $this->predicate($conditions, $useNot, strtoupper($conjunction) === 'OR');
    }

    public function andWhere(array $conditions, bool $useNot = false): void { $this->append($conditions, $useNot, false); }
    public function orWhere(array $conditions, bool $useNot = false): void { $this->append($conditions, $useNot, true); }

    public function like(array $conditions, bool $useNot = false): void
    {
        $this->filter = $this->predicate($conditions, $useNot, like: true);
    }

    public function orderBy(string $column, string $direction = 'ASC'): void
    {
        $sorting = $this->connection->sortingOrders();
        $this->order[$column] = strtoupper($direction) === 'DESC' ? $sorting::descending() : $sorting::ascending();
    }

    public function join(string $table, string $on, string $type = 'INNER'): void
    {
        if (!preg_match('/\A\s*([\w.]+)\s*=\s*([\w.]+)\s*\z/', $on, $matches)) {
            throw new LogicException('This connection accepts only equality joins between fields.');
        }
        $this->joinOn($table, $matches[1], $matches[2], $type);
    }

    public function joinOn(string $table, string $left, string $right, string $type = 'INNER'): void
    {
        $type = strtoupper($type);
        if (!in_array($type, ['INNER', 'LEFT', 'LEFT OUTER'], true)) {
            throw new LogicException('This connection accepts INNER and LEFT joins.');
        }
        $prefix = $table . '.';
        if (str_starts_with($left, $prefix)) {
            $this->joins[] = [$table, substr($left, strlen($prefix)), $right, $type !== 'INNER'];
        } elseif (str_starts_with($right, $prefix)) {
            $this->joins[] = [$table, substr($right, strlen($prefix)), $left, $type !== 'INNER'];
        } else {
            throw new InvalidArgumentException('Qualify the joined field with its source name.');
        }
    }

    public function executeInsert(): int|string|null
    {
        if ($this->data === []) {
            throw new InvalidArgumentException('Cannot insert an empty attribute list.');
        }
        $query = $this->baseQuery();
        $data = $this->values($this->data);
        $this->consume('insert');
        return $query->insert($data);
    }

    public function get(?int $limit = null, ?int $offset = null): array
    {
        $query = $this->baseQuery()->select($this->fields);
        if ($this->filter !== null) {
            $query = $query->where($this->filter);
        }
        foreach ($this->joins as [$source, $field, $local, $left]) {
            $query = $query->with($source, $field, $local, $left);
        }
        foreach ($this->order as $field => $direction) {
            $query = $query->orderBy($field, $direction);
        }
        if ($limit !== null || $offset !== null) {
            $query = $query->limit($limit ?? PHP_INT_MAX, $offset ?? 0);
        }

        $definition = $query->build();
        $this->consume('read');
        return $this->read($definition, $this->cacheEnabled);
    }

    public function update(array $data): bool
    {
        if ($data === []) {
            throw new InvalidArgumentException('Cannot update an empty attribute list.');
        }
        $query = $this->mutationQuery();
        $data = $this->values($data);
        $this->consume('update');

        // The portable mutation API exposes completion. Compare records for the legacy changed flag.
        $changed = false;
        foreach ($this->read($query, false) as $record) {
            if (array_replace($record, $data) !== $record) {
                $changed = true;
                break;
            }
        }
        $this->connection->update($query, $data);
        return $changed;
    }

    public function delete(): bool
    {
        if ($this->filter === null) {
            throw new LogicException('Deleting records requires a filter.');
        }
        $query = $this->mutationQuery();
        $this->consume('delete');
        $matched = $this->read($query, false) !== [];
        $this->connection->delete($query);
        return $matched;
    }

    public function transaction(callable $callback): mixed
    {
        return $this->connection->transaction($callback);
    }

    public function getLastQuery(): string { return $this->lastQuery; }

    private function baseQuery(): IDatabaseQueryBuilder
    {
        if ($this->source === '') {
            throw new LogicException('Choose a source before building a query.');
        }
        return $this->connection->query()->from($this->source);
    }

    private function mutationQuery(): IQuery
    {
        $query = $this->baseQuery();
        return ($this->filter === null ? $query : $query->where($this->filter))->build();
    }

    private function read(IQuery $query, bool $cached): array
    {
        if (!$cached && $this->connection instanceof IUncachedReads) {
            return $this->connection->readUncached($query);
        }
        return $this->connection->read($query);
    }

    private function consume(string $operation): void
    {
        $this->lastQuery = $operation . ' ' . $this->source;
        $this->source = '';
        $this->fields = $this->data = $this->joins = $this->order = [];
        $this->filter = null;
    }

    private function append(array $conditions, bool $useNot, bool $or): void
    {
        $predicate = $this->predicate($conditions, $useNot);
        if ($predicate === null) {
            return;
        }
        $filters = $this->connection->filters();
        $this->filter = match (true) {
            $this->filter === null => $predicate,
            $or => $filters::anyOf($this->filter, $predicate),
            default => $filters::allOf($this->filter, $predicate),
        };
    }

    private function predicate(array $conditions, bool $useNot, bool $or = false, bool $like = false): ?IFilter
    {
        if ($conditions === []) {
            return null;
        }
        $filters = $this->connection->filters();
        $predicates = [];
        foreach ($conditions as $field => $value) {
            $predicate = match (true) {
                $like => $filters::like($field, $value),
                $value === null => $filters::isNull($field),
                default => $filters::eq($field, $value),
            };
            $predicates[] = $useNot ? $filters::not($predicate) : $predicate;
        }
        $first = array_shift($predicates);
        return $predicates === [] ? $first : ($or ? $filters::anyOf($first, ...$predicates) : $filters::allOf($first, ...$predicates));
    }

    private function values(array $data): array
    {
        return array_map(static function (mixed $value): mixed {
            return match (true) {
                $value instanceof BoundValue => $value->value,
                $value === GeneratedValue::CurrentTimestamp,
                $value instanceof SqlExpression && $value->sql === 'CURRENT_TIMESTAMP' => gmdate('Y-m-d H:i:s'),
                $value instanceof SqlExpression => throw new LogicException('SQL expressions require a SQL connection.'),
                default => $value,
            };
        }, $data);
    }
}
