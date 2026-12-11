<?php

namespace dbms\provider\sql;

use dbms\interfaces\ISchemaManager;
use dbms\interfaces\ITransactionalAdapter;

interface ISqlAdapter extends ITransactionalAdapter, ISchemaManager {}
