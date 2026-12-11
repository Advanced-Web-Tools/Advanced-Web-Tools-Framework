<?php

namespace database\interface;

/** Optional support for reading related records in the same query. */
interface IJoinableRecordQuery extends IRecordQuery
{
    public function joinOn(string $table, string $left, string $right, string $type = 'INNER'): void;

    /** Accepts a provider-specific join condition. */
    public function join(string $table, string $on, string $type = 'INNER'): void;
}
