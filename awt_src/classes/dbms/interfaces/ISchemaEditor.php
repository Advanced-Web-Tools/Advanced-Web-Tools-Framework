<?php

namespace dbms\interfaces;

interface ISchemaEditor extends ISchemaManager
{
    public function sourceExists(string $source): bool;
    public function fieldExists(string $source, string $field): bool;
    public function renameSource(string $source, string $name): void;

    /**
     * @param array{name: string, fields: list<string>, unique: bool}|null $index
     * @param array{name: string, fields: list<string>, referencedSource: string, referencedFields: list<string>, onDelete: ?string, onUpdate: ?string}|null $reference
     */
    public function addField(string $source, IFieldDefinition $field, ?array $index = null, ?array $reference = null): void;
    public function renameField(string $source, string $field, string $name): void;
    public function modifyField(string $source, IFieldDefinition $field): void;
    public function dropField(string $source, string $field): void;

    /** @param non-empty-list<string> $fields */
    public function addIndex(string $source, string $name, array $fields, bool $unique = false): void;
    public function dropIndex(string $source, string $name): void;
}
