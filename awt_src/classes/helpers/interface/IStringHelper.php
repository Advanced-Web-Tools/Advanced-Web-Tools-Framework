<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IStringHelper.php
 * Created: 11/12/2026, 21:46
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace helpers\interface;

interface IStringHelper
{
    public static function isSnakeCase(string $input): bool;
    public static function isCamelCase(string $input): bool;
    public static function snakeToCamel(string $input): string;
    public static function camelToSnake(string $input): string;
    public static function empty(string $input): bool;
}