<?php

namespace dbms\query;

use InvalidArgumentException;

final class LikePattern
{
    /** @return list<array{string, bool}> */
    private static function tokens(string $pattern): array
    {
        $characters = preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY);
        if ($characters === false) {
            throw new InvalidArgumentException('LIKE patterns must be valid UTF-8.');
        }
        $tokens = [];
        for ($index = 0; $index < count($characters); $index++) {
            $character = $characters[$index];
            if ($character === "\\") {
                $literal = $characters[++$index] ?? null;
                if (!in_array($literal, ['%', '_', "\\"], true)) {
                    throw new InvalidArgumentException('A LIKE escape must precede %, _ or a backslash.');
                }
                $tokens[] = [$literal, false];
            } else {
                $tokens[] = [$character, $character === '%' || $character === '_'];
            }
        }
        return $tokens;
    }

    public static function forSql(string $pattern): string
    {
        $normalized = '';
        foreach (self::tokens($pattern) as [$character, $wildcard]) {
            $normalized .= !$wildcard && in_array($character, ['%', '_', '!'], true) ? '!' . $character : $character;
        }
        return $normalized;
    }

    public static function matches(?string $value, string $pattern): ?int
    {
        if ($value === null) {
            return null;
        }
        $regex = '';
        foreach (self::tokens($pattern) as [$character, $wildcard]) {
            $regex .= $wildcard ? ($character === '%' ? '.*' : '.') : preg_quote($character, '~');
        }
        return (int) preg_match('~\A' . $regex . '\z~us', $value);
    }
}
