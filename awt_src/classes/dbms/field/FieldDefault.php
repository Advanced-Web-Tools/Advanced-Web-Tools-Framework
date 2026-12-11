<?php

namespace dbms\field;

use dbms\interfaces\IFieldDefault;

class FieldDefault implements IFieldDefault
{
    protected function __construct(public readonly string $kind, public readonly mixed $value = null) {}

    public static function dateTime(): static { return new static(self::CURRENT_TIMESTAMP); }
    public static function date(): static { return new static(self::CURRENT_DATE); }
    public static function time(): static { return new static(self::CURRENT_TIME); }
    public static function integer(int $value = 0): static { return new static(self::LITERAL, $value); }
    public static function float(float $value = 0.0): static { return new static(self::LITERAL, $value); }
    public static function boolean(bool $value = false): static { return new static(self::LITERAL, $value); }
    public static function string(string $value = ''): static { return new static(self::LITERAL, $value); }
    public static function array(array $value = []): static { return new static(self::LITERAL, $value); }
    public static function null(): static { return new static(self::LITERAL); }
}
