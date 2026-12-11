<?php

namespace dbms\source;

use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\ISourceDefinition;
use InvalidArgumentException;

class SourceDefinition implements ISourceDefinition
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
    ) {
        $names = [];
        foreach ($fields as $field) {
            if (!$field instanceof IFieldDefinition || isset($names[$field->name])) {
                throw new InvalidArgumentException('Sources require distinct field definitions.');
            }
            $names[$field->name] = true;
        }
        if ($name === '' || $names === [] || array_diff($primaryKeyFields, array_keys($names)) !== []
            || array_unique($primaryKeyFields) !== $primaryKeyFields) {
            throw new InvalidArgumentException('A source needs a name, fields and a valid primary key definition.');
        }
    }
}
