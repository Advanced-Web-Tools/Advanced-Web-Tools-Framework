<?php

namespace dbms\query;

use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;

class Query implements IQuery
{
    public function __construct(
        public readonly string $source,
        public readonly array $fields,
        public readonly ?IFilter $filter,
        public readonly array $joins,
        public readonly array $order,
        public readonly ?int $limit,
        public readonly int $offset,
    ) {}
}
