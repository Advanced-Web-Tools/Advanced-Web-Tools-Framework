<?php

namespace dbms\query;

use dbms\interfaces\ISortingOrder;

class SortingOrder implements ISortingOrder
{
    protected function __construct(private readonly bool $descending) {}

    public static function ascending(): static { return new static(false); }
    public static function descending(): static { return new static(true); }
    public function isDescending(): bool { return $this->descending; }
}
