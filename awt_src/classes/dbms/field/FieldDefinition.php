<?php

namespace dbms\field;

use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;

class FieldDefinition implements IFieldDefinition
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly bool $required = true,
        public readonly bool $nullable = false,
        public readonly ?int $length = null,
        public readonly ?int $precision = null,
        public readonly ?int $scale = null,
        public readonly ?IFieldDefault $defaultValue = null,
        public readonly ?array $allowedValues = null,
        public readonly ?string $description = null,
    ) {}
}
