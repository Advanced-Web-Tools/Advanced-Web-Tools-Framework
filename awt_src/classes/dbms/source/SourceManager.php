<?php

namespace dbms\source;

use dbms\exceptions\ProviderException;
use Closure;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\ISchemaEditor;
use dbms\interfaces\ISchemaManager;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISourceBlueprint;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourceManager;
use dbms\interfaces\ISourcesList;
use dbms\provider\sql\ISqlSchemaStatements;

class SourceManager implements ISourceManager, ISqlSchemaStatements
{
    public function __construct(
        private readonly ISchemaManager $backend,
        private readonly IServiceResolver $services,
        private readonly Closure $beforeChange,
        private readonly Closure $afterChange,
        private readonly ISourcesList $sources,
    ) {}

    public function define(string $source): ISourceBlueprint
    {
        $blueprint = $this->services->implementation(ISourceBlueprint::class);
        return new $blueprint($source, $this, $this->services);
    }

    public function definition(string $source): ?ISourceDefinition { return $this->sources->findSource($source); }

    public function create(ISourceDefinition $source): void { $this->change($this->backend->create(...), $source); }
    public function drop(string $source): void { $this->change($this->backend->drop(...), $source); }
    public function sourceExists(string $source): bool { return $this->editor()->sourceExists($source); }
    public function fieldExists(string $source, string $field): bool { return $this->editor()->fieldExists($source, $field); }
    public function renameSource(string $source, string $name): void { $this->change($this->editor()->renameSource(...), $source, $name); }

    public function addField(string $source, IFieldDefinition $field, ?array $index = null, ?array $reference = null): void
    {
        $this->change($this->editor()->addField(...), $source, $field, $index, $reference);
    }

    public function renameField(string $source, string $field, string $name): void
    {
        $this->change($this->editor()->renameField(...), $source, $field, $name);
    }

    public function modifyField(string $source, IFieldDefinition $field): void
    {
        $this->change($this->editor()->modifyField(...), $source, $field);
    }

    public function dropField(string $source, string $field): void
    {
        $this->change($this->editor()->dropField(...), $source, $field);
    }

    public function addIndex(string $source, string $name, array $fields, bool $unique = false): void
    {
        $this->change($this->editor()->addIndex(...), $source, $name, $fields, $unique);
    }

    public function dropIndex(string $source, string $name): void
    {
        $this->change($this->editor()->dropIndex(...), $source, $name);
    }

    public function supportsSqlSchemaStatements(): bool
    {
        return $this->backend instanceof ISqlSchemaStatements && $this->backend->supportsSqlSchemaStatements();
    }

    public function executeSqlSchemaStatements(array $statements): void
    {
        if (!$this->supportsSqlSchemaStatements()) {
            throw new ProviderException('This provider does not support SQL schema declarations.');
        }
        $this->change($this->backend->executeSqlSchemaStatements(...), $statements);
    }

    private function editor(): ISchemaEditor
    {
        if (!$this->backend instanceof ISchemaEditor) {
            throw new ProviderException('This provider does not support source inspection or alteration.');
        }
        return $this->backend;
    }

    private function change(Closure $operation, mixed ...$arguments): void
    {
        ($this->beforeChange)();
        $operation(...$arguments);
        ($this->afterChange)();
    }
}
