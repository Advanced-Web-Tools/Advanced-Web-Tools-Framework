<?php

namespace dbms\interfaces;

interface ITransactionalAdapter extends IDatabaseAdapter
{
    public function transaction(callable $callback): mixed;
}
