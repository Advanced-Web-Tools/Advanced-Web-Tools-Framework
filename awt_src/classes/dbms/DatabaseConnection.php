<?php

namespace dbms;

use dbms\exceptions\DBMSException;
use dbms\interfaces\IDatabaseAdapter;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDatabaseQueryBuilder;
use dbms\interfaces\IDBMSCache;
use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;
use dbms\interfaces\ISchemaManager;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISortingOrder;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourcesList;
use dbms\interfaces\ITransactionalAdapter;
use dbms\interfaces\IUncachedReads;
use dbms\provider\sql\IPdoConnection;
use dbms\provider\sql\PdoTransaction;
use PDO;
use Throwable;

class DatabaseConnection implements IDatabaseConnection, ISchemaManager, IUncachedReads, IPdoConnection
{
    private ?ISchemaManager $schemaManager = null;
    private readonly ?IDBMSCache $cache;
    private array $transactions = [];

    public function __construct(
        private readonly IServiceResolver $services,
        private readonly IDatabaseAdapter $adapter,
        private readonly ISourcesList $sources,
    ) {
        $cache = $services->has(IDBMSCache::class) ? $services->implementation(IDBMSCache::class) : null;
        $this->cache = $cache === null ? null : new $cache();
    }

    public function query(): IDatabaseQueryBuilder
    {
        $builder = $this->services->implementation(IDatabaseQueryBuilder::class);
        return new $builder($this, $this->services, $this->sources);
    }

    public function filters(): string { return $this->services->implementation(IFilter::class); }
    public function sortingOrders(): string { return $this->services->implementation(ISortingOrder::class); }
    public function fieldDefaults(): string { return $this->services->implementation(IFieldDefault::class); }
    public function fieldDefinitions(): string { return $this->services->implementation(IFieldDefinition::class); }
    public function sourceDefinitions(): string { return $this->services->implementation(ISourceDefinition::class); }

    public function schema(): ISchemaManager
    {
        $this->schemaBackend();
        return $this;
    }

    public function create(ISourceDefinition $source): void
    {
        $this->assertSchemaChangeAllowed();
        $this->schemaBackend()->create($source);
        $this->invalidate();
    }

    public function drop(string $source): void
    {
        $this->assertSchemaChangeAllowed();
        $this->schemaBackend()->drop($source);
        $this->invalidate();
    }

    private function schemaBackend(): ISchemaManager
    {
        if ($this->schemaManager !== null) {
            return $this->schemaManager;
        }
        $adapter = $this->adapter;
        if ($this->services->has(ISchemaManager::class)) {
            $schema = $this->services->implementation(ISchemaManager::class);
            return $this->schemaManager = new $schema($adapter, $this->sources);
        }
        if (!$adapter instanceof ISchemaManager) {
            throw new DBMSException('This connection does not support schema management.');
        }
        return $this->schemaManager = $adapter;
    }

    public function read(IQuery $query): array
    {
        $cache = $this->transactions === [] && !$this->pdo()?->inTransaction() ? $this->cache : null;
        $records = $cache?->get($query);
        if ($records === null) {
            $records = $this->readUncached($query);
            $cache?->set($query, $records);
        }
        return $records;
    }

    public function readUncached(IQuery $query): array { return $this->adapter->read($query); }

    public function insert(string $source, array $data): int|string|null
    {
        $id = $this->adapter->insert($source, $data);
        $this->invalidate();
        return $id;
    }

    public function update(IQuery $query, array $data): void
    {
        $this->adapter->update($query, $data);
        $this->invalidate();
    }

    public function delete(IQuery $query): void
    {
        $this->adapter->delete($query);
        $this->invalidate();
    }

    public function transaction(callable $callback): mixed
    {
        $adapter = $this->adapter;
        if (!$adapter instanceof ITransactionalAdapter) {
            throw new DBMSException('This connection does not support transactions.');
        }

        $this->transactions[] = false;
        try {
            $result = $adapter->transaction(fn(): mixed => $callback($this));
        } catch (Throwable $error) {
            array_pop($this->transactions);
            throw $error;
        }

        if (array_pop($this->transactions)) {
            $this->invalidate();
        }
        return $result;
    }

    private function invalidate(): void
    {
        if ($this->transactions !== []) {
            $this->transactions[array_key_last($this->transactions)] = true;
        } else {
            $pdo = $this->pdo();
            if ($this->cache !== null && $pdo !== null) {
                PdoTransaction::afterCommit($pdo, $this->cache->clear(...));
            } else {
                $this->cache?->clear();
            }
        }
    }

    public function pdo(): ?PDO
    {
        return $this->adapter instanceof IPdoConnection ? $this->adapter->pdo() : null;
    }

    private function assertSchemaChangeAllowed(): void
    {
        if ($this->transactions !== []) {
            throw new DBMSException('Schema changes must run outside data transactions.');
        }
    }
}
