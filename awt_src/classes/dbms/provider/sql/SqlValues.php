<?php

namespace dbms\provider\sql;

use dbms\exceptions\DBMSException;
use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\ISourceDefinition;
use InvalidArgumentException;

final class SqlValues
{
    public static function prepare(?ISourceDefinition $source, array $record, bool $insert): array
    {
        if ($source === null) {
            foreach ($record as $value) {
                self::assertScalar($value);
            }
            return $record;
        }

        $fields = [];
        foreach ($source->fields as $field) {
            $fields[$field->name] = $field;
        }
        if ($insert) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            foreach ($fields as $name => $field) {
                if (array_key_exists($name, $record)) {
                    continue;
                }
                if ($field->defaultValue !== null) {
                    $record[$name] = match ($field->defaultValue->kind) {
                        IFieldDefault::LITERAL => $field->defaultValue->value,
                        IFieldDefault::CURRENT_TIMESTAMP => $now->format('Y-m-d H:i:s'),
                        IFieldDefault::CURRENT_DATE => $now->format('Y-m-d'),
                        IFieldDefault::CURRENT_TIME => $now->format('H:i:s'),
                        default => throw new DBMSException("Unsupported default for {$name}."),
                    };
                } elseif ($field->required) {
                    throw new InvalidArgumentException("Missing required field {$name}.");
                }
            }
        }
        foreach ($record as $name => $value) {
            $field = $fields[$name] ?? throw new InvalidArgumentException("Unknown field {$name}.");
            if (!$insert && in_array($name, $source->primaryKeyFields, true)) {
                throw new InvalidArgumentException("Primary key field {$name} cannot be updated.");
            }
            $record[$name] = self::toStorage($field, $value);
        }
        return $record;
    }

    public static function assertComparison(IFieldDefinition $field, mixed $value): void
    {
        if ($field->type === 'array' || $value === null) {
            throw new InvalidArgumentException("Field {$field->name} does not accept this comparison.");
        }
        self::assertType($field, $value);
    }

    public static function toStorage(IFieldDefinition $field, mixed $value): mixed
    {
        if ($value === null) {
            if (!$field->nullable) {
                throw new InvalidArgumentException("Field {$field->name} is not nullable.");
            }
            return null;
        }

        self::assertType($field, $value);
        if ($field->allowedValues !== null && !in_array($value, $field->allowedValues, true)) {
            throw new InvalidArgumentException("Value is outside the allowed set for {$field->name}.");
        }
        if ($field->type === 'string' && $field->length !== null && preg_match_all('/./us', $value) > $field->length) {
            throw new InvalidArgumentException("Value exceeds the length of {$field->name}.");
        }
        return $field->type === 'array' ? json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) : $value;
    }

    public static function fromStorage(IFieldDefinition $field, mixed $value): mixed
    {
        return $value === null ? null : match ($field->type) {
            'integer' => (int) $value,
            'float' => (float) $value,
            'boolean' => $value === true || in_array($value, [1, '1', 't'], true),
            'array' => json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR),
            default => (string) $value,
        };
    }

    private static function assertType(IFieldDefinition $field, mixed $value): void
    {
        $valid = match ($field->type) {
            'integer' => is_int($value),
            'float' => is_float($value) && is_finite($value),
            'boolean' => is_bool($value),
            'array' => is_array($value),
            'string' => is_string($value) && preg_match('//u', $value) === 1 && !str_contains($value, "\0"),
            'date' => is_string($value) && self::isTemporal($value, 'Y-m-d'),
            'time' => is_string($value) && self::isTemporal($value, 'H:i:s'),
            'datetime' => is_string($value) && self::isTemporal($value, 'Y-m-d H:i:s'),
            default => throw new DBMSException("Unsupported field type {$field->type}."),
        };
        if (!$valid) {
            throw new InvalidArgumentException("Expected {$field->type} for field {$field->name}.");
        }
    }

    private static function isTemporal(string $value, string $format): bool
    {
        if (str_contains($value, "\0")) {
            return false;
        }
        $time = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
        return $time !== false && $time->format($format) === $value;
    }

    private static function assertScalar(mixed $value): void
    {
        if (($value !== null && !is_scalar($value)) || (is_float($value) && !is_finite($value))) {
            throw new InvalidArgumentException('Use a field definition to store structured values.');
        }
    }
}
