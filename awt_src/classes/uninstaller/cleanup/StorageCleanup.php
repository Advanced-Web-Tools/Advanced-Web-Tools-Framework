<?php

namespace uninstaller\cleanup;

use dbms\facade\DataBase;
use uninstaller\interfaces\IPackageCleanup;
use vfs\storage\enums\EOwnerType;
use vfs\storage\interfaces\IFileSystemService;

class StorageCleanup implements IPackageCleanup
{
    public function __construct(
        private readonly DataBase $database,
        private readonly IFileSystemService $fileSystem,
    ) {}

    public function clean(int $id, string $name): array
    {
        $errors = [];
        $filter = $this->database->connection()->filters();
        $owner = $filter::allOf(
            $filter::eq('ownerType', EOwnerType::PACKAGE->value),
            $filter::eq('ownerId', $id),
        );
        $entries = $this->database->source('awt_storage')->select(['id', 'path'])->where($owner)->get();

        foreach ($entries as $entry) {
            try {
                $path = $entry['path'];
                if ($this->fileSystem->exists($path) && !$this->fileSystem->delete($path)) {
                    throw new \RuntimeException("Failed to delete storage file: {$path}");
                }
                $this->database->source('awt_storage')
                    ->where($filter::allOf($owner, $filter::eq('id', (int) $entry['id'])))
                    ->delete();
            } catch (\Throwable $error) {
                $errors[] = 'Storage entry ' . $entry['id'] . ': ' . $error->getMessage();
            }
        }
        return $errors;
    }
}
