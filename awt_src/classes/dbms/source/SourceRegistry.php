<?php

namespace dbms\source;

use database\creator\interface\ITableRenamingRegistry;
use dbms\exceptions\SourceException;
use dbms\facade\DataBase;
use dbms\interfaces\ISourceManager;
use dbms\interfaces\ISourceQuery;

/** The persistent AWT registry for tables and columns. */
class SourceRegistry implements ITableRenamingRegistry
{
    public const string TABLES = 'awt_table';
    public const string COLUMNS = 'awt_table_structure';

    public function __construct(private readonly DataBase $database) {}

    public function install(): void
    {
        $schema = $this->database->schema();
        if (!$schema instanceof ISourceManager) {
            throw new SourceException('The connection cannot install the source registry.');
        }
        if (!$schema->sourceExists(self::TABLES)) {
            $defaults = $this->database->connection()->fieldDefaults();
            $schema->define(self::TABLES)
                ->field($schema->field('id', 'integer')->generated()->build())
                ->field($schema->field('name', 'string')->length(255)->build())
                ->field($schema->field('creation_date', 'datetime')->default($defaults::dateTime())->build())
                ->field($schema->field('creator', 'integer')->nullable()->build())
                ->primaryKey('id')
                ->index('idx_awt_table_name', ['name'], unique: true)
                ->index('idx_awt_table_creator', ['creator'])
                ->foreignKey('fk_awt_table_creator', ['creator'], 'awt_package', ['id'], 'CASCADE', 'CASCADE')
                ->create();
        }
        if (!$schema->sourceExists(self::COLUMNS)) {
            $schema->define(self::COLUMNS)
                ->field($schema->field('id', 'integer')->generated()->build())
                ->field($schema->field('table_id', 'integer')->build())
                ->field($schema->field('column_name', 'string')->length(255)->build())
                ->field($schema->field('column_type', 'string')->length(255)->build())
                ->primaryKey('id')
                ->index('idx_awt_table_structure_column', ['table_id', 'column_name'], unique: true)
                ->foreignKey('fk_awt_table_structure_table', ['table_id'], self::TABLES, ['id'], 'CASCADE', 'CASCADE')
                ->create();
        }
    }

    public function isAvailable(): bool
    {
        $schema = $this->database->schema();
        return $schema instanceof ISourceManager
            && $schema->sourceExists(self::TABLES)
            && $schema->sourceExists(self::COLUMNS);
    }

    public function findByOwner(int $ownerId): array
    {
        return array_column($this->database->source(self::TABLES)->select(['name'])
            ->whereEquals('creator', $ownerId)->orderByAscending('id')->get(), 'name');
    }

    public function tableExists(string $name): bool
    {
        return $this->getTableId($name) !== null;
    }

    public function getTableId(string $name): ?int
    {
        $row = $this->database->source(self::TABLES)->select(['id'])->whereEquals('name', $name)->first();
        return $row === null ? null : (int) $row['id'];
    }

    /** @param array<string, string> $columns Column names and types. */
    public function registerSource(string $name, int $creatorId, array $columns): void
    {
        $this->database->transaction(function () use ($name, $creatorId, $columns): void {
            $id = $this->registerTable($name, $creatorId);
            foreach ($columns as $column => $type) {
                $this->registerColumn($id, $column, $type);
            }
        });
    }

    public function registerTable(string $name, int $creatorId): int
    {
        $id = $this->database->source(self::TABLES)->insert(['name' => $name, 'creator' => $creatorId ?: null])
            ?? $this->getTableId($name);
        if ($id === null) {
            throw new SourceException("No registry identifier was returned for {$name}.");
        }

        return (int) $id;
    }

    public function renameTable(string $from, string $to): void
    {
        $this->database->source(self::TABLES)->whereEquals('name', $from)->update(['name' => $to]);
    }

    public function unregisterTable(string $name): void
    {
        $this->database->transaction(function () use ($name): void {
            $id = $this->getTableId($name);
            if ($id !== null) {
                $this->database->source(self::COLUMNS)->whereEquals('table_id', $id)->delete();
                $this->database->source(self::TABLES)->whereEquals('id', $id)->delete();
            }
        });
    }

    public function columnExists(string $table, string $column): bool
    {
        return $this->column($table, $column)?->first() !== null;
    }

    public function registerColumn(int $tableId, string $columnName, string $columnType): void
    {
        $this->database->source(self::COLUMNS)->insert([
            'table_id' => $tableId, 'column_name' => $columnName, 'column_type' => strtolower($columnType),
        ]);
    }

    public function unregisterColumn(string $table, string $column): void
    {
        $this->column($table, $column)?->delete();
    }

    public function updateColumnType(string $table, string $column, string $newType): void
    {
        $this->column($table, $column)?->update(['column_type' => strtolower($newType)]);
    }

    public function renameColumn(string $table, string $oldName, string $newName): void
    {
        $this->column($table, $oldName)?->update(['column_name' => $newName]);
    }

    private function column(string $table, string $column): ?ISourceQuery
    {
        $id = $this->getTableId($table);
        if ($id === null) {
            return null;
        }
        $filter = $this->database->connection()->filters();
        return $this->database->source(self::COLUMNS)->where(
            $filter::allOf($filter::eq('table_id', $id), $filter::eq('column_name', $column)),
        );
    }
}
