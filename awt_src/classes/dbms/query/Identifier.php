<?php

namespace dbms\query;

use InvalidArgumentException;

final class Identifier
{
    public static function name(string $name): string
    {
        if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name)) {
            throw new InvalidArgumentException("Invalid database identifier {$name}.");
        }
        return $name;
    }

    /** @return list<string> */
    public static function field(string $name): array
    {
        $parts = explode('.', $name, 2);
        return array_map(self::name(...), $parts);
    }
}
