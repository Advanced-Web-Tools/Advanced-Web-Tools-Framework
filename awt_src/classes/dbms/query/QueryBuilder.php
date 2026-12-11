<?php

namespace dbms\query;

use dbms\exceptions\FieldException;
use dbms\exceptions\QueryException;
use dbms\exceptions\SourceException;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDatabaseQueryBuilder;
use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISortingOrder;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourcesList;

class QueryBuilder implements IDatabaseQueryBuilder
{
    private ?string $source = null;
    private array $fields = [];
    private ?IFilter $filter = null;
    private array $joins = [];
    private array $order = [];
    private ?int $count = null;
    private int $offset = 0;

    public function __construct(
        private readonly IDatabaseConnection $connection,
        private readonly IServiceResolver $services,
        private readonly ISourcesList $sources,
    ) {}

    public function from(string|ISourceDefinition $source): static
    {
        $name = Identifier::source(is_string($source) ? $source : $source->name);
        if ($source instanceof ISourceDefinition) {
            $existing = $this->sources->findSource($name);
            if ($existing === null) {
                $this->sources->addSource($source);
            } elseif ($existing !== $source) {
                throw new SourceException("Source {$name} already has a definition on this connection.");
            }
        }
        $query = clone $this;
        $query->source = $name;
        return $query;
    }

    public function select(array $fields): static
    {
        $query = clone $this;
        $query->fields = [];
        foreach ($fields as $alias => $field) {
            $parts = Identifier::field($field);
            $name = Identifier::name(is_int($alias) ? end($parts) : $alias);
            if (isset($query->fields[$name])) {
                throw new FieldException("Duplicate projected field {$name}.");
            }
            $query->fields[$name] = $field;
        }
        return $query;
    }

    public function where(IFilter $filter): static
    {
        $query = clone $this;
        $query->filter = $filter;
        return $query;
    }

    public function with(string $source, string $sourceField, string $localField, bool $left = false): static
    {
        $source = Identifier::source($source);
        if ($source === $this->source || isset($this->joins[$source])) {
            throw new SourceException("Source {$source} is already in the query.");
        }
        Identifier::fieldName($sourceField);
        Identifier::field($localField);
        $query = clone $this;
        $query->joins[$source] = compact('source', 'sourceField', 'localField', 'left');
        return $query;
    }

    public function limit(int $count, int $offset = 0): static
    {
        if ($count < 0 || $offset < 0) {
            throw new QueryException('Count and offset must be nonnegative.');
        }
        $query = clone $this;
        $query->count = $count;
        $query->offset = $offset;
        return $query;
    }

    public function orderBy(string $field, ?ISortingOrder $direction = null): static
    {
        Identifier::field($field);
        $query = clone $this;
        $sorting = $this->connection->sortingOrders();
        $query->order[$field] = $direction ?? $sorting::ascending();
        return $query;
    }

    public function build(): IQuery
    {
        $source = $this->sourceName();
        if ($this->joins !== [] && $this->fields === []) {
            throw new QueryException('Project the fields of a joined query explicitly.');
        }

        $order = $this->order;
        if ($this->count !== null) {
            $sorting = $this->connection->sortingOrders();
            foreach ([$source, ...array_keys($this->joins)] as $name) {
                foreach ($this->sources->findSource($name)?->primaryKeyFields ?? [] as $field) {
                    if ($name === $source && isset($order[$field])) {
                        continue;
                    }
                    $order[$name . '.' . $field] ??= $sorting::ascending();
                }
            }
            if ($this->offset > 0 && $order === []) {
                throw new QueryException('Pagination requires an order or a declared primary key.');
            }
        }

        $implementation = $this->services->implementation(IQuery::class);
        return new $implementation(
            $source, $this->fields, $this->filter, array_values($this->joins), $order, $this->count, $this->offset,
        );
    }

    public function get(): array
    {
        return $this->connection->read($this->build());
    }

    public function first(): ?array
    {
        return $this->limit(min($this->count ?? 1, 1), $this->offset)->get()[0] ?? null;
    }

    public function insert(array $data): int|string|null
    {
        $this->assertWriteQuery(false);
        return $this->connection->insert($this->sourceName(), $data);
    }

    public function update(array $data): void
    {
        $this->assertWriteQuery(true);
        $this->connection->update($this->build(), $data);
    }

    public function delete(): void
    {
        $this->assertWriteQuery(true);
        $this->connection->delete($this->build());
    }

    private function sourceName(): string
    {
        return $this->source ?? throw new QueryException('Choose a source before building a query.');
    }

    private function assertWriteQuery(bool $filtered): void
    {
        if ($this->fields !== [] || $this->joins !== [] || $this->order !== [] || $this->count !== null) {
            throw new QueryException('Write queries cannot project, join, sort or paginate.');
        }
        if (($this->filter !== null) !== $filtered) {
            throw new QueryException($filtered ? 'Update and delete require a filter.' : 'Insert cannot use a filter.');
        }
    }
}
