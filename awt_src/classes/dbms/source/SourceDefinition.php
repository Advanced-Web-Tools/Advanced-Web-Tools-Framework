<?php

namespace dbms\source;

use dbms\exceptions\FieldException;
use dbms\exceptions\SourceException;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IOwnedSourceDefinition;

class SourceDefinition implements IOwnedSourceDefinition
{
    /**
     * @param list<IFieldDefinition> $fields
     * @param list<string> $primaryKeyFields
     */
    public function __construct(
        public readonly string $name,
        public readonly array $fields,
        public readonly array $primaryKeyFields = [],
        public readonly array $indexes = [],
        public readonly array $foreignKeys = [],
        public readonly ?string $description = null,
        public readonly ?int $ownerId = null,
    ) {
        if ($ownerId !== null && $ownerId < 0) {
            throw new SourceException('A source owner must have a nonnegative package ID.');
        }
        $names = [];
        foreach ($fields as $field) {
            if (!$field instanceof IFieldDefinition || isset($names[$field->name])) {
                throw new FieldException('Sources require distinct field definitions.');
            }
            $names[$field->name] = true;
        }
        if ($name === '' || $names === [] || array_diff($primaryKeyFields, array_keys($names)) !== []
            || array_unique($primaryKeyFields) !== $primaryKeyFields) {
            throw new SourceException('A source needs a name, fields and a valid primary key definition.');
        }
        foreach ($indexes as $index) {
            $this->assertFieldList($index['fields'], $names);
        }
        foreach ($foreignKeys as $key) {
            $this->assertFieldList($key['fields'], $names);
            if (count($key['fields']) !== count($key['referencedFields'])) {
                throw new SourceException('Foreign keys must reference the same number of fields.');
            }
            if ($key['referencedSource'] === $name) {
                $this->assertFieldList($key['referencedFields'], $names);
            }
        }
    }

    private function assertFieldList(array $fields, array $names): void
    {
        if ($fields === [] || array_diff($fields, array_keys($names)) !== []
            || count(array_unique($fields)) !== count($fields)) {
            throw new SourceException('Index and foreign key fields must reference distinct fields of their source.');
        }
    }
}
