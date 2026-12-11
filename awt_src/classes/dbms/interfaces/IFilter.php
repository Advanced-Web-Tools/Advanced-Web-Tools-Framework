<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IFilter.php
 * Created: 11/12/2026, 18:30
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace dbms\interfaces;

interface IFilter
{
    public const string EQUAL = 'eq';
    public const string IN = 'in';
    public const string IS_NULL = 'isNull';
    public const string ALL = 'allOf';
    public const string ANY = 'anyOf';
    public const string NOT = 'not';
    public const string BETWEEN = 'between';
    public const string LIKE = 'like';

    public string $operator { get; }
    public ?string $field { get; }
    /** @var list<string|int|float|bool> */
    public array $values { get; }
    /** @var list<IFilter> */
    public array $children { get; }

    public static function eq(string $field, string|int|float|bool $value): static;
    public static function in(string $field, array $values): static;
    public static function isNull(string $field): static;
    public static function allOf(IFilter $first, IFilter ...$rest): static;
    public static function anyOf(IFilter $first, IFilter ...$rest): static;
    public static function not(IFilter $filter): static;
    public static function between(string $field, string|int|float $lower, string|int|float $upper): static;
    /** Case-sensitive pattern. % matches any sequence and _ one character. Backslash escapes either. */
    public static function like(string $field, string $pattern): static;
}
