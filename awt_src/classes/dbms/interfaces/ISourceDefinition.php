<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: ISourceDefinition.php
 * Created: 11/12/2026, 18:09
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace dbms\interfaces;

interface ISourceDefinition
{
    public string $name { get; }

    /** @var list<IFieldDefinition> */
    public array $fields { get; }

    /** @var list<string> Ordered field names, empty when no key is declared. */
    public array $primaryKeyFields { get; }

    /** @var list<array{name: string, fields: non-empty-list<string>, unique: bool}> */
    public array $indexes { get; }

    /**
     * @var list<array{
     *     name: string,
     *     fields: non-empty-list<string>,
     *     referencedSource: string,
     *     referencedFields: non-empty-list<string>,
     *     onDelete: ?string,
     *     onUpdate: ?string
     * }>
     */
    public array $foreignKeys { get; }

    public ?string $description { get; }
}