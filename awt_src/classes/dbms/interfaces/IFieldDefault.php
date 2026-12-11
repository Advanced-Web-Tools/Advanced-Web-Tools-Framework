<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: Stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IFieldDefault.php
 * Created: 11/12/2026, 18:00
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */
namespace dbms\interfaces;

interface IFieldDefault
{
    public const string LITERAL = 'literal';
    public const string CURRENT_TIMESTAMP = 'currentTimestamp';
    public const string CURRENT_DATE = 'currentDate';
    public const string CURRENT_TIME = 'currentTime';

    public string $kind { get; }
    public mixed $value { get; }

    public static function dateTime(): static;
    public static function date(): static;
    public static function time(): static;
    public static function integer(int $value = 0): static;
    public static function float(float $value = 0.0): static;
    public static function boolean(bool $value = false): static;
    public static function string(string $value = ''): static;
    public static function array(array $value = []): static;
    public static function null(): static;
}
