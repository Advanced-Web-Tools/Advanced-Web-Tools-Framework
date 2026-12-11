<?php

namespace dbms\interfaces;

interface IDBMSCache
{
    /** A cache instance belongs to one connection. Null represents a miss. */
    public function get(IQuery $query): ?array;
    public function set(IQuery $query, array $records): void;
    /** Evict all results for this connection, including data changed by cascades. */
    public function clear(): void;
}
