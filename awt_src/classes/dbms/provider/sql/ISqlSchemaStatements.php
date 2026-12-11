<?php

namespace dbms\provider\sql;

/** SQL-specific schema operations for callers with native declarations. */
interface ISqlSchemaStatements
{
    public function supportsSqlSchemaStatements(): bool;

    /** @param non-empty-list<string> $statements Trusted, complete DDL statements. */
    public function executeSqlSchemaStatements(array $statements): void;
}
