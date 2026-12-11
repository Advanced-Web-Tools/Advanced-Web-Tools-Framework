<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IDatabaseQueryBuilder.php
 * Created: 11/12/2026, 18:13
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace dbms\interfaces;

interface IDatabaseQueryBuilder
{
    public function from(string|ISourceDefinition $source): static;
    /** @param list<string>|array<string, string> $fields Field names or output alias => field. */
    public function select(array $fields): static;
    public function where(IFilter $filter): static;
    /** A flat equijoin. Project its fields explicitly, aliasing shared names. */
    public function with(string $source, string $sourceField, string $localField, bool $left = false): static;
    public function limit(int $count, int $offset = 0): static;
    public function orderBy(string $field, ?ISortingOrder $direction = null): static;
    public function build(): IQuery;
    /** @return list<array<string, mixed>> */
    public function get(): array;
    public function first(): ?array;
    public function insert(array $data): int|string|null;
    public function update(array $data): void;
    public function delete(): void;
}
