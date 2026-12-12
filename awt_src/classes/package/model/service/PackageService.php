<?php

namespace package\model\service;

use package\model\InstalledPackage;
use package\model\repository\interfaces\IPackageRepository;
use package\model\repository\PackageRepository;
use package\model\service\interface\IPackageService;
use service\ServiceRepository;

class PackageService implements IPackageService
{
    public function __construct(
        private readonly IPackageRepository $repository
    )
    {}

    public function getActive(): array
    {
        $res = $this->repository->getActive();
        return $this->mapPackages($res);
    }

    public function getDisabled(): array
    {
        $res = $this->repository->getDisabled();
        return $this->mapPackages($res);
    }


    public function getInstalled(): array
    {
        $res = $this->repository->getAll();
        return $this->mapPackages($res);
    }

    public function getPackage(string $name): ?InstalledPackage
    {
        $res = $this->repository->getPackage($name);

        if (!$res) return null;

        return $this->mapPackage($res);
    }

    public function getPackageById(int $id): ?InstalledPackage
    {
        $data = $this->repository->getPackageById($id);
        return $data === null ? null : $this->mapPackage($data);
    }

    public function enablePackage(int $id): void { $this->setStatus($id, true); }

    public function disablePackage(int $id): void
    {
        ServiceRepository::disableStoredServicesByProviderName($this->setStatus($id, false));
    }

    public function uninstallPackageServices(int $id): void
    {
        ServiceRepository::uninstallStoredServicesByProviderName($this->setStatus($id, false));
    }

    private function setStatus(int $id, bool $status): string
    {
        $package = $this->repository->getPackageById($id);
        if ($package === null) {
            throw new \OutOfBoundsException("Package with ID {$id} not found.");
        }
        if ((bool) $package['status'] !== $status && !$this->repository->setStatus($id, $status)) {
            throw new \RuntimeException('Failed to persist package status.');
        }
        return $package['name'];
    }

    private function mapPackages(array $data): array
    {
        return array_map(fn($item) => $this->mapPackage($item), $data);
    }

    private function mapPackage(array $data): InstalledPackage
    {
        $database = $this->repository instanceof PackageRepository ? $this->repository->database() : null;
        $package = new InstalledPackage(database: $database);
        $package->fromArray($data);
        $package->setSelectorValue($data['id'] ?? null);
        $package->createDependencyCollection();
        return $package;
    }

}
