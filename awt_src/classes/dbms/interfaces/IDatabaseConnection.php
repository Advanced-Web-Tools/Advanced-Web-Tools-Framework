<?php

namespace dbms\interfaces;

interface IDatabaseConnection
{
    public function query(): IDatabaseQueryBuilder;
    /** @return class-string<IFilter> */
    public function filters(): string;
    /** @return class-string<ISortingOrder> */
    public function sortingOrders(): string;
    /** @return class-string<IFieldDefault> */
    public function fieldDefaults(): string;
    /** @return class-string<IFieldDefinition> */
    public function fieldDefinitions(): string;
    /** @return class-string<ISourceDefinition> */
    public function sourceDefinitions(): string;
    /** @return list<array<string, mixed>> */
    public function read(IQuery $query): array;
    public function insert(string $source, array $data): int|string|null;
    public function update(IQuery $query, array $data): void;
    public function delete(IQuery $query): void;
    /** The default connection exposes the full ISourceManager through this method. */
    public function schema(): ISchemaManager;
    public function transaction(callable $callback): mixed;
}
