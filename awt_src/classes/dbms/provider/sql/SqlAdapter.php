<?php
namespace dbms\provider\sql;

use dbms\exceptions\FieldException;
use dbms\exceptions\QueryException;
use dbms\exceptions\SourceException;
use dbms\interfaces\IAffectedRows;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IIdentityField;
use dbms\interfaces\IQuery;
use dbms\interfaces\ISchemaEditor;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourcesList;
use dbms\source\SchemaCatalog;
use PDO;
use PDOException;
use PDOStatement;

class SqlAdapter implements ISqlAdapter, IPdoConnection, ISchemaEditor, ISqlSchemaStatements, IAffectedRows
{
    private readonly SqlSchema $schema;
    private readonly SchemaCatalog $catalog;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ISqlCompiler $compiler,
        private readonly ISourcesList $sources,
        private readonly string $driver,
    ) {
        $this->schema = new SqlSchema($compiler, $driver, $pdo->quote(...));
        $this->catalog = new SchemaCatalog($sources);
    }

    public function read(IQuery $query): array
    {
        $statement = $this->execute($this->compiler->select($query));
        $records = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        $fields = $query->fields;
        if ($fields === []) {
            foreach ($this->sources->findSource($query->source)?->fields ?? [] as $field) {
                $fields[$field->name] = $field->name;
            }
        }
        $conversions = [];
        foreach ($fields as $alias => $reference) {
            $parts = explode('.', $reference, 2);
            [$source, $name] = count($parts) === 2 ? $parts : [$query->source, $parts[0]];
            foreach ($this->sources->findSource($source)?->fields ?? [] as $field) {
                if ($field->name === $name) {
                    $conversions[$alias] = $field;
                    break;
                }
            }
        }

        foreach ($records as &$record) {
            foreach ($conversions as $alias => $field) {
                $record[$alias] = SqlValues::fromStorage($field, $record[$alias] ?? null);
            }
        }
        return $records;
    }

    public function insert(string $source, array $data): int|string|null
    {
        $definition = $this->sources->findSource($source);
        $record = SqlValues::prepare($definition, $data, true);
        $key = count($definition?->primaryKeyFields ?? []) === 1 ? $definition->primaryKeyFields[0] : null;
        if ($definition === null && $this->driver === 'pgsql') {
            $key = $this->postgresPrimaryKey($source);
        }
        $returning = $key !== null && $this->driver !== 'mysql' ? $key : null;
        $statement = $this->execute($this->compiler->insert($source, $record, $returning));

        if ($returning !== null) {
            $id = $statement->fetchColumn();
        } elseif ($key !== null && array_key_exists($key, $record)) {
            $id = $record[$key];
        } elseif ($this->driver !== 'pgsql' && ($definition === null || $key !== null)) {
            $id = $this->pdo->lastInsertId();
            $id = $id === '0' || $id === '' ? null : $id;
            $id = is_string($id) && (string) (int) $id === $id ? (int) $id : $id;
        } else {
            $id = null;
        }
        $statement->closeCursor();
        return is_int($id) || is_string($id) ? $id : null;
    }

    public function update(IQuery $query, array $data): void
    {
        $this->updateRows($query, $data);
    }

    public function updateRows(IQuery $query, array $data): int
    {
        $data = SqlValues::prepare($this->sources->findSource($query->source), $data, false);
        $statement = $this->execute($this->compiler->update($query, $data));
        $count = $statement->rowCount();
        $statement->closeCursor();
        return $count;
    }

    public function delete(IQuery $query): void
    {
        $this->deleteRows($query);
    }

    public function deleteRows(IQuery $query): int
    {
        $statement = $this->execute($this->compiler->delete($query));
        $count = $statement->rowCount();
        $statement->closeCursor();
        return $count;
    }

    public function pdo(): PDO { return $this->pdo; }

    public function transaction(callable $callback): mixed
    {
        return PdoTransaction::run($this->pdo, $callback);
    }

    public function create(ISourceDefinition $source): void
    {
        if (($existing = $this->sources->findSource($source->name)) !== null && $existing !== $source) {
            throw new SourceException("A different source definition is registered for {$source->name}.");
        }
        $this->changeSchema($this->schema->create($source));
        $this->sources->addSource($source);
    }

    public function drop(string $source): void
    {
        $this->catalog->assertDroppable($source);
        $this->changeSchema(['DROP TABLE ' . $this->compiler->identifier($source)]);
        $this->sources->removeSource($source);
    }

    public function sourceExists(string $source): bool
    {
        $this->compiler->identifier($source);
        $sql = match ($this->driver) {
            'sqlite' => "SELECT 1 FROM sqlite_schema WHERE type = 'table' AND name = ? COLLATE NOCASE
                         UNION ALL SELECT 1 FROM sqlite_temp_schema WHERE type = 'table' AND name = ? COLLATE NOCASE",
            'pgsql' => "SELECT 1 FROM pg_class WHERE relname = ? AND relkind IN ('r', 'p', 'f') AND pg_table_is_visible(oid)",
            'mysql' => "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? AND table_type = 'BASE TABLE'",
        };
        return $this->scalar($sql, $this->driver === 'sqlite' ? [$source, $source] : [$source]) !== false;
    }

    public function fieldExists(string $source, string $field): bool
    {
        if (!$this->sourceExists($source)) {
            return false;
        }
        $this->compiler->identifier($field);
        $sql = match ($this->driver) {
            'sqlite' => 'SELECT 1 FROM pragma_table_xinfo(?) WHERE name = ? COLLATE NOCASE',
            'pgsql' => "SELECT 1 FROM pg_attribute JOIN pg_class ON attrelid = pg_class.oid
                        WHERE relname = ? AND pg_table_is_visible(pg_class.oid) AND attname = ? AND attnum > 0 AND NOT attisdropped",
            'mysql' => 'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
        };
        return $this->scalar($sql, [$source, $field]) !== false;
    }

    public function renameSource(string $source, string $name): void
    {
        if ($source !== $name && $this->sources->findSource($name) !== null) {
            throw new SourceException("A source is already registered as {$name}.");
        }
        $changes = $this->catalog->renameSource($source, $name);
        $this->changeSchema([$this->schema->renameSource($source, $name)]);
        $this->catalog->apply($changes);
    }

    public function addField(string $source, IFieldDefinition $field, ?array $index = null, ?array $reference = null): void
    {
        $definition = $this->sources->findSource($source);
        $changes = [];
        if ($definition !== null) {
            $changes[$source] = $this->catalog->copy(
                $definition,
                fields: [...$definition->fields, $field],
                indexes: $index === null ? null : [...$definition->indexes, $index],
                foreignKeys: $reference === null ? null : [...$definition->foreignKeys, $reference],
            );
        }
        $this->changeSchema($this->schema->addField($source, $field, $index, $reference));
        $this->catalog->apply($changes);
    }

    public function renameField(string $source, string $field, string $name): void
    {
        $changes = $this->catalog->renameField($source, $field, $name);
        $this->changeSchema([$this->schema->renameField($source, $field, $name)]);
        $this->catalog->apply($changes);
    }

    public function modifyField(string $source, IFieldDefinition $field): void
    {
        $definition = $this->sources->findSource($source);
        $changes = [];
        if ($definition !== null) {
            $fields = [];
            foreach ($definition->fields as $current) {
                if ($current->name === $field->name) {
                    if ($current instanceof IIdentityField && $current->generated) {
                        throw new FieldException('Changing a generated identifier is unsupported.');
                    }
                    $current = $field;
                }
                $fields[] = $current;
            }
            $changes[$source] = $this->catalog->copy($definition, fields: $fields);
        }
        $this->changeSchema($this->schema->modifyField($source, $field));
        $this->catalog->apply($changes);
    }

    public function dropField(string $source, string $field): void
    {
        $this->catalog->assertDroppable($source, $field);
        $definition = $this->sources->findSource($source);
        $changes = [];
        if ($definition !== null) {
            $fields = array_values(array_filter(
                $definition->fields, static fn(IFieldDefinition $item): bool => $item->name !== $field,
            ));
            $changes[$source] = $this->catalog->copy($definition, fields: $fields);
        }
        $this->changeSchema([$this->schema->dropField($source, $field)]);
        $this->catalog->apply($changes);
    }

    public function addIndex(string $source, string $name, array $fields, bool $unique = false): void
    {
        $index = compact('name', 'fields', 'unique');
        $definition = $this->sources->findSource($source);
        $changes = $definition === null ? [] : [
            $source => $this->catalog->copy($definition, indexes: [...$definition->indexes, $index]),
        ];
        $this->changeSchema([$this->schema->createIndex($source, $index)]);
        $this->catalog->apply($changes);
    }

    public function dropIndex(string $source, string $name): void
    {
        $definition = $this->sources->findSource($source);
        $changes = [];
        if ($definition !== null) {
            $indexes = array_values(array_filter($definition->indexes, static fn(array $index): bool => $index['name'] !== $name));
            $changes[$source] = $this->catalog->copy($definition, indexes: $indexes);
        }
        $sql = $this->schema->dropIndex($source, $name);
        if ($this->driver !== 'mysql') {
            $schema = $this->indexSchema($source, $name);
            $sql = 'DROP INDEX ' . $this->compiler->identifier($schema) . '.' . $this->compiler->identifier($name);
        }
        $this->changeSchema([$sql]);
        $this->catalog->apply($changes);
    }

    private function indexSchema(string $source, string $name): string
    {
        if ($this->driver === 'sqlite') {
            $temporary = $this->scalar("SELECT 1 FROM sqlite_temp_schema WHERE type = 'table' AND name = ? COLLATE NOCASE", [$source]);
            $schema = $temporary === false ? 'main' : 'temp';
            $result = $this->scalar('SELECT name FROM pragma_index_list(?, ?) WHERE name = ? COLLATE NOCASE', [$source, $schema, $name]);
            if ($result !== false) {
                return $schema;
            }
        } else {
            $result = $this->scalar(
                'SELECT ns.nspname FROM pg_index
                 JOIN pg_class relation ON relation.oid = indrelid
                 JOIN pg_class idx ON idx.oid = indexrelid
                 JOIN pg_namespace ns ON ns.oid = idx.relnamespace
                 WHERE relation.relname = ? AND pg_table_is_visible(relation.oid) AND idx.relname = ?',
                [$source, $name],
            );
            if (is_string($result)) {
                return $result;
            }
        }
        throw new SourceException("Index {$name} does not belong to {$source}.");
    }

    private function postgresPrimaryKey(string $source): ?string
    {
        $key = $this->scalar(
            'SELECT attribute.attname FROM pg_index
             JOIN pg_attribute attribute ON attribute.attrelid = indrelid AND attribute.attnum = indkey[0]
             WHERE indrelid = to_regclass(?) AND indisprimary AND indnkeyatts = 1',
            [$this->compiler->identifier($source)],
        );

        return is_string($key) ? $key : null;
    }

    private function scalar(string $sql, array $bindings): mixed
    {
        $statement = $this->execute([$sql, $bindings], schema: true);
        try {
            return $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
    }

    public function supportsSqlSchemaStatements(): bool { return true; }

    public function executeSqlSchemaStatements(array $statements): void
    {
        $this->changeSchema($statements);
    }

    /** @param list<string> $statements */
    private function changeSchema(array $statements): void
    {
        if ($this->pdo->inTransaction()) {
            throw new SourceException('Schema changes must run outside data transactions.');
        }
        $change = function () use ($statements): void {
            foreach ($statements as $sql) {
                $this->execute([$sql, []], schema: true)->closeCursor();
            }
        };
        if ($this->driver === 'mysql' || count($statements) === 1) {
            $change();
        } else {
            try {
                $this->transaction($change);
            } catch (PDOException $error) {
                throw new SourceException('SQL schema transaction failed.', previous: $error);
            }
        }
    }

    /** @param array{string, list<mixed>} $command */
    private function execute(array $command, bool $schema = false): PDOStatement
    {
        [$sql, $bindings] = $command;
        try {
            $statement = $this->pdo->prepare($sql);
            foreach ($bindings as $index => $value) {
                $type = match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    default => PDO::PARAM_STR,
                };
                $statement->bindValue($index + 1, $value, $type);
            }
            $statement->execute();
            return $statement;
        } catch (PDOException $error) {
            if ($schema) {
                throw new SourceException('SQL schema operation failed.', previous: $error);
            }
            throw new QueryException('SQL operation failed.', previous: $error);
        }
    }
}
