<?php

namespace database\provider;

use database\interface\ICache;
use database\interface\IJoinableRecordQuery;
use database\interface\IProvider;
use database\interface\IRecordQuery;
use database\interface\IRecordSchema;
use database\interface\ITransactionalProvider;
use database\query\QueryBuilder;
use PDO;

final class SqlRecordQuery implements IJoinableRecordQuery, IRecordSchema
{
    private string $lastQuery = '';

    public function __construct(
        private readonly IProvider $provider,
        private readonly QueryBuilder $builder,
        private readonly ICache $cache,
        private readonly bool $cacheOn,
    ) {}

    public function newQuery(bool $cacheEnabled): IRecordQuery
    {
        $builder = clone $this->builder;
        $builder->reset();
        return new self($this->provider, $builder, $this->cache, $cacheEnabled);
    }

    public function getSource(): string
    {
        return $this->builder->getTable();
    }

    public function getSchema(): array
    {
        $this->source('awt_table');
        $this->select();
        $this->where([1 => 1]);
        $this->joinOn('awt_table_structure', 'awt_table.id', 'awt_table_structure.table_id');
        return $this->get();
    }

    public function source(string $name): void
    {
        $this->builder->table($name);
    }

    public function insert(array $data): void
    {
        $this->builder->insert($data);
    }

    public function select(array $columns = ['*']): void
    {
        $this->builder->select($columns);
    }

    public function join(string $table, string $on, string $type = 'INNER'): void
    {
        $this->builder->join($table, $on, $type);
    }

    public function where(array $conditions, bool $useNot = false, string $conjunction = 'AND'): void
    {
        $this->builder->where($conditions, $useNot, $conjunction);
    }

    public function andWhere(array $conditions, bool $useNot = false): void
    {
        $this->builder->andWhere($conditions, $useNot);
    }

    public function orWhere(array $conditions, bool $useNot = false): void
    {
        $this->builder->orWhere($conditions, $useNot);
    }

    public function joinOn(string $table, string $left, string $right, string $type = 'INNER'): void
    {
        $this->builder->joinOn($table, $left, $right, $type);
    }

    public function like(array $conditions, bool $useNot = false): void
    {
        $this->builder->like($conditions, $useNot);
    }

    public function orderBy(string $column, string $direction = 'ASC'): void
    {
        $this->builder->orderBy($column, $direction);
    }

    public function executeInsert(): ?int
    {
        $payload = $this->builder->buildInsert();
        $this->builder->reset();

        $stmt = $this->provider->execute($payload->sql, $payload->bindings);
        $stmt->closeCursor();

        $id = $this->provider->lastInsertId();

        $this->invalidateAfterWrite($payload->table);

        $this->lastQuery = $payload->sql;
        self::showDebugTrace();

        return $id ?: null;
    }

    public function get(?int $limit = null, ?int $offset = null): array
    {
        $payload = $this->builder->buildSelect($limit, $offset);
        $this->builder->reset();

        $this->lastQuery = $payload->sql;
        self::showDebugTrace();

        // Include binding values and types; never reuse pre-refactor SQL-only entries.
        $cacheKey = 'v2:' . hash('sha256', serialize([$payload->sql, $payload->bindings]));
        if ($this->canCache($payload->sql)) {
            $cached = $this->cache->get($payload->table, $cacheKey);
            if ($cached !== false) {
                return $cached;
            }
        }

        $stmt   = $this->provider->execute($payload->sql, $payload->bindings);
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if ($this->canCache($payload->sql))
            $this->cache->set($payload->table, $cacheKey, $result, $payload->conditions);

        return $result;
    }

    public function update(array $data): bool
    {
        $payload = $this->builder->buildUpdate($data);
        $this->builder->reset();

        $stmt   = $this->provider->execute($payload->sql, $payload->bindings);
        $result = $stmt->rowCount() > 0;
        $stmt->closeCursor();

        $this->invalidateAfterWrite($payload->table);

        $this->lastQuery = $payload->sql;
        self::showDebugTrace();

        return $result;
    }

    public function delete(): bool
    {
        $payload = $this->builder->buildDelete();
        $this->builder->reset();

        $stmt   = $this->provider->execute($payload->sql, $payload->bindings);
        $result = $stmt->rowCount() > 0;
        $stmt->closeCursor();

        $this->invalidateAfterWrite($payload->table);

        $this->lastQuery = $payload->sql;
        self::showDebugTrace();

        return $result;
    }

    public function transaction(callable $callback): mixed
    {
        if (!$this->provider instanceof ITransactionalProvider) {
            throw new \LogicException('This provider does not support transactions.');
        }
        return $this->provider->transaction($callback);
    }

    private function canCache(string $sql): bool
    {
        return $this->cacheOn && $this->builderSupportsCaching($sql)
            && !($this->provider instanceof ITransactionalProvider && $this->provider->inTransaction());
    }

    private function invalidateAfterWrite(string $table): void
    {
        $cache = $this->cache;
        if ($this->provider instanceof ITransactionalProvider) {
            $this->provider->afterCommit(fn() => $cache->invalidateTable($table));
        } else {
            $cache->invalidateTable($table);
        }
    }

    private function builderSupportsCaching(string $sql): bool
    {
        // Join results also depend on other tables. Bypass caching until the cache
        // can track all referenced tables rather than only the primary table.
        return !preg_match('/\bJOIN\b/i', $sql);
    }

    public function getLastQuery(): string
    {
        return $this->lastQuery;
    }

    /**
     * Print a chain of file/line references showing where the current SQL call
     * originated. Output is suppressed unless both DEBUG and
     * SHOW_SQL_CONNECTIONS_CALLS constants are defined and truthy.
     */
    private static function showDebugTrace(): void
    {
        if (!defined('DEBUG') || !DEBUG) {
            return;
        }

        if (!defined('SHOW_SQL_CONNECTIONS_CALLS') || !SHOW_SQL_CONNECTIONS_CALLS) {
            return;
        }

        echo 'SQL called by: ' . self::getCallerChain() . '<br>';
    }

    /**
     * Build a human-readable call chain from the current backtrace.
     *
     * Frames are reversed so the outermost caller appears first, making it
     * easier to trace the origin of a query through layers of nested calls.
     *
     * @return string File:line pairs joined by " -> ", outermost caller first.
     */
    private static function getCallerChain(): string
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $parts  = [];

        foreach ($frames as $frame) {
            if (isset($frame['file'])) {
                $parts[] = basename($frame['file']) . ':' . ($frame['line'] ?? '?');
            }
        }

        return implode(' -> ', array_reverse($parts));
    }
}
