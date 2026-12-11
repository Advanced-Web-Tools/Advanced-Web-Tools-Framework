<?php

namespace dbms\interfaces;

interface IConnection
{
    /** Open the named data connection. Repeated calls may reuse it. */
    public function open(string $name = 'default'): IDatabaseConnection;
}
