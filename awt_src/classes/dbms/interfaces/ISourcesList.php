<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: ISourcesList.php
 * Created: 11/12/2026, 18:37
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace dbms\interfaces;

interface ISourcesList
{
    public array $sources { get; }
    public function getSources(): array;
    public function findSource(string $source): ?ISourceDefinition;
    public function addSource(ISourceDefinition $source): bool;
    public function removeSource(string $source): bool;
}