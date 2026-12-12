<?php

namespace dbms\source;

use dbms\exceptions\ProviderException;
use dbms\exceptions\SourceException;
use dbms\exceptions\FieldException;
use Closure;
use dbms\field\FieldBlueprint;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IOwnedSourceDefinition;
use dbms\interfaces\ISchemaEditor;
use dbms\interfaces\ISchemaManager;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISourceBlueprint;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourceManager;
use dbms\interfaces\ISourcesList;
use dbms\provider\sql\ISqlSchemaStatements;
use Throwable;

class SourceManager implements ISourceManager, ISqlSchemaStatements
{
    public function __construct(
        private readonly ISchemaManager $backend,
        private readonly IServiceResolver $services,
        private readonly Closure $beforeChange,
        private readonly Closure $afterChange,
        private readonly ISourcesList $sources,
        private readonly ?SourceRegistry $registry = null,
    ) {}

    public function define(string $source): ISourceBlueprint
    {
        $blueprint = $this->services->implementation(ISourceBlueprint::class);
        return new $blueprint($source, $this, $this->services);
    }

    public function field(string $name, string $type): FieldBlueprint
    {
        return new FieldBlueprint($name, $type, $this->services->implementation(IFieldDefinition::class));
    }

    public function definition(string $source): ?ISourceDefinition { return $this->sources->findSource($source); }

    public function create(ISourceDefinition $source): void
    {
        $owner = $source instanceof IOwnedSourceDefinition ? $source->ownerId : null;
        if ($owner === null || $owner === 0) {
            $this->change($this->backend->create(...), $source);
            return;
        }

        $registry = $this->registry;
        if (!$registry?->isAvailable()) {
            throw new SourceException('Install the AWT registry before creating a source owned by a package.');
        }
        if ($registry->tableExists($source->name)) {
            throw new SourceException("Source {$source->name} is already in the AWT registry.");
        }

        $this->change($this->backend->create(...), $source);
        $columns = [];
        foreach ($source->fields as $field) {
            $columns[$field->name] = $field->type;
        }
        try {
            $registry->registerSource($source->name, $owner, $columns);
        } catch (Throwable $error) {
            try {
                $this->change($this->backend->drop(...), $source->name);
            } catch (Throwable $cleanupError) {
                throw new SourceException(
                    "Could not register {$source->name} or roll back its creation: {$cleanupError->getMessage()}",
                    previous: $error,
                );
            }
            throw $error;
        }
    }

    public function drop(string $source): void
    {
        $registryId = $this->registryId($source);
        if ($registryId === null || $this->sourceExists($source)) {
            $this->change($this->backend->drop(...), $source);
        } else {
            ($this->beforeChange)();
            $this->sources->removeSource($source);
        }
        if ($registryId !== null) {
            $this->registry->unregisterTable($source);
        }
    }

    public function sourceExists(string $source): bool { return $this->editor()->sourceExists($source); }
    public function fieldExists(string $source, string $field): bool { return $this->editor()->fieldExists($source, $field); }
    public function renameSource(string $source, string $name): void
    {
        $registryId = $this->registryId($source);
        if ($source !== $name && $this->registryId($name) !== null) {
            throw new SourceException("Source {$name} is already in the AWT registry.");
        }
        $this->change($this->editor()->renameSource(...), $source, $name);
        if ($registryId !== null) {
            $this->registry->renameTable($source, $name);
        }
    }

    public function addField(string $source, IFieldDefinition|FieldBlueprint $field, ?array $index = null, ?array $reference = null): void
    {
        if ($field instanceof FieldBlueprint) {
            if ($field->isPrimary()) {
                throw new FieldException('Declare primary key fields when creating a source.');
            }
            $fieldIndex = $field->indexDefinition($source);
            if ($index !== null && $fieldIndex !== null) {
                throw new FieldException('Declare the index either on the field or in addField().');
            }
            $index ??= $fieldIndex;
            $field = $field->build($this->services->implementation(IFieldDefinition::class));
        }
        $registryId = $this->registryId($source);
        $this->change($this->editor()->addField(...), $source, $field, $index, $reference);
        if ($registryId !== null) {
            $this->registry->registerColumn($registryId, $field->name, $field->type);
        }
    }

    public function renameField(string $source, string $field, string $name): void
    {
        $registryId = $this->registryId($source);
        $this->change($this->editor()->renameField(...), $source, $field, $name);
        if ($registryId !== null) {
            $this->registry->renameColumn($source, $field, $name);
        }
    }

    public function modifyField(string $source, IFieldDefinition|FieldBlueprint $field): void
    {
        if ($field instanceof FieldBlueprint) {
            if ($field->isPrimary() || $field->indexDefinition($source) !== null) {
                throw new FieldException('Change keys and indexes separately from field definitions.');
            }
            $field = $field->build($this->services->implementation(IFieldDefinition::class));
        }
        $registryId = $this->registryId($source);
        $this->change($this->editor()->modifyField(...), $source, $field);
        if ($registryId !== null) {
            $this->registry->updateColumnType($source, $field->name, $field->type);
        }
    }

    public function dropField(string $source, string $field): void
    {
        $registryId = $this->registryId($source);
        if ($registryId === null || $this->fieldExists($source, $field)) {
            $this->change($this->editor()->dropField(...), $source, $field);
        } else {
            ($this->beforeChange)();
        }
        if ($registryId !== null) {
            $this->registry->unregisterColumn($source, $field);
        }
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

    private function registryId(string $source): ?int
    {
        if (in_array($source, [SourceRegistry::TABLES, SourceRegistry::COLUMNS], true)
            || !$this->backend instanceof ISchemaEditor || !$this->registry?->isAvailable()) {
            return null;
        }
        return $this->registry->getTableId($source);
    }

    private function change(Closure $operation, mixed ...$arguments): void
    {
        ($this->beforeChange)();
        $operation(...$arguments);
        ($this->afterChange)();
    }
}
