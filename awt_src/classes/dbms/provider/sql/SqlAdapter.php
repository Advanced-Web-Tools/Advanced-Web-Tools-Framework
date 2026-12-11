<?php
namespace dbms\provider\sql;

use dbms\exceptions\DBMSException;
use dbms\interfaces\IQuery;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourcesList;
use PDO;
use PDOException;
use PDOStatement;

class SqlAdapter implements ISqlAdapter, IPdoConnection
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ISqlCompiler $compiler,
        private readonly ISourcesList $sources,
        private readonly string $driver,
    ) {}

    public function read(IQuery $query): array
    {
        $statement = $this->execute($this->compiler->select($query));
        $records = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        $fields = $query->fields;
        if ($fields === []) {
            foreach ($this->sources->findSource($query->source)?->fields ?? [] as $field) {
                $fields[$field->name] = $field->name;
            }
        }
        $conversions = [];
        foreach ($fields as $alias => $reference) {
            $parts = explode('.', $reference, 2);
            [$source, $name] = count($parts) === 2 ? $parts : [$query->source, $parts[0]];
            foreach ($this->sources->findSource($source)?->fields ?? [] as $field) {
                if ($field->name === $name) {
                    $conversions[$alias] = $field;
                    break;
                }
            }
        }

        foreach ($records as &$record) {
            foreach ($conversions as $alias => $field) {
                $record[$alias] = SqlValues::fromStorage($field, $record[$alias] ?? null);
            }
        }
        return $records;
    }

    public function insert(string $source, array $data): int|string|null
    {
        $definition = $this->sources->findSource($source);
        $record = SqlValues::prepare($definition, $data, true);
        $key = count($definition?->primaryKeyFields ?? []) === 1 ? $definition->primaryKeyFields[0] : null;
        $returning = $key !== null && $this->driver !== 'mysql' ? $key : null;
        $statement = $this->execute($this->compiler->insert($source, $record, $returning));

        if ($returning !== null) {
            $id = $statement->fetchColumn();
        } elseif ($key !== null && array_key_exists($key, $record)) {
            $id = $record[$key];
        } elseif ($definition === null && $this->driver !== 'pgsql') {
            $id = $this->pdo->lastInsertId();
            $id = $id === '0' || $id === '' ? null : $id;
            $id = is_string($id) && (string) (int) $id === $id ? (int) $id : $id;
        } else {
            $id = null;
        }
        $statement->closeCursor();
        return is_int($id) || is_string($id) ? $id : null;
    }

    public function update(IQuery $query, array $data): void
    {
        $data = SqlValues::prepare($this->sources->findSource($query->source), $data, false);
        $this->execute($this->compiler->update($query, $data))->closeCursor();
    }

    public function delete(IQuery $query): void
    {
        $this->execute($this->compiler->delete($query))->closeCursor();
    }

    public function pdo(): PDO { return $this->pdo; }

    public function transaction(callable $callback): mixed
    {
        return PdoTransaction::run($this->pdo, $callback);
    }

    public function create(ISourceDefinition $source): void
    {
        if ($this->pdo->inTransaction()) {
            throw new DBMSException('Schema changes must run outside data transactions.');
        }
        if (($existing = $this->sources->findSource($source->name)) !== null && $existing !== $source) {
            throw new DBMSException("A different source definition is registered for {$source->name}.");
        }

        $statements = (new SqlSchema($this->compiler, $this->driver))->create($source);
        $create = function () use ($statements): void {
            foreach ($statements as $sql) {
                $this->execute([$sql, []])->closeCursor();
            }
        };
        if ($this->driver === 'mysql') {
            $create();
        } else {
            $this->transaction($create);
        }
        $this->sources->addSource($source);
    }

    public function drop(string $source): void
    {
        if ($this->pdo->inTransaction()) {
            throw new DBMSException('Schema changes must run outside data transactions.');
        }
        $this->execute(['DROP TABLE ' . $this->compiler->identifier($source), []])->closeCursor();
        $this->sources->removeSource($source);
    }

    /** @param array{string, list<mixed>} $command */
    private function execute(array $command): PDOStatement
    {
        [$sql, $bindings] = $command;
        try {
            $statement = $this->pdo->prepare($sql);
            foreach ($bindings as $index => $value) {
                $type = match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    default => PDO::PARAM_STR,
                };
                $statement->bindValue($index + 1, $value, $type);
            }
            $statement->execute();
            return $statement;
        } catch (PDOException $error) {
            throw new DBMSException('SQL operation failed.', previous: $error);
        }
    }
}
