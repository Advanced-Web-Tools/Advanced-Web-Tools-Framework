<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IFieldDefinition.php
 * Created: 11/12/2026, 17:40
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace dbms\interfaces;

interface IFieldDefinition
{
    public string $name { get; }

    /** Logical type, for example string, integer, decimal, or datetime. */
    public string $type { get; }

    /** Whether the field must be present in the stored record. */
    public bool $required { get; }

    /** Whether the field accepts an explicit null value. */
    public bool $nullable { get; }

    public ?int $length { get; }
    public ?int $precision { get; }
    public ?int $scale { get; }

    /** A null object reference means there is no default. */
    public ?IFieldDefault $defaultValue { get; }

    /** @var list<string|int|float|bool>|null Null means unrestricted. */
    public ?array $allowedValues { get; }

    public ?string $description { get; }
}
