<?php

namespace uninstaller;

use dbms\facade\DataBase;
use package\model\repository\PackageRepository;
use package\model\service\PackageService;
use uninstaller\cleanup\PackageFilesCleanup;
use uninstaller\cleanup\ResourceCleanup;
use uninstaller\cleanup\StorageCleanup;
use uninstaller\cleanup\TableCleanup;
use uninstaller\interfaces\IPackageCleanup;
use uninstaller\interfaces\IPackageUninstaller;
use vfs\storage\services\LocalFileSystemService;

/** Removes package-owned tables before deleting the package record. */
class PackageUninstaller implements IPackageUninstaller
{
    private array $errors = [];
    private array $steps;
    private readonly DataBase $database;

    /** @param list<IPackageCleanup>|null $steps Cleanup steps to run after removing package-owned tables. */
    public function __construct(
        ?array $steps = null,
        ?DataBase $database = null,
        string $packageRoot = PACKAGES,
    ) {
        $this->database = $database ?? new DataBase();
        $this->steps = $steps ?? [
            new StorageCleanup($this->database, new LocalFileSystemService()),
            new PackageFilesCleanup($packageRoot),
            new ResourceCleanup($packageRoot),
        ];
        foreach ($this->steps as $step) {
            if (!$step instanceof IPackageCleanup) {
                throw new \InvalidArgumentException('Cleanup steps must implement IPackageCleanup.');
            }
        }
    }

    public function uninstall(int $id): bool
    {
        $this->errors = [];
        try {
            if ($id <= 0) {
                throw new \InvalidArgumentException('Package ID must be positive.');
            }
            $packages = $this->database->source('awt_package')->whereEquals('id', $id);
            $package = $packages->select(['name'])->first();
            $name = $package['name'] ?? throw new \OutOfBoundsException("Package with ID {$id} not found.");
            if ($name === '' || $name === '.' || $name === '..' || strpbrk($name, "/\\\0") !== false) {
                throw new \InvalidArgumentException('Invalid package directory name.');
            }
        } catch (\Throwable $error) {
            $this->errors[] = 'Package lookup: ' . $error->getMessage();
            return false;
        }

        try {
            $this->errors = (new TableCleanup($this->database))->clean($id, $name);
        } catch (\Throwable $error) {
            $this->errors[] = 'Package tables: ' . $error->getMessage();
        }
        if ($this->errors !== []) {
            return false;
        }

        try {
            (new PackageService(new PackageRepository($this->database)))->uninstallPackageServices($id);
        } catch (\Throwable $error) {
            $this->errors[] = 'Package services: ' . $error->getMessage();
            return false;
        }

        foreach ($this->steps as $step) {
            try {
                foreach ($step->clean($id, $name) as $error) {
                    $this->errors[] = get_class($step) . ': ' . $error;
                }
            } catch (\Throwable $error) {
                $this->errors[] = get_class($step) . ': ' . $error->getMessage();
            }
        }
        if ($this->errors !== []) {
            return false;
        }

        try {
            $this->database->source('awt_package')->whereEquals('id', $id)->delete();
        } catch (\Throwable $error) {
            $this->errors[] = 'Package record: ' . $error->getMessage();
        }

        return $this->errors === [];
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}
