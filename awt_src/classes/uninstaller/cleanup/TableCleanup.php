<?php

namespace uninstaller\cleanup;

use dbms\facade\DataBase;
use dbms\source\SourceRegistry;
use uninstaller\interfaces\IPackageCleanup;

class TableCleanup implements IPackageCleanup
{
    public function __construct(private readonly DataBase $database) {}

    public function clean(int $id, string $name): array
    {
        $registry = new SourceRegistry($this->database);
        $pending = array_fill_keys($registry->findByOwner($id), '');
        $schema = $this->database->schema();
        do {
            $progress = false;
            foreach (array_keys($pending) as $table) {
                try {
                    $schema->drop($table);
                    unset($pending[$table]);
                    $progress = true;
                } catch (\Throwable $error) {
                    $pending[$table] = "Table {$table}: " . $error->getMessage();
                }
            }
            // Retry failed drops after referencing tables have been removed.
        } while ($progress && $pending !== []);

        return array_values($pending);
    }
}
