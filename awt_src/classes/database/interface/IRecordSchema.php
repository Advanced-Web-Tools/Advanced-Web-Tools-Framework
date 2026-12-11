<?php

namespace database\interface;

/** Optional metadata for providers that expose a registered schema. */
interface IRecordSchema
{
    /** @return list<array> Schema rows containing a name and column_name. */
    public function getSchema(): array;
}
