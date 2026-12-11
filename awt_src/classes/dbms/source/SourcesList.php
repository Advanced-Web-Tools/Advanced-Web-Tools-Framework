<?php

namespace dbms\source;

use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourcesList;

class SourcesList implements ISourcesList
{
    /** @var array<string, ISourceDefinition> */
    public private(set) array $sources = [];

    public function getSources(): array
    {
        return $this->sources;
    }

    public function findSource(string $source): ?ISourceDefinition
    {
        return $this->sources[$source] ?? null;
    }

    public function addSource(ISourceDefinition $source): bool
    {
        if (isset($this->sources[$source->name])) {
            return false;
        }
        $this->sources[$source->name] = $source;
        return true;
    }

    public function removeSource(string $source): bool
    {
        if (!isset($this->sources[$source])) {
            return false;
        }
        unset($this->sources[$source]);
        return true;
    }
}
