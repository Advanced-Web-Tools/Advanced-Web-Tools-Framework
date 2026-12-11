<?php

namespace dbms\query;

use dbms\exceptions\FieldException;
use dbms\exceptions\QueryException;
use dbms\exceptions\SourceException;

final class Identifier
{
    public static function name(string $name): string
    {
        if (!self::valid($name)) {
            throw new QueryException("Invalid database identifier {$name}.");
        }
        return $name;
    }

    public static function source(string $name): string
    {
        if (!self::valid($name)) {
            throw new SourceException("Invalid source name {$name}.");
        }
        return $name;
    }

    public static function fieldName(string $name): string
    {
        if (!self::valid($name)) {
            throw new FieldException("Invalid field name {$name}.");
        }
        return $name;
    }

    /** @return list<string> */
    public static function field(string $name): array
    {
        $parts = explode('.', $name, 2);
        return array_map(self::fieldName(...), $parts);
    }

    private static function valid(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1;
    }
}
