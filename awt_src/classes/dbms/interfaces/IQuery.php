<?php

namespace dbms\interfaces;

interface IQuery
{
    public string $source { get; }
    /** @var array<string, string> Output name => field reference. */
    public array $fields { get; }
    public ?IFilter $filter { get; }
    /** @var list<array{source: string, sourceField: string, localField: string, left: bool}> */
    public array $joins { get; }
    /** @var array<string, ISortingOrder> */
    public array $order { get; }
    public ?int $limit { get; }
    public int $offset { get; }
}
