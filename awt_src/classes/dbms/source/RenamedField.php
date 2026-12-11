<?php

namespace dbms\source;

use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IIdentityField;

/** Preserve the original field semantics when its identifier changes. */
final class RenamedField implements IIdentityField
{
    public string $type { get => $this->field->type; }
    public bool $required { get => $this->field->required; }
    public bool $nullable { get => $this->field->nullable; }
    public ?int $length { get => $this->field->length; }
    public ?int $precision { get => $this->field->precision; }
    public ?int $scale { get => $this->field->scale; }
    public ?IFieldDefault $defaultValue { get => $this->field->defaultValue; }
    public ?array $allowedValues { get => $this->field->allowedValues; }
    public ?string $description { get => $this->field->description; }
    public bool $generated { get => $this->field instanceof IIdentityField && $this->field->generated; }

    public function __construct(public readonly string $name, private readonly IFieldDefinition $field) {}
}
