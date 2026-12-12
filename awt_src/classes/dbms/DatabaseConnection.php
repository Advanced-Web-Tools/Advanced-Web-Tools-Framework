<?php

namespace dbms;

use dbms\exceptions\ProviderException;
use dbms\exceptions\SourceException;
use dbms\facade\DataBase;
use dbms\interfaces\IAffectedRows;
use dbms\interfaces\IDatabaseAdapter;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDatabaseQueryBuilder;
use dbms\interfaces\IDBMSCache;
use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;
use dbms\interfaces\ISchemaEditor;
use dbms\interfaces\ISchemaManager;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISortingOrder;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourceManager;
use dbms\interfaces\ISourcesList;
use dbms\interfaces\ITransactionalAdapter;
use dbms\interfaces\IUncachedReads;
use dbms\provider\sql\IPdoConnection;
use dbms\provider\sql\PdoTransaction;
use dbms\source\SourceRegistry;
use PDO;
use Throwable;

class DatabaseConnection implements IDatabaseConnection, ISchemaManager, IUncachedReads, IPdoConnection, IAffectedRows
{
    private ?ISourceManager $sourceManager = null;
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

    public function schema(): ISourceManager
    {
        if ($this->sourceManager === null) {
            $manager = $this->services->implementation(ISourceManager::class);
            $this->sourceManager = new $manager(
                $this->schemaBackend(), $this->services, $this->assertSchemaChangeAllowed(...), $this->invalidate(...),
                $this->sources, new SourceRegistry(new DataBase($this)),
            );
        }
        return $this->sourceManager;
    }

    public function create(ISourceDefinition $source): void { $this->schema()->create($source); }
    public function drop(string $source): void { $this->schema()->drop($source); }

    private function schemaBackend(): ISchemaManager
    {
        $contract = $this->services->has(ISchemaEditor::class) ? ISchemaEditor::class : ISchemaManager::class;
        if ($this->services->has($contract)) {
            $schema = $this->services->implementation($contract);
            return new $schema($this->adapter, $this->sources);
        }
        if (!$this->adapter instanceof ISchemaManager) {
            throw new ProviderException('This connection does not support schema management.');
        }
        return $this->adapter;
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

    public function updateRows(IQuery $query, array $data): ?int
    {
        if (!$this->adapter instanceof IAffectedRows) {
            return null;
        }

        $count = $this->adapter->updateRows($query, $data);
        if ($count !== null) {
            $this->invalidate();
        }
        return $count;
    }

    public function deleteRows(IQuery $query): ?int
    {
        if (!$this->adapter instanceof IAffectedRows) {
            return null;
        }

        $count = $this->adapter->deleteRows($query);
        if ($count !== null) {
            $this->invalidate();
        }
        return $count;
    }

    public function transaction(callable $callback): mixed
    {
        $adapter = $this->adapter;
        if (!$adapter instanceof ITransactionalAdapter) {
            throw new ProviderException('This connection does not support transactions.');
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
            throw new SourceException('Schema changes must run outside data transactions.');
        }
    }
}
