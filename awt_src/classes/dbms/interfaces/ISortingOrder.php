<?php

namespace dbms\interfaces;

interface ISortingOrder
{
    public static function ascending(): static;
    public static function descending(): static;
    public function isDescending(): bool;
}
