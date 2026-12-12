<?php

namespace model;

use dbms\facade\DataBase;
use object\ObjectCollection;

abstract class ModelCollection implements \IteratorAggregate, \Countable
{
    private string $model;
    private string $collectionTable;
    private DataBase $database;
    public ObjectCollection $obCollection;

    public function __construct(string $table = '', ?DataBase $database = null)
    {
        $this->database = $database ?? new DataBase();
        $this->model = $this->getModel();
        if (!is_subclass_of($this->model, Model::class)) {
            throw new \InvalidArgumentException('Collection model must extend Model.');
        }

        $this->collectionTable = $table === '' ? $this->getTable() : $table;
        $key = $this->createModel()->selectorField ?? 'id';
        $this->obCollection = new ObjectCollection();
        $this->obCollection->setKey($key)->setStrictType(Model::class);

        foreach ($this->database->source($this->collectionTable)->get() as $row) {
            $this->obCollection->add($this->createModel($row));
        }
        $this->obCollection->sortByKey();
    }

    abstract public function getModel(): string;

    protected function createModel(?array $data = null): Model
    {
        $model = (new $this->model(null))->useDatabase($this->database);
        if ($data !== null) {
            $model->setSource($this->collectionTable);
            $model->fromArray($data);
            $model->setSelectorValue($data[$model->selectorField] ?? null);
        }

        return $model;
    }

    public function getIterator(): \Traversable
    {
        yield from $this->obCollection->toArray();
    }

    public function count(): int
    {
        return count($this->obCollection->toArray());
    }

    protected function getTable(): string
    {
        return $this->createModel()->source;
    }
}
