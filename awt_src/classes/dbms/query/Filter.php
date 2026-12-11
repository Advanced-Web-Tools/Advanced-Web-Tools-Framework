<?php

namespace dbms\query;

use dbms\interfaces\IFilter;
use InvalidArgumentException;

class Filter implements IFilter
{
    protected function __construct(
        public readonly string $operator,
        public readonly ?string $field = null,
        public readonly array $values = [],
        public readonly array $children = [],
    ) {}

    public static function eq(string $field, string|int|float|bool $value): static
    {
        return new static(self::EQUAL, $field, [$value]);
    }

    public static function in(string $field, array $values): static
    {
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                throw new InvalidArgumentException('The IN operator takes scalar values.');
            }
        }
        return new static(self::IN, $field, array_values($values));
    }

    public static function isNull(string $field): static
    {
        return new static(self::IS_NULL, $field);
    }

    public static function allOf(IFilter $first, IFilter ...$rest): static
    {
        return new static(self::ALL, children: [$first, ...array_values($rest)]);
    }

    public static function anyOf(IFilter $first, IFilter ...$rest): static
    {
        return new static(self::ANY, children: [$first, ...array_values($rest)]);
    }

    public static function not(IFilter $filter): static
    {
        return new static(self::NOT, children: [$filter]);
    }

    public static function between(string $field, string|int|float $lower, string|int|float $upper): static
    {
        return new static(self::BETWEEN, $field, [$lower, $upper]);
    }

    public static function like(string $field, string $pattern): static
    {
        return new static(self::LIKE, $field, [$pattern]);
    }
}
