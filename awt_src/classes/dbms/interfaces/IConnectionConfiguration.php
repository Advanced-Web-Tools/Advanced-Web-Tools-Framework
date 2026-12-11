<?php

namespace dbms\interfaces;

interface IConnectionConfiguration
{
    /** @return array<string, array{options?: array, bindings?: array, sources?: list<ISourceDefinition>}> */
    public function connections(): array;
}
