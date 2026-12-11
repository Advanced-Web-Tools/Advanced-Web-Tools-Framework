<?php

namespace dbms\provider\sql;

use dbms\exceptions\DBMSException;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\ISourceDefinition;

final class SqlSchema
{
    public function __construct(private readonly ISqlCompiler $compiler, private readonly string $driver) {}

    /** @return list<string> */
    public function create(ISourceDefinition $source): array
    {
        $name = $this->compiler->identifier($source->name);
        $fields = [];
        $columns = [];
        foreach ($source->fields as $field) {
            $fields[$field->name] = $field;
            $columns[] = $this->column($field, in_array($field->name, $source->primaryKeyFields, true));
        }

        if ($source->primaryKeyFields !== []) {
            $columns[] = 'PRIMARY KEY (' . $this->fieldList($source->primaryKeyFields, $fields) . ')';
        }
        foreach ($source->foreignKeys as $key) {
            if (count($key['fields']) !== count($key['referencedFields'])) {
                throw new DBMSException('Foreign keys must reference the same number of fields.');
            }
            $columns[] = 'CONSTRAINT ' . $this->compiler->identifier($key['name'])
                . ' FOREIGN KEY (' . $this->fieldList($key['fields'], $fields) . ') REFERENCES '
                . $this->compiler->identifier($key['referencedSource']) . ' ('
                . $this->fieldList($key['referencedFields']) . ')'
                . $this->action('DELETE', $key['onDelete']) . $this->action('UPDATE', $key['onUpdate']);
        }

        $indexes = [];
        foreach ($source->indexes as $index) {
            $indexName = $this->compiler->identifier($index['name']);
            $unique = $index['unique'] ? 'UNIQUE ' : '';
            $indexFields = '(' . $this->fieldList($index['fields'], $fields) . ')';
            if ($this->driver === 'mysql') {
                $columns[] = "{$unique}INDEX {$indexName} {$indexFields}";
            } else {
                $indexes[] = "CREATE {$unique}INDEX {$indexName} ON {$name} {$indexFields}";
            }
        }

        $options = $this->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' : '';
        return ['CREATE TABLE ' . $name . ' (' . implode(', ', $columns) . ')' . $options, ...$indexes];
    }

    private function column(IFieldDefinition $field, bool $key): string
    {
        if ($key && (!$field->required || $field->nullable || !in_array($field->type, ['integer', 'string'], true))) {
            throw new DBMSException('Primary key fields must be required integer or string fields.');
        }
        if ($field->length !== null && ($field->type !== 'string' || $field->length < 1)) {
            throw new DBMSException('Only string fields accept a positive length.');
        }
        if ($field->precision !== null || $field->scale !== null) {
            throw new DBMSException('The SQL schema does not support fixed-precision fields.');
        }

        $type = match ($field->type) {
            'integer' => $this->driver === 'sqlite' ? 'INTEGER' : 'BIGINT',
            'float' => match ($this->driver) {
                'mysql' => 'DOUBLE',
                'pgsql' => 'DOUBLE PRECISION',
                'sqlite' => 'REAL',
            },
            'boolean' => 'BOOLEAN',
            'string' => $field->length === null ? 'TEXT' : 'VARCHAR(' . $field->length . ')',
            'array' => 'TEXT',
            'date' => 'CHAR(10)',
            'time' => 'CHAR(8)',
            'datetime' => 'CHAR(19)',
            default => throw new DBMSException("Unsupported SQL field type {$field->type}."),
        };
        return $this->compiler->identifier($field->name) . " {$type}"
            . ($field->required && !$field->nullable ? ' NOT NULL' : '');
    }

    private function fieldList(array $names, ?array $fields = null): string
    {
        if ($names === [] || ($fields !== null && array_diff($names, array_keys($fields)) !== [])) {
            throw new DBMSException('An index or key must reference known fields.');
        }
        return implode(', ', array_map($this->compiler->identifier(...), $names));
    }

    private function action(string $event, ?string $action): string
    {
        if ($action === null) {
            return '';
        }
        $action = strtoupper($action);
        if (!in_array($action, ['RESTRICT', 'CASCADE', 'SET NULL', 'NO ACTION'], true)) {
            throw new DBMSException("Unsupported foreign key action {$action}.");
        }
        return " ON {$event} {$action}";
    }
}
