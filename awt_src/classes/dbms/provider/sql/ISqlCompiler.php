<?php

namespace dbms\provider\sql;

use dbms\interfaces\IQuery;

/** A SQL adapter's compiler for structured read and write queries. */
interface ISqlCompiler
{
    /** @return array{string, list<mixed>} SQL and parameters. */
    public function select(IQuery $query): array;
    /** @return array{string, list<mixed>} */
    public function insert(string $source, array $data, ?string $returning): array;
    /** @return array{string, list<mixed>} */
    public function update(IQuery $query, array $data): array;
    /** @return array{string, list<mixed>} */
    public function delete(IQuery $query): array;
    public function identifier(string $name): string;
}
