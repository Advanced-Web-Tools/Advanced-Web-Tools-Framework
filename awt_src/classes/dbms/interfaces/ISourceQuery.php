<?php

namespace dbms\interfaces;

interface ISourceQuery extends IDatabaseQueryBuilder
{
    public function whereEquals(string $field, string|int|float|bool $value): static;
    public function whereNull(string $field): static;
    public function orderByAscending(string $field): static;
    public function orderByDescending(string $field): static;
}
