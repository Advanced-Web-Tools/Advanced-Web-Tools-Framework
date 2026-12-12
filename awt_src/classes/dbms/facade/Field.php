<?php

namespace dbms\facade;

use dbms\exceptions\FieldException;
use dbms\field\FieldBlueprint;
use ReflectionType;

final class Field
{
    public static function fromType(string|ReflectionType $type, string $key): FieldBlueprint
    {
        $name = strtolower(trim((string) $type));
        $nullable = str_starts_with($name, '?');
        $name = $nullable ? substr($name, 1) : $name;

        $types = array_map(trim(...), explode('|', $name));
        if (count($types) === 2 && in_array('null', $types, true)) {
            $names = array_values(array_diff($types, ['null']));
            $name = $names[0] ?? $name;
            $nullable = true;
        }

        $field = match ($name) {
            'int', 'integer' => self::INT($key),
            'float', 'double' => self::FLOAT($key),
            'bool', 'boolean', 'true', 'false' => self::BOOLEAN($key),
            'string', 'mixed', 'null' => self::TEXT($key),
            'array' => self::JSON($key),
            default => throw new FieldException("PHP type {$type} cannot be mapped to a field."),
        };

        return $nullable || $name === 'null' ? $field->nullable() : $field;
    }

    public static function INT(string $name): FieldBlueprint
    {
        return new FieldBlueprint($name, 'integer');
    }

    public static function BIGINT(string $name): FieldBlueprint
    {
        return self::INT($name);
    }

    public static function VARCHAR(string $name, int $length): FieldBlueprint
    {
        return (new FieldBlueprint($name, 'string'))->length($length);
    }

    public static function TEXT(string $name): FieldBlueprint
    {
        return new FieldBlueprint($name, 'string');
    }

    public static function BOOLEAN(string $name): FieldBlueprint
    {
        return new FieldBlueprint($name, 'boolean');
    }

    public static function FLOAT(string $name): FieldBlueprint
    {
        return new FieldBlueprint($name, 'float');
    }

    public static function DOUBLE(string $name): FieldBlueprint
    {
        return self::FLOAT($name);
    }

    public static function DATE(string $name): FieldBlueprint
    {
        return new FieldBlueprint($name, 'date');
    }

    public static function TIME(string $name): FieldBlueprint
    {
        return new FieldBlueprint($name, 'time');
    }

    public static function DATETIME(string $name): FieldBlueprint
    {
        return new FieldBlueprint($name, 'datetime');
    }

    public static function JSON(string $name): FieldBlueprint
    {
        return new FieldBlueprint($name, 'array');
    }
}
