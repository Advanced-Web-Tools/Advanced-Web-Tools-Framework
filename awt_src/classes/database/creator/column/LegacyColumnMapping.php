<?php

namespace database\creator\column;

use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use LogicException;

/** Translate portable parts of ColumnCreator definitions for structured schema providers. */
final class LegacyColumnMapping
{
    public function __construct(private readonly IDatabaseConnection $connection) {}

    public function field(ColumnDefinition $column): IFieldDefinition
    {
        if ($column->unsigned || $column->after !== '') {
            throw new LogicException("Field {$column->name} requires a native SQL declaration.");
        }
        $type = match (strtoupper($column->type)) {
            'INT', 'INTEGER', 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'BIGINT' => 'integer',
            'FLOAT', 'DOUBLE', 'REAL' => 'float',
            'BOOLEAN', 'BOOL' => 'boolean',
            'VARCHAR', 'CHAR', 'TEXT', 'TINYTEXT', 'MEDIUMTEXT', 'LONGTEXT', 'ENUM' => 'string',
            'DATE' => 'date',
            'TIME' => 'time',
            'DATETIME', 'TIMESTAMP' => 'datetime',
            'JSON' => 'array',
            default => throw new LogicException("Field type {$column->type} requires a native SQL declaration."),
        };
        $length = in_array(strtoupper($column->type), ['VARCHAR', 'CHAR'], true) ? (int) $column->length : null;
        $definition = $this->connection->fieldDefinitions();
        $arguments = [
            $column->name, $type, true, $column->nullable, $length, null, null,
            $this->defaultValue($column, $type), $column->enumValues ?: null, $column->comment ?: null,
        ];
        if ($column->autoIncrement) {
            $arguments[] = true;
        }
        return new $definition(...$arguments);
    }

    public function index(string $source, ColumnDefinition $column): ?array
    {
        return match ($column->index) {
            'INDEX', 'UNIQUE' => [
                'name' => "idx_{$source}_{$column->name}",
                'fields' => [$column->name],
                'unique' => $column->index === 'UNIQUE',
            ],
            default => null,
        };
    }

    public function reference(string $source, ColumnDefinition $column): ?array
    {
        if ($column->foreignKeyTable === null || $column->foreignKeyColumn === null) {
            return null;
        }
        return [
            'name' => "fk_{$source}_{$column->name}",
            'fields' => [$column->name],
            'referencedSource' => $column->foreignKeyTable,
            'referencedFields' => [$column->foreignKeyColumn],
            'onDelete' => $column->onDelete,
            'onUpdate' => $column->onUpdate,
        ];
    }

    private function defaultValue(ColumnDefinition $column, string $type): ?IFieldDefault
    {
        $value = $column->default;
        if ($value === '') {
            return null;
        }
        $default = $this->connection->fieldDefaults();
        $keyword = strtoupper($value);
        if (in_array($keyword, ['NULL', 'NOW()', 'CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME'], true)) {
            return match ($keyword) {
                'NULL' => $default::null(),
                'NOW()', 'CURRENT_TIMESTAMP' => $default::dateTime(),
                'CURRENT_DATE' => $default::date(),
                'CURRENT_TIME' => $default::time(),
            };
        }

        $literal = match ($type) {
            'integer' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
            'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
            'boolean' => match ($keyword) { 'TRUE', '1' => true, 'FALSE', '0' => false, default => null },
            'array' => !$column->defaultAsDefined ? json_decode($value, true) : null,
            default => !$column->defaultAsDefined ? $value : null,
        };
        if ($literal === null || ($type === 'array' && !is_array($literal))) {
            throw new LogicException("Default for {$column->name} requires a native SQL declaration.");
        }
        return in_array($type, ['date', 'time', 'datetime'], true)
            ? $default::string($literal)
            : $default::$type($literal);
    }
}
