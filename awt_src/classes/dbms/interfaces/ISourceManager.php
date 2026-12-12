<?php

namespace dbms\interfaces;

use dbms\field\FieldBlueprint;

interface ISourceManager extends ISchemaEditor
{
    public function define(string $source): ISourceBlueprint;
    public function field(string $name, string $type): FieldBlueprint;
    public function addField(string $source, IFieldDefinition|FieldBlueprint $field, ?array $index = null, ?array $reference = null): void;
    public function modifyField(string $source, IFieldDefinition|FieldBlueprint $field): void;
    /** The logical definition registered on this connection, if available. */
    public function definition(string $source): ?ISourceDefinition;
}
