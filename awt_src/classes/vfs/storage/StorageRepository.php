<?php

namespace vfs\storage;

use dbms\facade\DataBase;
use vfs\storage\interfaces\IStorageRepository;
use vfs\storage\enums\EOwnerType;

/**
 * Class StorageRepository
 *
 * Implements IStorageRepository (DIP). All database access is encapsulated
 * here so higher-level classes depend on the interface, not this class.
 * Method names are also standardised to match the interface contract.
 */
class StorageRepository implements IStorageRepository
{
    private DataBase $database;

    public function __construct(?DataBase $database = null)
    {
        $this->database = $database ?? new DataBase();
    }

    // ----------------------------------------------------------------
    // IStorageRepository implementation
    // ----------------------------------------------------------------

    public function fetchAll(): array
    {
        $rows = $this->database
            ->source('awt_storage')
            ->get();

        return $this->hydrateCollection($rows);
    }

    public function fetchById(int $id): StorageEntry
    {
        $row = $this->database->source('awt_storage')->whereEquals('id', $id)->first();
        if ($row === null) throw new \OutOfBoundsException("Storage entry not found: {$id}");
        return $this->hydrate($row);
    }

    public function fetchByOwner(int $ownerId): array
    {
        $rows = $this->database
            ->source('awt_storage')
            ->whereEquals('ownerId', $ownerId)
            ->get();

        return $this->hydrateCollection($rows);
    }

    public function fetchByName(string $name): array
    {
        $rows = $this->database
            ->source('awt_storage')
            ->whereEquals('name', $name)
            ->get();

        return $this->hydrateCollection($rows);
    }

    public function fetchByOwnerType(EOwnerType $ownerType): array
    {
        $rows = $this->database
            ->source('awt_storage')
            ->whereEquals('ownerType', $ownerType->value)
            ->get();

        return $this->hydrateCollection($rows);
    }

    public function fetchByOwnerTypeAndOwner(EOwnerType $ownerType, int $ownerId): array
    {
        $filters = $this->database->connection()->filters();
        $rows = $this->database
            ->source('awt_storage')
            ->where($filters::allOf($filters::eq('ownerType', $ownerType->value), $filters::eq('ownerId', $ownerId)))
            ->get();

        return $this->hydrateCollection($rows);
    }

    public function fetchByOwnerAndName(int $ownerId, string $name): ?StorageEntry
    {
        $filters = $this->database->connection()->filters();
        $row = $this->database->source('awt_storage')
            ->where($filters::allOf($filters::eq('ownerId', $ownerId), $filters::eq('name', $name)))
            ->first();

        return $row === null ? null : $this->hydrate($row);
    }

    public function create(StorageEntry $entry): StorageEntry
    {
        $oldId = $entry->id;
        $oldUrl = $entry->url;
        $oldSelector = $entry->selectorValue;
        try {
            $this->database->transaction(function () use ($entry, $oldUrl): void {
                $id = $this->database->source('awt_storage')->insert($this->data($entry));
                if ($id === null) throw new \RuntimeException('Failed to register storage entry.');
                $entry->id = (int) $id;
                $entry->setUrl($oldUrl);
                // Explicit URLs were persisted by the insert; only generated URLs need an update.
                if ($entry->url !== $oldUrl && !$this->update($entry)) {
                    throw new \RuntimeException('Failed to persist storage URL.');
                }
            });
        } catch (\Throwable $e) {
            $entry->id = $oldId;
            $entry->url = $oldUrl;
            $entry->setSelectorValue($oldSelector);
            throw $e;
        }

        $entry->useDatabase($this->database)->setSelectorValue($entry->id);
        return $entry;
    }

    public function update(StorageEntry $entry): bool
    {
        if ($entry->id === null) throw new \LogicException('Cannot update an unregistered storage entry.');
        $query = $this->database->source('awt_storage')->whereEquals('id', $entry->id);
        return $this->database->updateMatching($query, $this->data($entry));
    }

    public function delete(StorageEntry $entry): bool
    {
        if ($entry->id === null) return false;
        $query = $this->database->source('awt_storage')->whereEquals('id', $entry->id);
        if (!$this->database->deleteMatching($query)) {
            return false;
        }

        $entry->setSelectorValue(null);
        return true;
    }

    private function data(StorageEntry $entry): array
    {
        return [
            'name' => $entry->name, 'path' => $entry->path, 'url' => $entry->url,
            'size' => $entry->size, 'middleware' => $entry->middleware,
            'lastModified' => $entry->lastModified, 'ownerId' => $entry->ownerId,
            'ownerType' => $entry->ownerType instanceof EOwnerType ? $entry->ownerType->value : $entry->ownerType,
        ];
    }

    // ----------------------------------------------------------------
    // Private helpers
    // ----------------------------------------------------------------

    /**
     * Hydrates complete rows without additional database lookups.
     *
     * @param array $rows
     * @return StorageEntry[]
     */
    private function hydrateCollection(array $rows): array
    {
        return array_map($this->hydrate(...), $rows);
    }

    private function hydrate(array $row): StorageEntry
    {
        $entry = new StorageEntry(database: $this->database);
        $entry->fromArray($row);
        $entry->setSelectorValue($row['id']);
        return $entry;
    }
}
