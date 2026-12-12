<?php

namespace vfs\storage;

use dbms\facade\DataBase;
use model\Model;
use vfs\storage\enums\EOwnerType;

/**
 * Class StorageEntry
 *
 * A pure data-model/entity (SRP). All file system concerns have been
 * removed and now live in LocalFileSystemService. This class is only
 * responsible for holding and validating storage entry state.
 */
class StorageEntry extends Model
{
    public ?int        $id = null;
    public ?string     $name = null;
    public ?string     $path = null;
    public ?string     $url = null;
    public ?int        $size = null;
    public ?string     $middleware = null;
    public ?int        $lastModified = 0;
    public ?int        $ownerId = null;
    public string|EOwnerType|null $ownerType = EOwnerType::USER;

    public function __construct(?int $id = null, ?DataBase $database = null)
    {
        parent::__construct($id, 'awt_storage', database: $database);
    }

    protected function persistenceAttributes(): array
    {
        $data = parent::persistenceAttributes();
        if ($this->ownerType instanceof EOwnerType) {
            $data['ownerType'] = $this->ownerType->value;
        }
        return $data;
    }

    // ----------------------------------------------------------------
    // Fluent setters
    // ----------------------------------------------------------------

    public function setPath(string $path): self
    {
        $this->path = $path;
        return $this;
    }

    /**
     * @param int $size Pre-computed file size in bytes.
     */
    public function setSize(int $size): self
    {
        $this->size = $size;
        return $this;
    }

    /**
     * @param int $lastModified Unix timestamp of the last modification.
     */
    public function setLastModified(int $lastModified): self
    {
        $this->lastModified = $lastModified;
        return $this;
    }

    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Provide an explicit URL, or pass null to derive it from id + name.
     */
    public function setUrl(?string $url = null): self
    {
        $this->url = $url ?? '/storage/' . $this->id . '/' . rawurlencode($this->name ?? '');
        return $this;
    }

    public function setMiddleware(?string $middleware = null): self
    {
        $this->middleware = $middleware;
        return $this;
    }

    public function setOwnerId(?int $ownerId = null): self
    {
        $this->ownerId = $ownerId;
        return $this;
    }

    public function setOwnerType(?EOwnerType $ownerType = null): self
    {
        $this->ownerType = $ownerType ?? EOwnerType::USER;
        return $this;
    }

    // ----------------------------------------------------------------
    // Getters
    // ----------------------------------------------------------------

    public function getOwnerId(): ?int
    {
        return $this->ownerId;
    }

    public function getOwnerType(): ?EOwnerType
    {
        return is_string($this->ownerType) ? EOwnerType::from($this->ownerType) : $this->ownerType;
    }

    public function getMiddleware(): ?string
    {
        return $this->middleware;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getLastModified(): int
    {
        return $this->lastModified;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

}
