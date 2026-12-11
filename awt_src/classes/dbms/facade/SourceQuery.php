<?php

namespace dbms\facade;

use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDatabaseQueryBuilder;
use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;
use dbms\interfaces\ISortingOrder;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourceQuery;

class SourceQuery implements ISourceQuery
{
    public function __construct(
        private readonly IDatabaseConnection $connection,
        private IDatabaseQueryBuilder $builder,
    ) {}

    public function from(string|ISourceDefinition $source): static
    {
        return $this->withBuilder($this->builder->from($source));
    }

    public function select(array $fields): static
    {
        return $this->withBuilder($this->builder->select($fields));
    }

    public function where(IFilter $filter): static
    {
        return $this->withBuilder($this->builder->where($filter));
    }

    public function whereEquals(string $field, string|int|float|bool $value): static
    {
        $filters = $this->connection->filters();
        return $this->where($filters::eq($field, $value));
    }

    public function whereNull(string $field): static
    {
        $filters = $this->connection->filters();
        return $this->where($filters::isNull($field));
    }

    public function with(string $source, string $sourceField, string $localField, bool $left = false): static
    {
        return $this->withBuilder($this->builder->with($source, $sourceField, $localField, $left));
    }

    public function limit(int $count, int $offset = 0): static
    {
        return $this->withBuilder($this->builder->limit($count, $offset));
    }

    public function orderBy(string $field, ?ISortingOrder $direction = null): static
    {
        return $this->withBuilder($this->builder->orderBy($field, $direction));
    }

    public function orderByAscending(string $field): static
    {
        $sorting = $this->connection->sortingOrders();
        return $this->orderBy($field, $sorting::ascending());
    }

    public function orderByDescending(string $field): static
    {
        $sorting = $this->connection->sortingOrders();
        return $this->orderBy($field, $sorting::descending());
    }

    public function build(): IQuery { return $this->builder->build(); }
    public function get(): array { return $this->builder->get(); }
    public function first(): ?array { return $this->builder->first(); }
    public function insert(array $data): int|string|null { return $this->builder->insert($data); }
    public function update(array $data): void { $this->builder->update($data); }
    public function delete(): void { $this->builder->delete(); }

    private function withBuilder(IDatabaseQueryBuilder $builder): static
    {
        $query = clone $this;
        $query->builder = $builder;
        return $query;
    }
}
