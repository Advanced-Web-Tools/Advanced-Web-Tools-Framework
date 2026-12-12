<?php

namespace dbms\field;

use dbms\exceptions\FieldException;
use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IIdentityField;

final class FieldBlueprint
{
    private bool $nullable = false;
    private bool $generated = false;
    private bool $primary = false;
    private ?bool $uniqueIndex = null;
    private ?string $indexName = null;
    private ?int $length = null;
    private ?IFieldDefault $default = null;

    /** @param class-string<IFieldDefinition> $definition */
    public function __construct(
        private readonly string $name,
        private readonly string $type,
        private readonly string $definition = FieldDefinition::class,
    ) {}

    public function nullable(): self
    {
        $this->nullable = true;
        return $this;
    }

    public function generated(): self
    {
        $this->generated = true;
        return $this;
    }

    public function primary(): self
    {
        $this->primary = true;
        return $this;
    }

    public function index(?string $name = null): self
    {
        $this->uniqueIndex = false;
        $this->indexName = $name;
        return $this;
    }

    public function unique(?string $name = null): self
    {
        $this->uniqueIndex = true;
        $this->indexName = $name;
        return $this;
    }

    public function isPrimary(): bool
    {
        return $this->primary || $this->generated;
    }

    /** @return array{name: string, fields: list<string>, unique: bool}|null */
    public function indexDefinition(string $source): ?array
    {
        if ($this->uniqueIndex === null) {
            return null;
        }
        $name = $this->indexName ?? "idx_{$source}_{$this->name}";
        if ($this->indexName === null && strlen($name) > 63) {
            $name = substr($name, 0, 50) . '_' . substr(hash('sha256', $name), 0, 12);
        }

        return ['name' => $name, 'fields' => [$this->name], 'unique' => $this->uniqueIndex];
    }

    public function length(int $length): self
    {
        $this->length = $length;
        return $this;
    }

    public function default(IFieldDefault $default): self
    {
        $this->default = $default;
        return $this;
    }

    /**
     * Builds the field definition. Pass the blueprint to the source to apply its key and index declarations.
     * @param class-string<IFieldDefinition>|null $definition
     */
    public function build(?string $definition = null): IFieldDefinition
    {
        $definition ??= $this->definition;
        $arguments = [
            $this->name, $this->type, true, $this->nullable, $this->length,
            null, null, $this->default,
        ];
        if ($this->generated) {
            if (!is_a($definition, IIdentityField::class, true)) {
                throw new FieldException('The configured field definition does not support generated identifiers.');
            }
            array_push($arguments, null, null, true);
        }

        return new $definition(...$arguments);
    }
}
