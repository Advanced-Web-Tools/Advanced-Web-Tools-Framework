<?php

namespace dbms\provider\sql;

use dbms\exceptions\DBMSException;
use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;
use dbms\interfaces\ISourcesList;
use dbms\query\Identifier;
use dbms\query\LikePattern;
use InvalidArgumentException;

class SqlCompiler implements ISqlCompiler
{
    public function __construct(private readonly string $driver, private readonly ISourcesList $sources) {}

    public function select(IQuery $query): array
    {
        $parameters = [];
        $fields = [];
        foreach ($query->fields as $alias => $reference) {
            $fields[] = $this->field($reference, $query->source) . ' AS ' . $this->identifier($alias);
        }

        $sql = 'SELECT ' . ($fields === [] ? $this->identifier($query->source) . '.*' : implode(', ', $fields))
            . ' FROM ' . $this->identifier($query->source);
        $joined = [$query->source];
        foreach ($query->joins as $join) {
            $source = $join['source'];
            $reference = $source . '.' . $join['sourceField'];
            [$localSource] = $this->fieldParts($join['localField'], $query->source);
            if (in_array($source, $joined, true) || !in_array($localSource, $joined, true)) {
                throw new InvalidArgumentException('A join must link a new source to a source already in the query.');
            }
            $foreignType = $this->definition($reference, $source)?->type;
            $localType = $this->definition($join['localField'], $query->source)?->type;
            if ($foreignType !== null && $localType !== null
                && ($foreignType !== $localType || $foreignType === 'array')) {
                throw new InvalidArgumentException('Join fields must have the same comparable type.');
            }
            $sql .= ($join['left'] ? ' LEFT JOIN ' : ' INNER JOIN ') . $this->identifier($source)
                . ' ON ' . $this->comparisonField($reference, $source)
                . ' = ' . $this->comparisonField($join['localField'], $query->source);
            $joined[] = $source;
        }
        $sql .= $this->where($query, $parameters);

        $order = [];
        foreach ($query->order as $reference => $direction) {
            if ($this->definition($reference, $query->source)?->type === 'array') {
                throw new InvalidArgumentException('Array fields cannot be sorted.');
            }
            $field = $this->field($reference, $query->source);
            $order[] = "CASE WHEN {$field} IS NULL THEN 1 ELSE 0 END";
            $order[] = $this->comparisonField($reference, $query->source)
                . ($direction->isDescending() ? ' DESC' : ' ASC');
        }
        if ($order !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $order);
        }
        if ($query->limit !== null) {
            $sql .= ' LIMIT ? OFFSET ?';
            $parameters[] = $query->limit;
            $parameters[] = $query->offset;
        }
        return [$sql, $parameters];
    }

    public function insert(string $source, array $data, ?string $returning): array
    {
        $table = $this->identifier($source);
        if ($data === []) {
            $sql = $this->driver === 'mysql' ? "INSERT INTO {$table} () VALUES ()" : "INSERT INTO {$table} DEFAULT VALUES";
        } else {
            $columns = array_map($this->identifier(...), array_keys($data));
            $parameters = implode(', ', array_fill(0, count($data), '?'));
            $sql = "INSERT INTO {$table} (" . implode(', ', $columns) . ") VALUES ({$parameters})";
        }
        if ($returning !== null) {
            $sql .= ' RETURNING ' . $this->identifier($returning);
        }
        return [$sql, array_values($data)];
    }

    public function update(IQuery $query, array $data): array
    {
        $this->assertFilteredWrite($query);
        if ($data === []) {
            throw new InvalidArgumentException('Provide at least one field to update.');
        }
        $set = [];
        foreach ($data as $column => $value) {
            $set[] = $this->identifier($column) . ' = ?';
        }
        $parameters = array_values($data);
        $sql = 'UPDATE ' . $this->identifier($query->source) . ' SET ' . implode(', ', $set)
            . $this->where($query, $parameters);
        return [$sql, $parameters];
    }

    public function delete(IQuery $query): array
    {
        $this->assertFilteredWrite($query);
        $parameters = [];
        $sql = 'DELETE FROM ' . $this->identifier($query->source) . $this->where($query, $parameters);
        return [$sql, $parameters];
    }

    public function identifier(string $name): string
    {
        $quote = $this->driver === 'mysql' ? '`' : '"';
        return $quote . Identifier::name($name) . $quote;
    }

    private function assertFilteredWrite(IQuery $query): void
    {
        if ($query->filter === null || $query->fields !== [] || $query->joins !== []
            || $query->order !== [] || $query->limit !== null || $query->offset !== 0) {
            throw new InvalidArgumentException('SQL writes require a filter and a single unmodified source.');
        }
    }

    private function where(IQuery $query, array &$parameters): string
    {
        return $query->filter === null ? '' : ' WHERE ' . $this->filter($query->filter, $query->source, $parameters);
    }

    private function filter(IFilter $filter, string $source, array &$parameters): string
    {
        $operator = $filter->operator;
        if ($operator === IFilter::NOT) {
            return '(NOT ' . $this->filter($filter->children[0], $source, $parameters) . ')';
        }
        if ($operator === IFilter::ALL || $operator === IFilter::ANY) {
            $children = [];
            foreach ($filter->children as $child) {
                $children[] = $this->filter($child, $source, $parameters);
            }
            return '(' . implode($operator === IFilter::ALL ? ' AND ' : ' OR ', $children) . ')';
        }

        $reference = $filter->field ?? throw new InvalidArgumentException('A comparison takes a field.');
        $field = $this->field($reference, $source);
        if ($operator === IFilter::IS_NULL) {
            return "({$field} IS NULL)";
        }
        if ($operator === IFilter::IN && $filter->values === []) {
            return '(1 = 0)';
        }

        $definition = $this->definition($reference, $source);
        if ($definition !== null) {
            if ($operator === IFilter::LIKE && $definition->type !== 'string') {
                throw new InvalidArgumentException('LIKE requires a string field.');
            }
            foreach ($filter->values as $value) {
                SqlValues::assertComparison($definition, $value);
            }
        }

        $placeholders = [];
        foreach ($filter->values as $value) {
            if ($operator === IFilter::LIKE) {
                $normalized = LikePattern::forSql($value);
                $value = $this->driver === 'sqlite' ? $value : $normalized;
            }
            $parameters[] = $value;
            $placeholders[] = is_float($value) && $this->driver === 'sqlite' ? 'CAST(? AS REAL)' : '?';
        }
        $field = $this->comparisonField($reference, $source, is_string($filter->values[0] ?? null));
        $expression = match ($operator) {
            IFilter::EQUAL => "{$field} = {$placeholders[0]}",
            IFilter::IN => "{$field} IN (" . implode(', ', $placeholders) . ')',
            IFilter::BETWEEN => "{$field} BETWEEN {$placeholders[0]} AND {$placeholders[1]}",
            IFilter::LIKE => $this->like($this->field($reference, $source), $placeholders[0]),
            default => throw new DBMSException("Unsupported filter operator {$operator}."),
        };
        return "({$expression})";
    }

    private function like(string $field, string $pattern): string
    {
        if ($this->driver === 'sqlite') {
            return "awt_dbms_like({$field}, {$pattern})";
        }
        $field = $this->driver === 'mysql' ? "CONVERT({$field} USING utf8mb4) COLLATE utf8mb4_bin" : $field;
        return "{$field} LIKE {$pattern} ESCAPE '!'";
    }

    private function field(string $reference, string $source): string
    {
        [$source, $field] = $this->fieldParts($reference, $source);
        return $this->identifier($source) . '.' . $this->identifier($field);
    }

    private function comparisonField(string $reference, string $source, bool $stringOperand = false): string
    {
        $field = $this->field($reference, $source);
        $definition = $this->definition($reference, $source);
        if ($definition === null ? !$stringOperand : $definition->type !== 'string') {
            return $field;
        }
        return match ($this->driver) {
            'mysql' => "CAST({$field} AS BINARY)",
            'pgsql' => "{$field} COLLATE \"C\"",
            'sqlite' => "{$field} COLLATE BINARY",
        };
    }

    private function fieldParts(string $reference, string $source): array
    {
        $parts = Identifier::field($reference);
        return count($parts) === 2 ? $parts : [$source, $parts[0]];
    }

    private function definition(string $reference, string $source): ?\dbms\interfaces\IFieldDefinition
    {
        [$source, $name] = $this->fieldParts($reference, $source);
        $definition = $this->sources->findSource($source);
        if ($definition === null) {
            return null;
        }
        foreach ($definition->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }
        throw new InvalidArgumentException("Unknown field {$source}.{$name}.");
    }
}
