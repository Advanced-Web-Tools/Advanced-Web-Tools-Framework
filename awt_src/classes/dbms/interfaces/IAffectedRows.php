<?php

namespace dbms\interfaces;

interface IAffectedRows
{
    /** Returns the affected row count, or null when the provider cannot report a count and skipped the write. */
    public function updateRows(IQuery $query, array $data): ?int;
    /** Returns null without deleting if the provider cannot report a count. */
    public function deleteRows(IQuery $query): ?int;
}
