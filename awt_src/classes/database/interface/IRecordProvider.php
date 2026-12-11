<?php

namespace database\interface;

/** Creates independent queries against a record store. */
interface IRecordProvider
{
    /** Honor $cacheEnabled when consulting or populating a read cache. */
    public function newQuery(ICache $cache, bool $cacheEnabled): IRecordQuery;
}
