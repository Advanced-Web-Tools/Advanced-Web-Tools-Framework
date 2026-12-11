<?php

namespace dbms\provider\sql;

use dbms\exceptions\FieldException;
use dbms\exceptions\SourceException;
use Closure;
use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IIdentityField;
use dbms\interfaces\ISourceDefinition;
use dbms\query\Identifier;

final class SqlSchema
{
    public function __construct(
        private readonly ISqlCompiler $compiler,
        private readonly string $driver,
        private readonly Closure $quote,
    ) {}

    /** @return list<string> */
    public function create(ISourceDefinition $source): array
    {
        $name = $this->compiler->identifier(Identifier::source($source->name));
        $columns = [];
        $identity = null;
        foreach ($source->fields as $field) {
            $key = in_array($field->name, $source->primaryKeyFields, true);
            if ($key && (!$field->required || $field->nullable || !in_array($field->type, ['integer', 'string'], true))) {
                throw new FieldException('Primary key fields must be required integer or string fields.');
            }
            if ($field instanceof IIdentityField && $field->generated) {
                if ($source->primaryKeyFields !== [$field->name] || $field->type !== 'integer' || $field->defaultValue !== null) {
                    throw new FieldException('A generated identifier requires a single integer primary key without a default.');
                }
                $identity = $field->name;
            }
            $columns[] = $this->column($field, $identity === $field->name);
        }

        if ($source->primaryKeyFields !== [] && !($identity !== null && $this->driver === 'sqlite')) {
            $columns[] = 'PRIMARY KEY (' . $this->fieldList($source->primaryKeyFields) . ')';
        }
        foreach ($source->foreignKeys as $key) {
            $columns[] = $this->foreignKey($key);
        }

        $indexes = [];
        foreach ($source->indexes as $index) {
            if ($this->driver === 'mysql') {
                $columns[] = $this->inlineIndex($index);
            } else {
                $indexes[] = $this->createIndex($source->name, $index);
            }
        }

        $options = $this->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' : '';
        return ['CREATE TABLE ' . $name . ' (' . implode(', ', $columns) . ')' . $options, ...$indexes];
    }

    public function renameSource(string $source, string $name): string
    {
        return $this->alter($source) . 'RENAME TO ' . $this->compiler->identifier($name);
    }

    /** @return list<string> */
    public function addField(string $source, IFieldDefinition $field, ?array $index, ?array $reference): array
    {
        if ($field instanceof IIdentityField && $field->generated) {
            throw new FieldException('Declare a generated identifier when creating a source.');
        }
        $column = $this->column($field);
        if ($this->driver === 'sqlite' && $reference !== null) {
            if ($reference['fields'] !== [$field->name] || count($reference['referencedFields']) !== 1) {
                throw new FieldException('An added SQLite field can only reference one field.');
            }
            $column .= ' CONSTRAINT ' . $this->compiler->identifier($reference['name']) . ' ' . $this->reference($reference);
        }

        $actions = ['ADD COLUMN ' . $column];
        if ($reference !== null && $this->driver !== 'sqlite') {
            $actions[] = 'ADD ' . $this->foreignKey($reference);
        }
        if ($index !== null && $this->driver === 'mysql') {
            $actions[] = 'ADD ' . $this->inlineIndex($index);
        }

        $statements = [$this->alter($source) . implode(', ', $actions)];
        if ($index !== null && $this->driver !== 'mysql') {
            $statements[] = $this->createIndex($source, $index);
        }
        return $statements;
    }

    public function renameField(string $source, string $field, string $name): string
    {
        return $this->alter($source) . 'RENAME COLUMN ' . $this->compiler->identifier($field)
            . ' TO ' . $this->compiler->identifier($name);
    }

    /** @return list<string> */
    public function modifyField(string $source, IFieldDefinition $field): array
    {
        if ($field instanceof IIdentityField && $field->generated) {
            throw new FieldException('Changing a generated identifier is unsupported.');
        }
        $alter = $this->alter($source);
        if ($this->driver === 'mysql') {
            return [$alter . 'MODIFY COLUMN ' . $this->column($field)];
        }
        if ($this->driver === 'sqlite') {
            throw new FieldException('Changing an existing SQLite field definition requires a source migration.');
        }

        $name = $this->compiler->identifier($field->name);
        $prefix = $alter . "ALTER COLUMN {$name} ";
        $statements = [
            $prefix . 'DROP DEFAULT',
            $prefix . 'TYPE ' . $this->type($field),
            $prefix . ($field->required && !$field->nullable ? 'SET' : 'DROP') . ' NOT NULL',
        ];
        $default = $this->defaultExpression($field);
        if ($default !== null) {
            $statements[] = $prefix . 'SET DEFAULT ' . $default;
        }
        return $statements;
    }

    public function dropField(string $source, string $field): string
    {
        return $this->alter($source) . 'DROP COLUMN ' . $this->compiler->identifier($field);
    }

    public function createIndex(string $source, array $index): string
    {
        $table = $this->compiler->identifier($source);
        $name = $this->compiler->identifier($index['name']);
        $unique = $index['unique'] ? 'UNIQUE ' : '';
        return "CREATE {$unique}INDEX {$name} ON {$table} (" . $this->fieldList($index['fields']) . ')';
    }

    public function dropIndex(string $source, string $name): string
    {
        $index = $this->compiler->identifier($name);
        return 'DROP INDEX ' . $index
            . ($this->driver === 'mysql' ? ' ON ' . $this->compiler->identifier($source) : '');
    }

    private function alter(string $source): string
    {
        return 'ALTER TABLE ' . $this->compiler->identifier($source) . ' ';
    }

    private function inlineIndex(array $index): string
    {
        return ($index['unique'] ? 'UNIQUE ' : '') . 'INDEX ' . $this->compiler->identifier($index['name'])
            . ' (' . $this->fieldList($index['fields']) . ')';
    }

    private function foreignKey(array $key): string
    {
        if (count($key['fields']) !== count($key['referencedFields'])) {
            throw new SourceException('Foreign keys must reference the same number of fields.');
        }
        return 'CONSTRAINT ' . $this->compiler->identifier($key['name'])
            . ' FOREIGN KEY (' . $this->fieldList($key['fields']) . ') ' . $this->reference($key);
    }

    private function reference(array $key): string
    {
        return 'REFERENCES ' . $this->compiler->identifier($key['referencedSource'])
            . ' (' . $this->fieldList($key['referencedFields']) . ')'
            . $this->action('DELETE', $key['onDelete'] ?? null) . $this->action('UPDATE', $key['onUpdate'] ?? null);
    }

    private function column(IFieldDefinition $field, bool $identity = false): string
    {
        $column = $this->compiler->identifier(Identifier::fieldName($field->name)) . ' ' . $this->type($field);
        if ($identity) {
            $column .= match ($this->driver) {
                'sqlite' => ' PRIMARY KEY AUTOINCREMENT',
                'pgsql' => ' GENERATED BY DEFAULT AS IDENTITY',
                'mysql' => ' AUTO_INCREMENT',
            };
        }
        if ($field->required && !$field->nullable) {
            $column .= ' NOT NULL';
        }
        $default = $this->defaultExpression($field);
        return $default === null ? $column : $column . ' DEFAULT ' . $default;
    }

    private function type(IFieldDefinition $field): string
    {
        if ($field->length !== null && ($field->type !== 'string' || $field->length < 1)) {
            throw new FieldException('Only string fields accept a positive length.');
        }
        if ($field->precision !== null || $field->scale !== null) {
            throw new FieldException('The SQL schema does not support fixed-precision fields.');
        }
        return match ($field->type) {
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
            default => throw new FieldException("Unsupported SQL field type {$field->type}."),
        };
    }

    private function defaultExpression(IFieldDefinition $field): ?string
    {
        $default = $field->defaultValue;
        if ($default === null) {
            return null;
        }
        if ($default->kind === IFieldDefault::LITERAL) {
            $value = SqlValues::toStorage($field, $default->value);
            return match (true) {
                $value === null => 'NULL',
                is_bool($value) => $value ? 'TRUE' : 'FALSE',
                is_int($value), is_float($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                default => ($this->quote)($value) ?: throw new FieldException('Unable to quote a field default.'),
            };
        }

        [$type, $keyword, $format] = match ($default->kind) {
            IFieldDefault::CURRENT_TIMESTAMP => ['datetime', 'TIMESTAMP', 'YYYY-MM-DD HH24:MI:SS'],
            IFieldDefault::CURRENT_DATE => ['date', 'DATE', 'YYYY-MM-DD'],
            IFieldDefault::CURRENT_TIME => ['time', 'TIME', 'HH24:MI:SS'],
            default => throw new FieldException("Unsupported default for {$field->name}."),
        };
        if ($field->type !== $type) {
            throw new FieldException("The default for {$field->name} requires the {$type} type.");
        }
        return match ($this->driver) {
            'sqlite' => 'CURRENT_' . $keyword,
            'mysql' => '(UTC_' . $keyword . '())',
            'pgsql' => "(TO_CHAR(CURRENT_TIMESTAMP AT TIME ZONE 'UTC', '{$format}'))",
        };
    }

    private function fieldList(array $names): string
    {
        if ($names === []) {
            throw new SourceException('A key or index requires one or more fields.');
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
            throw new SourceException("Unsupported foreign key action {$action}.");
        }
        return " ON {$event} {$action}";
    }
}
