<?php

namespace dbms\interfaces;

interface ISourceManager extends ISchemaEditor
{
    public function define(string $source): ISourceBlueprint;
    /** The logical definition registered on this connection, if available. */
    public function definition(string $source): ?ISourceDefinition;
}
