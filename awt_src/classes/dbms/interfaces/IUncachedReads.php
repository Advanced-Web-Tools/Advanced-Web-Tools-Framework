<?php

namespace dbms\interfaces;

interface IUncachedReads
{
    /** @return list<array<string, mixed>> */
    public function readUncached(IQuery $query): array;
}
