<?php

namespace dbms\interfaces;

use dbms\field\FieldBlueprint;

interface ISourceBlueprint
{
    public function field(IFieldDefinition|FieldBlueprint $field): static;
    public function primaryKey(string ...$fields): static;
    /** @param non-empty-list<string> $fields */
    public function index(string $name, array $fields, bool $unique = false): static;
    /** @param non-empty-list<string> $fields @param non-empty-list<string> $referencedFields */
    public function foreignKey(
        string $name, array $fields, string $referencedSource, array $referencedFields,
        ?string $onDelete = null, ?string $onUpdate = null,
    ): static;
    public function describe(string $description): static;
    public function ownedBy(?int $ownerId): static;
    public function build(): ISourceDefinition;
    public function create(): void;
}
