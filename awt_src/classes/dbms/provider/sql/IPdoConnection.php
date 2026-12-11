<?php
namespace dbms\provider\sql;

use PDO;

/** Optional SQL compatibility capability. */
interface IPdoConnection
{
    public function pdo(): ?PDO;
}
