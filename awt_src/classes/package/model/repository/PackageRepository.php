<?php

namespace package\model\repository;

use dbms\facade\DataBase;
use package\model\repository\interfaces\IPackageRepository;

class PackageRepository implements IPackageRepository
{

    public function __construct(private readonly DataBase $database = new DataBase()) {}

    public function database(): DataBase
    {
        return $this->database;
    }

    public function getActive(): array
    {
        return $this->database->source('awt_package')->whereEquals('status', 1)
            ->orderByDescending('system_package')->get();
    }

    public function getDisabled(): array
    {
        return $this->database->source('awt_package')->whereEquals('status', 0)->get();
    }

    public function getAll(): array
    {
        return $this->database->source('awt_package')->get();
    }

    public function getPackage(string $name): ?array
    {
        return $this->database->source('awt_package')->whereEquals('name', $name)->first();
    }

    public function getPackageById(int $id): ?array
    {
        return $this->database->source('awt_package')->whereEquals('id', $id)->first();
    }

    public function setStatus(int $id, bool $status): bool
    {
        $package = $this->database->source('awt_package')->whereEquals('id', $id);
        return $this->database->updateMatching($package, ['status' => (int) $status]);
    }

    public function updatePackage(int $id, array $data): bool
    {
        $data = $this->manifestData($data);
        if (!empty($data['system_package'])) $data['status'] = 1;
        $existing = $this->getPackageById($id);
        if ($existing === null) {
            return false;
        }
        foreach ($data as $key => $value) {
            $current = $existing[$key] ?? null;
            if ($value === null ? $current !== null : $current === null || (string) $current !== (string) $value) {
                $query = $this->database->source('awt_package')->whereEquals('id', $id);
                return $this->database->updateMatching($query, $data);
            }
        }

        return true;
    }

    public function newPackage(array $data): ?int
    {
        $data = $this->manifestData($data);
        $data['status'] = !empty($data['system_package']) ? 1 : 0;
        $data['installation_date'] = date('Y-m-d H:i:s');
        $id = $this->database->source('awt_package')->insert($data);
        return $id === null ? null : (int) $id;
    }

    private function manifestData(array $data): array
    {
        $data = array_intersect_key($data, array_flip([
            'name', 'author', 'description', 'icon', 'preview_image', 'version',
            'minimum_awt_version', 'maximum_awt_version', 'type', 'system_package',
            'license', 'license_url', 'dependencies', 'store_id',
        ]));
        if (isset($data['system_package'])) {
            $data['system_package'] = (int) $data['system_package'];
        }
        $data['dependencies'] = json_encode($data['dependencies'] ?? [], JSON_THROW_ON_ERROR);
        return $data;
    }
}
