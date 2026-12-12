<?php

namespace database\creator;

use database\creator\column\ColumnDefinition;
use database\creator\column\ColumnSQLBuilder;
use database\creator\column\LegacyColumnMapping;
use database\creator\interface\ITableRegistry;
use database\creator\interface\ITableRenamingRegistry;
use database\creator\interface\ITableSchemaProvider;
use database\creator\table\TableRegistry;
use database\creator\table\TableSchemaProvider;
use database\DatabaseDialect;
use database\provider\DatabaseProvider;
use dbms\DBMS;
use dbms\facade\DataBase;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\ISourceManager;
use dbms\provider\sql\ISqlSchemaStatements;
use dbms\source\SourceRegistry;
use LogicException;
use ReflectionClass;

/** @deprecated Use \dbms\interfaces\ISourceManager for new schema operations. */
class TableWizard
{
    /** @var list<ColumnCreator> */
    private array $columns = [];
    private bool $headless = false;
    private ?IDatabaseConnection $connection = null;
    private readonly ?ITableSchemaProvider $schema;
    private readonly ITableRegistry $registry;

    public function __construct(
        private readonly int $creatorId = 0,
        ?ITableSchemaProvider $schema = null,
        ?ITableRegistry $registry = null,
    ) {
        if ($schema === null && (new ReflectionClass(TableSchemaProvider::class))->getName() !== TableSchemaProvider::class) {
            $schema = new TableSchemaProvider(new DatabaseProvider());
        }
        $this->schema = $schema;
        $this->registry = $registry ?? new SourceRegistry(new DataBase());
    }

    public function headless(): self
    {
        $this->headless = true;
        return $this;
    }

    public static function create(int $creatorId = 0): self { return new self($creatorId); }

    public function addColumn(ColumnCreator $column): self
    {
        $this->columns[] = $column;
        return $this;
    }

    public function createTable(string $tableName): bool
    {
        $columns = $this->columns;
        $this->columns = [];
        $manager = $this->manager();
        if ((!$this->headless && $this->tableRegistered($tableName)) || $manager?->sourceExists($tableName)) {
            return false;
        }
        if (!$this->headless && !$this->registryAvailable()) {
            throw new LogicException('Create the AWT schema registry first, or create this table in headless mode.');
        }

        $definitions = array_map(static fn(ColumnCreator $column): ColumnDefinition => $column->build(), $columns);
        if ($manager === null || $this->sqlStatements($manager) !== null) {
            if (!$this->execute($this->createStatements($tableName, $definitions, $manager !== null), $manager)) {
                return false;
            }
        } else {
            $mapping = new LegacyColumnMapping($this->connection());
            $blueprint = $manager->define($tableName);
            if (!$this->headless && $this->registry instanceof SourceRegistry && $this->creatorId > 0) {
                $blueprint->ownedBy($this->creatorId);
            }
            $primaryKey = [];
            foreach ($definitions as $definition) {
                $blueprint->field($mapping->field($definition));
                if ($definition->index === 'PRIMARY' || $definition->autoIncrement) {
                    $primaryKey[] = $definition->name;
                }
                $index = $mapping->index($tableName, $definition);
                if ($index !== null) {
                    $blueprint->index(...$index);
                }
                $reference = $mapping->reference($tableName, $definition);
                if ($reference !== null) {
                    $blueprint->foreignKey(...$reference);
                }
            }
            $blueprint->primaryKey(...$primaryKey)->create();
        }

        if (!$this->headless && !$this->registry->tableExists($tableName)) {
            if ($this->registry instanceof SourceRegistry) {
                $columns = array_column($definitions, 'type', 'name');
                $this->registry->registerSource($tableName, $this->creatorId, $columns);
            } else {
                $tableId = $this->registry->registerTable($tableName, $this->creatorId);
                foreach ($definitions as $definition) {
                    $this->registry->registerColumn($tableId, $definition->name, $definition->type);
                }
            }
        }
        return true;
    }

    public function dropTable(string $tableName): bool
    {
        if (!$this->tableExists($tableName)) {
            return false;
        }
        $registered = !$this->headless && $this->tableRegistered($tableName);
        $manager = $this->manager();
        if ($manager !== null) {
            $manager->drop($tableName);
        } elseif (!$this->execute(["DROP TABLE " . $this->identifier($tableName)])) {
            return false;
        }

        if ($registered && $this->registry->tableExists($tableName)) {
            $this->registry->unregisterTable($tableName);
        }
        return true;
    }

    public function renameTable(string $from, string $to): bool
    {
        if (!$this->tableExists($from)) {
            return false;
        }
        $registered = !$this->headless && $this->tableRegistered($from);
        $manager = $this->manager();
        if ($manager !== null) {
            $manager->renameSource($from, $to);
        } else {
            $oldName = $this->identifier($from);
            $newName = $this->identifier($to);
            $sql = DatabaseDialect::current() === 'mysql'
                ? "RENAME TABLE {$oldName} TO {$newName}"
                : "ALTER TABLE {$oldName} RENAME TO {$newName}";
            if (!$this->execute([$sql])) {
                return false;
            }
        }

        if ($registered && $this->registry->tableExists($from)) {
            if ($this->registry instanceof ITableRenamingRegistry) {
                $this->registry->renameTable($from, $to);
            } else {
                $this->registry->unregisterTable($from);
                $this->registry->registerTable($to, $this->creatorId);
            }
        }
        return true;
    }

    public function addColumnToTable(string $tableName, ColumnCreator $column): bool
    {
        if ($this->columnExists($tableName, $column->getName())) {
            return false;
        }
        $definition = $column->build();
        $manager = $this->manager();
        if ($manager === null || ($this->sqlStatements($manager) !== null && $manager->definition($tableName) === null)) {
            if (!$this->execute($this->addColumnStatements($tableName, $definition, $manager !== null), $manager)) {
                return false;
            }
        } else {
            if ($definition->index === 'PRIMARY') {
                throw new LogicException('Declare a primary key when creating a source.');
            }
            $mapping = new LegacyColumnMapping($this->connection());
            $manager->addField(
                $tableName, $mapping->field($definition), $mapping->index($tableName, $definition),
                $mapping->reference($tableName, $definition),
            );
        }

        if (!$this->headless && $this->registryAvailable()) {
            $tableId = $this->registry->getTableId($tableName);
            if ($tableId !== null && !$this->registry->columnExists($tableName, $definition->name)) {
                $this->registry->registerColumn($tableId, $definition->name, $definition->type);
            }
        }
        return true;
    }

    public function dropColumn(string $tableName, string $columnName): bool
    {
        if (!$this->columnExists($tableName, $columnName)) {
            return false;
        }
        $manager = $this->manager();
        if ($manager !== null) {
            $manager->dropField($tableName, $columnName);
        } elseif (!$this->execute(['ALTER TABLE ' . $this->identifier($tableName) . ' DROP COLUMN ' . $this->identifier($columnName)])) {
            return false;
        }

        if (!$this->headless && $this->registryAvailable()) {
            $this->registry->unregisterColumn($tableName, $columnName);
        }
        return true;
    }

    public function modifyColumn(string $tableName, ColumnCreator $column): bool
    {
        $manager = $this->manager();
        $native = $manager === null || ($this->sqlStatements($manager) !== null && $manager->definition($tableName) === null);
        $driver = DatabaseDialect::current();
        if ($native && $driver === 'sqlite') {
            throw new LogicException('SQLite column definition changes require rebuilding the table.');
        }
        if (!$this->columnExists($tableName, $column->getName())) {
            return false;
        }

        $definition = $column->build();
        if ($native && ($driver !== 'pgsql' || $manager === null)) {
            $sql = 'ALTER TABLE ' . $this->identifier($tableName) . ' MODIFY COLUMN '
                . (new ColumnSQLBuilder())->buildColumnSQL($definition);
            if (!$this->execute([$sql], $manager)) {
                return false;
            }
        } else {
            if ($definition->index !== '' || $definition->foreignKeyTable !== null) {
                throw new LogicException('Change field definitions and their constraints separately.');
            }
            $manager->modifyField($tableName, (new LegacyColumnMapping($this->connection()))->field($definition));
        }

        if (!$this->headless && $this->registryAvailable()) {
            $this->registry->updateColumnType($tableName, $definition->name, $definition->type);
        }
        return true;
    }

    public function renameColumn(string $tableName, string $from, string $to): bool
    {
        if (!$this->columnExists($tableName, $from)) {
            return false;
        }
        $manager = $this->manager();
        if ($manager !== null) {
            $manager->renameField($tableName, $from, $to);
        } elseif (!$this->execute([
            'ALTER TABLE ' . $this->identifier($tableName)
            . ' RENAME COLUMN ' . $this->identifier($from) . ' TO ' . $this->identifier($to),
        ])) {
            return false;
        }

        if (!$this->headless && $this->registryAvailable()) {
            $this->registry->renameColumn($tableName, $from, $to);
        }
        return true;
    }

    public function addIndex(string $tableName, string $columnName, string $indexType = 'INDEX', string $indexName = ''): bool
    {
        $name = $indexName !== '' ? $indexName : "idx_{$tableName}_{$columnName}";
        $unique = strtoupper($indexType) === 'UNIQUE';
        $manager = $this->manager();
        if ($manager !== null) {
            $manager->addIndex($tableName, $name, [$columnName], $unique);
            return true;
        }
        return $this->execute([
            ($unique ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ') . $this->identifier($name)
            . ' ON ' . $this->identifier($tableName) . ' (' . $this->identifier($columnName) . ')',
        ]);
    }

    public function dropIndex(string $tableName, string $indexName): bool
    {
        $manager = $this->manager();
        if ($manager !== null) {
            $manager->dropIndex($tableName, $indexName);
            return true;
        }
        return $this->execute([
            'DROP INDEX ' . $this->identifier($indexName)
            . (DatabaseDialect::current() === 'mysql' ? ' ON ' . $this->identifier($tableName) : ''),
        ]);
    }

    public function tableExists(string $name): bool
    {
        $manager = $this->manager();
        if ($manager !== null && ($this->headless || $manager->definition($name) !== null)) {
            return $manager->sourceExists($name);
        }
        return $this->tableRegistered($name);
    }

    public function columnExists(string $table, string $column): bool
    {
        $manager = $this->manager();
        if ($manager !== null && ($this->headless || $manager->definition($table) !== null)) {
            return $manager->fieldExists($table, $column);
        }
        return $this->registryAvailable() && $this->registry->columnExists($table, $column);
    }

    private function tableRegistered(string $name): bool
    {
        return $this->registryAvailable() && $this->registry->tableExists($name);
    }

    private function registryAvailable(): bool
    {
        if ($this->registry instanceof SourceRegistry) {
            return $this->registry->isAvailable();
        }
        $manager = $this->manager();
        return !$this->registry instanceof TableRegistry || $manager === null
            || ($manager->sourceExists('awt_table') && $manager->sourceExists('awt_table_structure'));
    }

    private function connection(): IDatabaseConnection
    {
        return $this->connection ??= DBMS::configure()->open();
    }

    private function manager(): ?ISourceManager
    {
        if ($this->schema !== null) {
            return null;
        }
        $manager = $this->connection()->schema();
        if (!$manager instanceof ISourceManager) {
            throw new LogicException('TableWizard requires a connection with a source manager.');
        }
        return $manager;
    }

    private function sqlStatements(ISourceManager $manager): ?ISqlSchemaStatements
    {
        return $manager instanceof ISqlSchemaStatements && $manager->supportsSqlSchemaStatements() ? $manager : null;
    }

    /** @param non-empty-list<string> $statements */
    private function execute(array $statements, ?ISourceManager $manager = null): bool
    {
        if ($manager !== null) {
            $sql = $this->sqlStatements($manager) ?? throw new LogicException('This provider cannot execute native SQL declarations.');
            $sql->executeSqlSchemaStatements($statements);
            return true;
        }
        $schema = $this->schema ?? throw new LogicException('A native schema provider is required.');
        foreach ($statements as $statement) {
            if (!$schema->executeDDL($statement)) {
                return false;
            }
        }
        return true;
    }

    private function identifier(string $name): string
    {
        $quote = DatabaseDialect::current() === 'pgsql' ? '"' : '`';
        return $quote . str_replace($quote, $quote . $quote, $name) . $quote;
    }

    /** @param list<ColumnDefinition> $definitions @return non-empty-list<string> */
    private function createStatements(string $table, array $definitions, bool $bundle): array
    {
        $builder = new ColumnSQLBuilder();
        $columns = [];
        $foreignKeys = [];
        $indexes = [];
        $inlineIndexes = $bundle && DatabaseDialect::current() === 'mysql';
        foreach ($definitions as $definition) {
            $columns[] = $builder->buildColumnSQL($definition);
            $reference = $builder->buildForeignKeySQL($definition);
            if ($reference !== null) {
                $foreignKeys[] = $reference;
            }
            $index = $builder->buildIndexSQL($table, $definition);
            if ($index !== null) {
                if ($inlineIndexes) {
                    $foreignKeys[] = $this->inlineIndex($table, $definition->name);
                } else {
                    $indexes[] = $index;
                }
            }
        }

        $options = DatabaseDialect::current() === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci' : '';
        $clauses = implode(",\n    ", [...$columns, ...$foreignKeys]);
        $sql = 'CREATE TABLE ' . $this->identifier($table) . " (\n    {$clauses}\n){$options};";
        return [$sql, ...$indexes];
    }

    /** @return non-empty-list<string> */
    private function addColumnStatements(string $table, ColumnDefinition $definition, bool $bundle): array
    {
        $builder = new ColumnSQLBuilder();
        $driver = DatabaseDialect::current();
        $alter = 'ALTER TABLE ' . $this->identifier($table);
        $column = $builder->buildColumnSQL($definition);
        $reference = $builder->buildForeignKeySQL($definition);
        if ($driver === 'sqlite' && $reference !== null) {
            $column .= ' ' . substr($reference, strpos($reference, 'REFERENCES'));
            $reference = null;
        }
        $index = $builder->buildIndexSQL($table, $definition);
        if ($driver === 'mysql' && $bundle) {
            $clauses = ['ADD COLUMN ' . $column];
            if ($reference !== null) {
                $clauses[] = 'ADD ' . $reference;
            }
            if ($index !== null) {
                $clauses[] = 'ADD ' . $this->inlineIndex($table, $definition->name);
            }
            return [$alter . ' ' . implode(', ', $clauses)];
        }
        $statements = [$alter . ' ADD COLUMN ' . $column];
        if ($reference !== null) {
            $statements[] = $alter . ' ADD ' . $reference;
        }
        if ($index !== null) {
            $statements[] = $index;
        }
        return $statements;
    }

    private function inlineIndex(string $table, string $field): string
    {
        return 'INDEX ' . $this->identifier("idx_{$table}_{$field}") . ' (' . $this->identifier($field) . ')';
    }
}
