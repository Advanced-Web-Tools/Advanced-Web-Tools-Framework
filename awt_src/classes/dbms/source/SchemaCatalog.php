<?php

namespace dbms\source;

use dbms\exceptions\FieldException;
use dbms\exceptions\SourceException;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IOwnedSourceDefinition;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourcesList;

final class SchemaCatalog
{
    public function __construct(private readonly ISourcesList $sources) {}

    /** @return array<string, ISourceDefinition> */
    public function renameSource(string $source, string $name): array
    {
        $changes = [];
        foreach ($this->sources->getSources() as $definition) {
            $keys = $definition->foreignKeys;
            foreach ($keys as &$key) {
                if ($key['referencedSource'] === $source) {
                    $key['referencedSource'] = $name;
                }
            }
            unset($key);
            if ($definition->name === $source || $keys !== $definition->foreignKeys) {
                $changes[$definition->name] = $this->copy(
                    $definition,
                    name: $definition->name === $source ? $name : null,
                    foreignKeys: $keys,
                );
            }
        }
        return $changes;
    }

    /** @return array<string, ISourceDefinition> */
    public function renameField(string $source, string $field, string $name): array
    {
        $changes = [];
        $rename = static fn(array $fields): array => array_map(
            static fn(string $part): string => $part === $field ? $name : $part,
            $fields,
        );

        foreach ($this->sources->getSources() as $definition) {
            $local = $source === $definition->name;
            $keys = $definition->foreignKeys;
            foreach ($keys as &$key) {
                if ($local) {
                    $key['fields'] = $rename($key['fields']);
                }
                if ($key['referencedSource'] === $source) {
                    $key['referencedFields'] = $rename($key['referencedFields']);
                }
            }
            unset($key);

            if ($local) {
                $fields = array_map(
                    static fn(IFieldDefinition $item): IFieldDefinition => $item->name === $field ? new RenamedField($name, $item) : $item,
                    $definition->fields,
                );
                $indexes = $definition->indexes;
                foreach ($indexes as &$index) {
                    $index['fields'] = $rename($index['fields']);
                }
                unset($index);
                $changes[$definition->name] = $this->copy($definition, fields: $fields,
                    primaryKey: $rename($definition->primaryKeyFields), indexes: $indexes, foreignKeys: $keys);
            } elseif ($keys !== $definition->foreignKeys) {
                $changes[$definition->name] = $this->copy($definition, foreignKeys: $keys);
            }
        }
        return $changes;
    }

    public function assertDroppable(string $source, ?string $field = null): void
    {
        foreach ($this->sources->getSources() as $definition) {
            foreach ($definition->foreignKeys as $key) {
                $referenced = $key['referencedSource'] === $source
                    && ($field === null ? $definition->name !== $source : in_array($field, $key['referencedFields'], true));
                $local = $field !== null && $definition->name === $source && in_array($field, $key['fields'], true);
                if ($referenced || $local) {
                    $error = $field === null ? SourceException::class : FieldException::class;
                    throw new $error("Schema change would remove a field or source used by foreign key {$key['name']}.");
                }
            }
        }
        $definition = $this->sources->findSource($source);
        if ($definition === null || $field === null) {
            return;
        }
        if (in_array($field, $definition->primaryKeyFields, true)) {
            throw new FieldException('A primary key field cannot be dropped.');
        }
        foreach ($definition->indexes as $index) {
            if (in_array($field, $index['fields'], true)) {
                throw new FieldException("Drop index {$index['name']} before dropping {$field}.");
            }
        }
    }

    public function copy(
        ISourceDefinition $source,
        ?string $name = null,
        ?array $fields = null,
        ?array $primaryKey = null,
        ?array $indexes = null,
        ?array $foreignKeys = null,
    ): ISourceDefinition {
        return new SourceDefinition(
            $name ?? $source->name, $fields ?? $source->fields, $primaryKey ?? $source->primaryKeyFields,
            $indexes ?? $source->indexes, $foreignKeys ?? $source->foreignKeys, $source->description,
            $source instanceof IOwnedSourceDefinition ? $source->ownerId : null,
        );
    }

    /** @param array<string, ISourceDefinition> $changes */
    public function apply(array $changes): void
    {
        foreach ($changes as $old => $definition) {
            $this->sources->removeSource($old);
            $this->sources->addSource($definition);
        }
    }
}
