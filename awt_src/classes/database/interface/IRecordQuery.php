<?php

namespace database\interface;

/**
 * A mutable query scoped to one provider connection.
 * Terminal operations consume the query after validation, even if execution fails.
 */
interface IRecordQuery
{
    /** Start with empty query state and reuse the connection and cache. */
    public function newQuery(bool $cacheEnabled): IRecordQuery;

    public function source(string $name): void;
    public function getSource(): string;
    public function insert(array $data): void;
    public function select(array $columns = ['*']): void;

    /** Replace the filter. andWhere() and orWhere() append grouped conditions. */
    public function where(array $conditions, bool $useNot = false, string $conjunction = 'AND'): void;
    public function andWhere(array $conditions, bool $useNot = false): void;
    public function orWhere(array $conditions, bool $useNot = false): void;

    /** Replace the filter with pattern comparisons. */
    public function like(array $conditions, bool $useNot = false): void;
    public function orderBy(string $column, string $direction = 'ASC'): void;

    /** Return the inserted record's identifier, or null when none is available. */
    public function executeInsert(): int|string|null;

    /** @return list<array> Matching records as associative arrays. */
    public function get(?int $limit = null, ?int $offset = null): array;

    public function update(array $data): bool;

    /** Throw LogicException when no filter is present. */
    public function delete(): bool;

    /** Run the callback atomically, or throw LogicException if unsupported. */
    public function transaction(callable $callback): mixed;

    /** Return a diagnostic description, or an empty string if unavailable. */
    public function getLastQuery(): string;
}
