<?php

declare(strict_types=1);

use database\query\QueryBuilder;
use PHPUnit\Framework\TestCase;

final class QueryBuilderTest extends TestCase
{
    public function testBuildsSelectWithWhereOrderAndLimit(): void
    {
        $payload = (new QueryBuilder('sqlite'))
            ->table('users')
            ->select(['id', 'name AS display_name'])
            ->where(['active' => 1])
            ->orderBy('id', 'DESC')
            ->buildSelect(10, 5);

        self::assertSame(
            'SELECT id, name AS display_name FROM users WHERE active = :p1 ORDER BY id DESC LIMIT :limit OFFSET :offset',
            $payload->sql
        );
        self::assertSame([':p1' => 1, ':limit' => 10, ':offset' => 5], $payload->bindings);
    }

    public function testRejectsUnsafeSelectColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new QueryBuilder('mysql'))->table('users')->select(['id; DROP TABLE users--']);
    }

    public function testAllowsAggregateAndExpressionSelectColumnsAcrossDialects(): void
    {
        foreach (['mysql', 'sqlite', 'pgsql'] as $dialect) {
            $payload = (new QueryBuilder($dialect))
                ->table('users')
                ->select(['COUNT(*) AS total', 'COALESCE(name, \'anon\') AS display_name'])
                ->buildSelect();

            self::assertSame(
                'SELECT COUNT(*) AS total, COALESCE(name, \'anon\') AS display_name FROM ' . ($dialect === 'pgsql' ? '"users"' : 'users'),
                $payload->sql
            );
        }
    }

    public function testRejectsUnsafeTableIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new QueryBuilder('mysql'))->table('users; --');
    }

    public function testBuildDeleteRequiresWhereClause(): void
    {
        $this->expectException(LogicException::class);
        (new QueryBuilder('sqlite'))->table('users')->buildDelete();
    }
}
