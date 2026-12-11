<?php

declare(strict_types=1);

namespace fixtures;

use database\interface\ICache;
use database\interface\IRecordProvider;
use database\interface\IRecordQuery;
use database\provider\RecordProvider;
use database\provider\SqlRecordProvider;
use service\interfaces\IServiceProvider;

final class DocumentRecordProvider implements IRecordProvider
{
    public static IRecordQuery $query;

    public function newQuery(ICache $cache, bool $cacheEnabled): IRecordQuery
    {
        return self::$query;
    }
}

class DocumentRecordService implements IServiceProvider
{
    public static function getName(): string
    {
        return 'document_records';
    }

    public static function getNamespace(): string
    {
        return DocumentRecordProvider::class;
    }

    public static function getReplaceNamespace(): string
    {
        return RecordProvider::class;
    }
}

final class SqlRecordService extends DocumentRecordService
{
    public static function getName(): string
    {
        return 'sql_records';
    }

    public static function getNamespace(): string
    {
        return SqlRecordProvider::class;
    }
}
