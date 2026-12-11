<?php

namespace dbms\interfaces;

interface IDatabaseAdapter
{
    /** @return list<array<string, mixed>> */
    public function read(IQuery $query): array;
    public function insert(string $source, array $data): int|string|null;
    public function update(IQuery $query, array $data): void;
    public function delete(IQuery $query): void;
}
