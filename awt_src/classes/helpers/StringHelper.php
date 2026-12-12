<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: StringHelper.php
 * Created: 11/12/2026, 21:24
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace helpers;

use helpers\interface\IStringHelper;

class StringHelper implements IStringHelper
{
    /**
     * Determine if input string is snake cased
     * @param string $input
     * @return bool
     */
    public static function isSnakeCase(string $input): bool
    {
        return (bool)preg_match('/^[a-z0-9]+(?:_[a-z0-9]+)*$/', $input);
    }


    /**
     * Determine if input string is camel cased
     * @param string $input
     * @return bool
     */
    public static function isCamelCase(string $input): bool
    {
        return (bool)preg_match('/^[a-z][a-z0-9]*(?:[A-Z][a-z0-9]*)*$/', $input);
    }


    /**
     * Change camel case string to snake case
     * @param string $input
     * @return string
     */
    public static function camelToSnake(string $input): string
    {
        if (self::isSnakeCase($input)) {
            return $input;
        }

        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $input);
        return strtolower($snake);
    }


    /**
     * Change snake case string to camel case
     * @param string $input
     * @return string
     */
    public static function snakeToCamel(string $input): string
    {
        if (self::isCamelCase($input)) {
            return $input;
        }

        return preg_replace('/_([a-z])/', strtoupper('$1'), $input);
    }

    /**
     * Check if input string is empty, spaces are included
     * @param string $input
     * @return bool
     */
    public static function empty(string $input): bool
    {
        return empty(trim($input));
    }

}