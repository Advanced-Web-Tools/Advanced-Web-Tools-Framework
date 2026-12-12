<?php

namespace dbms\source;

use dbms\exceptions\FieldException;
use dbms\exceptions\SourceException;
use dbms\field\FieldBlueprint;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IOwnedSourceDefinition;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISourceBlueprint;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourceManager;

class SourceBlueprint implements ISourceBlueprint
{
    private array $fields = [];
    private array $primaryKey = [];
    private array $fieldPrimaryKey = [];
    private array $indexes = [];
    private array $foreignKeys = [];
    private ?string $description = null;
    private ?int $ownerId = null;

    public function __construct(
        private readonly string $source,
        private readonly ISourceManager $manager,
        private readonly IServiceResolver $services,
    ) {}

    public function field(IFieldDefinition|FieldBlueprint $field): static
    {
        $primary = false;
        $index = null;
        if ($field instanceof FieldBlueprint) {
            $primary = $field->isPrimary();
            $index = $field->indexDefinition($this->source);
            $field = $field->build($this->services->implementation(IFieldDefinition::class));
        }
        if (isset($this->fields[$field->name])) {
            throw new FieldException("Duplicate field {$field->name}.");
        }
        if ($index !== null) {
            $this->index(...$index);
        }
        if ($primary) {
            $this->fieldPrimaryKey[] = $field->name;
        }
        $this->fields[$field->name] = $field;
        return $this;
    }

    public function primaryKey(string ...$fields): static
    {
        $this->primaryKey = array_values($fields);
        return $this;
    }

    public function index(string $name, array $fields, bool $unique = false): static
    {
        if (isset($this->indexes[$name])) {
            throw new SourceException("Duplicate index {$name}.");
        }
        $this->indexes[$name] = compact('name', 'fields', 'unique');
        return $this;
    }

    public function foreignKey(
        string $name, array $fields, string $referencedSource, array $referencedFields,
        ?string $onDelete = null, ?string $onUpdate = null,
    ): static {
        if (isset($this->foreignKeys[$name])) {
            throw new SourceException("Duplicate foreign key {$name}.");
        }
        $this->foreignKeys[$name] = compact('name', 'fields', 'referencedSource', 'referencedFields', 'onDelete', 'onUpdate');
        return $this;
    }

    public function describe(string $description): static
    {
        $this->description = $description;
        return $this;
    }

    public function ownedBy(?int $ownerId): static
    {
        $this->ownerId = $ownerId;
        return $this;
    }

    public function build(): ISourceDefinition
    {
        $definition = $this->services->implementation(ISourceDefinition::class);
        if ($this->ownerId !== null && !is_a($definition, IOwnedSourceDefinition::class, true)) {
            throw new SourceException('The configured source definition does not support specifying an owner.');
        }
        $primaryKey = $this->primaryKey ?: $this->fieldPrimaryKey;
        if (array_diff($this->fieldPrimaryKey, $primaryKey) !== []) {
            throw new SourceException('Column primary key declarations must agree with the source primary key.');
        }
        $ownership = $this->ownerId === null ? [] : [$this->ownerId];
        return new $definition(
            $this->source, array_values($this->fields), $primaryKey, array_values($this->indexes),
            array_values($this->foreignKeys), $this->description, ...$ownership,
        );
    }

    public function create(): void { $this->manager->create($this->build()); }
}
