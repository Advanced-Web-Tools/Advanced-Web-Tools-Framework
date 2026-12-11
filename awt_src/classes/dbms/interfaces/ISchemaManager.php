<?php

namespace dbms\interfaces;

interface ISchemaManager
{
    public function create(ISourceDefinition $source): void;
    public function drop(string $source): void;
}
