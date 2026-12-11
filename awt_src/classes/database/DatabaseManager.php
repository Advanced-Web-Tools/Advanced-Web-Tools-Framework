<?php

namespace database;

use database\cache\DatabaseCache;
use database\interface\ICache;
use database\interface\IJoinableRecordQuery;
use database\interface\IProvider;
use database\interface\IRecordProvider;
use database\interface\IRecordQuery;
use database\interface\IRecordSchema;
use database\provider\DatabaseProvider;
use database\provider\RecordProvider;
use database\provider\SqlRecordQuery;
use database\query\QueryBuilder;
use database\trait\DoNotCache;
use LogicException;

/**
 * Legacy fluent facade for existing packages and models.
 *
 * @deprecated 27.4.0 Use \dbms\DBMS for new code.
 */
class DatabaseManager
{
    public array $tables = [];

    private ?IRecordQuery $query = null;
    private string $previousQuery = '';
    private readonly bool $cacheOn;

    public function __construct(
        private IProvider|IRecordProvider|null $provider = null,
        private ?QueryBuilder $builder = null,
        private ?ICache $cache = null,
    ) {
        $cacheOn = true;
        foreach ([static::class, ...class_parents($this)] as $class) {
            if (isset(class_uses($class)[DoNotCache::class])) {
                $cacheOn = false;
                break;
            }
        }
        $this->cacheOn = $cacheOn;
    }

    /** Reuse the backend and cache while starting an independent query. */
    public function useConnectionFrom(DatabaseManager $source): static
    {
        $this->previousQuery = $this->getLastQuery();
        $this->query = $source->recordQuery()->newQuery($this->cacheOn);
        return $this;
    }

    public function table(string $name): self
    {
        $this->recordQuery()->source($name);
        return $this;
    }

    public function from(string $name): self { return $this->table($name); }

    public function insert(array $data): self
    {
        $this->recordQuery()->insert($data);
        return $this;
    }

    public function select(array $columns = ['*']): self
    {
        $this->recordQuery()->select($columns);
        return $this;
    }

    public function join(string $table, string $on, string $type = 'INNER'): self
    {
        $this->joinableQuery()->join($table, $on, $type);
        return $this;
    }

    public function where(array $conditions, bool $useNot = false, string $conjunction = 'AND'): self
    {
        $this->recordQuery()->where($conditions, $useNot, $conjunction);
        return $this;
    }

    public function andWhere(array $conditions, bool $useNot = false): self
    {
        $this->recordQuery()->andWhere($conditions, $useNot);
        return $this;
    }

    public function orWhere(array $conditions, bool $useNot = false): self
    {
        $this->recordQuery()->orWhere($conditions, $useNot);
        return $this;
    }

    public function joinOn(string $table, string $left, string $right, string $type = 'INNER'): self
    {
        $this->joinableQuery()->joinOn($table, $left, $right, $type);
        return $this;
    }

    public function first(): ?array { return $this->get(1)[0] ?? null; }

    public function like(array $conditions, bool $useNot = false): self
    {
        $this->recordQuery()->like($conditions, $useNot);
        return $this;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $this->recordQuery()->orderBy($column, $direction);
        return $this;
    }

    public function executeInsert(): int|string|null { return $this->recordQuery()->executeInsert(); }
    public function get(?int $limit = null, ?int $offset = null): array { return $this->recordQuery()->get($limit, $offset); }
    public function update(array $data): bool { return $this->recordQuery()->update($data); }
    public function delete(): bool { return $this->recordQuery()->delete(); }
    public function transaction(callable $callback): mixed { return $this->recordQuery()->transaction(fn() => $callback($this)); }

    protected function queryTable(): string { return $this->query?->getSource() ?? ''; }

    protected function preservesStringKeys(): bool
    {
        return $this->query !== null && !$this->query instanceof SqlRecordQuery;
    }

    public function getTables(): self
    {
        $query = $this->recordQuery();
        $this->tables = $query instanceof IRecordSchema ? $query->getSchema() : [];
        return $this;
    }

    public function checkTable(string $table): bool
    {
        if ($this->tables === []) {
            $this->getTables();
        }
        foreach ($this->tables as $row) {
            if (($row['name'] ?? null) === $table) {
                return true;
            }
        }
        return false;
    }

    public function checkColumn(string $table, string $column): bool
    {
        if ($this->tables === []) {
            $this->getTables();
        }
        foreach ($this->tables as $row) {
            if (($row['name'] ?? null) === $table && ($row['column_name'] ?? null) === $column) {
                return true;
            }
        }
        return false;
    }

    public function getLastQuery(): string { return $this->query?->getLastQuery() ?: $this->previousQuery; }

    private function recordQuery(): IRecordQuery
    {
        if ($this->query !== null) {
            return $this->query;
        }
        $cache = $this->cache ??= new DatabaseCache();
        if ($this->provider instanceof IProvider) {
            return $this->query = new SqlRecordQuery($this->provider, $this->builder ?? new QueryBuilder(), $cache, $this->cacheOn);
        }
        if ($this->provider === null && $this->builder !== null) {
            return $this->query = new SqlRecordQuery(new DatabaseProvider(), $this->builder, $cache, $this->cacheOn);
        }

        return $this->query = ($this->provider ?? new RecordProvider())->newQuery($cache, $this->cacheOn);
    }

    private function joinableQuery(): IJoinableRecordQuery
    {
        $query = $this->recordQuery();
        if (!$query instanceof IJoinableRecordQuery) {
            throw new LogicException('This provider does not support joins.');
        }
        return $query;
    }
}
