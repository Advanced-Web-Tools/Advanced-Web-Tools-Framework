<?php

use database\DatabaseManager;
use database\interface\ICache;
use database\provider\DatabaseProvider;
use dbms\DBMS;
use dbms\exceptions\DBMSException;
use dbms\interfaces\IAdapterFactory;
use dbms\interfaces\IConnection;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDBMSCache;
use dbms\provider\mariadb\IMariaDbAdapterFactory;
use dbms\provider\postgresql\IPostgreSqlAdapterFactory;
use dbms\provider\sql\SqlAdapterFactory;
use dbms\provider\sqlite\ISqliteAdapterFactory;
use fixtures\dbms\RoutingFactory;
use fixtures\dbms\PackageServices;
use fixtures\dbms\PackageSortingOrder;
use fixtures\dbms\TestDBMSCache;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use service\ServiceRepository;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DBMSTest extends TestCase
{
    private string $config;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is required.');
        }
        $root = dirname(__DIR__, 2);
        $this->config = sys_get_temp_dir() . '/awt-dbms-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->config, 0700));
        define('CONFIG', $this->config . '/');
        define('CLASSES', $root . '/awt_src/classes/');
        define('PACKAGES', $root . '/awt_packages/');
        require $root . '/awt_src/functions/autoloader.php';
        require dirname(__DIR__) . '/fixtures/DBMSPackage.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->config)) {
            if (is_file($this->config . '/services')) {
                unlink($this->config . '/services');
            }
            rmdir($this->config);
        }
    }

    public function testOpenDelegatesToInjectedConnection(): void
    {
        $opened = $this->createStub(IDatabaseConnection::class);
        $connections = $this->createMock(IConnection::class);
        $connections->expects(self::once())->method('open')->with('articles')->willReturn($opened);

        $dbms = new DBMS($connections);
        self::assertSame($opened, $dbms->open('articles'));
        self::assertSame($opened, $dbms->open('articles'));
        self::assertSame($opened, $dbms->connection('articles'));
    }

    public function testDefaultInstancesShareTheSameOpenDatabase(): void
    {
        define('DB_TYPE', 'sqlite');
        define('DB_NAME', ':memory:');

        $writer = DBMS::configure()->open();
        $field = $writer->fieldDefinitions();
        $source = $writer->sourceDefinitions();
        $writer->schema()->create(new $source('notes', [new $field('id', 'integer')], ['id']));
        $writer->query()->from('notes')->insert(['id' => 7]);

        $reader = DBMS::configure()->open();
        self::assertSame($writer, $reader);
        self::assertSame(['id' => 7], $reader->query()->from('notes')->first());

        $independent = DBMS::configure(['default' => ['options' => ['path' => ':memory:']]])->open();
        self::assertNotSame($writer, $independent);
    }

    public function testLegacyFacadeSharesTheSqliteConnectionAndTransaction(): void
    {
        define('DB_TYPE', 'sqlite');
        define('DB_NAME', ':memory:');

        $native = DBMS::configure()->open();
        $field = $native->fieldDefinitions();
        $source = $native->sourceDefinitions();
        $native->schema()->create(new $source('notes', [
            new $field('id', 'integer'),
            new $field('text', 'string'),
        ], ['id']));
        $native->query()->from('notes')->insert(['id' => 1, 'text' => 'Original']);

        $cache = $this->createMock(ICache::class);
        $cache->method('get')->willReturn(false);
        $cache->expects(self::never())->method('invalidateTable');
        $legacy = new DatabaseManager(cache: $cache);
        self::assertSame(['id' => 1, 'text' => 'Original'], $legacy->table('notes')->select()->first());
        self::assertStringContainsString('SELECT', $legacy->getLastQuery());

        try {
            (new DatabaseProvider())->transaction(function () use ($native, $legacy): void {
                self::assertTrue($legacy->table('notes')->where(['id' => 1])->update(['text' => 'Temporary']));
                $native->transaction(function () use ($native): void {
                    self::assertSame('Temporary', $native->query()->from('notes')->first()['text']);
                    $native->query()->from('notes')->insert(['id' => 2, 'text' => 'Nested']);
                });
                throw new RuntimeException('roll back the outer transaction');
            });
            self::fail('The transaction exception should propagate.');
        } catch (RuntimeException $error) {
            self::assertSame('roll back the outer transaction', $error->getMessage());
        }

        self::assertSame([['id' => 1, 'text' => 'Original']], $legacy->table('notes')->select()->get());
    }

    public function testSqlProviderIsSelectedThroughItsServiceContract(): void
    {
        foreach ([
            IMariaDbAdapterFactory::class => ['driver' => 'mariadb'],
            IPostgreSqlAdapterFactory::class => ['dsn' => 'pgsql:host=localhost;dbname=not_opened'],
            ISqliteAdapterFactory::class => ['path' => ':memory:'],
        ] as $contract => $options) {
            $dbms = DBMS::configure(['default' => ['options' => $options]], [$contract => RoutingFactory::class]);
            $connection = $dbms->open();
            self::assertSame('example', $connection->query()->from('notes')->insert(['id' => 'example']));
            self::assertSame($connection, $dbms->open());
        }
    }

    public function testStoredPackageReplacesAdapterAndSortingWithSharedQuerySemantics(): void
    {
        $repository = new ServiceRepository();
        self::assertTrue($repository->addService(new PackageServices()));
        self::assertTrue($repository->saveOnChanges());

        $dbms = DBMS::configure([
            'sql' => [
                'options' => ['dsn' => 'sqlite::memory:'],
                'bindings' => [IAdapterFactory::class => SqlAdapterFactory::class],
            ],
        ]);
        $sql = $dbms->open('sql');
        $document = DBMS::configure()->open();
        self::assertSame(PackageSortingOrder::class, $document->sortingOrders());
        self::assertSame(PackageSortingOrder::class, $sql->sortingOrders());

        $fields = $sql->fieldDefinitions();
        $sources = $sql->sourceDefinitions();
        $articles = new $sources('articles', [
            new $fields('id', 'string'),
            new $fields('status', 'string', required: false, nullable: true),
        ], ['id']);
        $comments = new $sources('comments', [
            new $fields('id', 'string'),
            new $fields('article_id', 'string'),
        ], ['id']);
        $sql->schema()->create($articles);
        $sql->schema()->create($comments);
        $document->query()->from($comments);

        $expected = [
            [['id' => '0002', 'status' => null], ['id' => '0001', 'status' => null]],
            [['id' => '0004']],
            [['id' => '0004', 'comment' => null], ['id' => '0001', 'comment' => 'b'], ['id' => '0001', 'comment' => 'c']],
        ];
        self::assertSame($expected, $this->runQueries($sql, $articles));
        self::assertSame($expected, $this->runQueries($document, $articles));
        self::assertSame(
            ['id' => '0001'],
            (new DatabaseManager())->table('articles')->select(['id'])->where(['id' => '0001'])->first(),
        );

        $this->expectException(DBMSException::class);
        $document->transaction(static fn() => null);
    }

    public function testSqlWritesAndCacheFollowTransactions(): void
    {
        $db = DBMS::configure(
            ['default' => ['options' => ['path' => ':memory:']]],
            [IDBMSCache::class => TestDBMSCache::class],
        )->open();
        $field = $db->fieldDefinitions();
        $source = $db->sourceDefinitions();
        $default = $db->fieldDefaults();
        $filter = $db->filters();
        $db->schema()->create(new $source('notes', [
            new $field('id', 'integer'),
            new $field('label', 'string', defaultValue: $default::string('%č')),
            new $field('metadata', 'array', defaultValue: $default::array(['pinned' => false])),
        ], ['id']));
        $notes = $db->query()->from('notes');
        self::assertSame(1, $notes->insert(['id' => 1]));
        $byId = $notes->where($filter::eq('id', 1));
        $original = ['id' => 1, 'label' => '%č', 'metadata' => ['pinned' => false]];
        self::assertSame($original, $byId->first());
        self::assertSame([$original], $notes->where($filter::like('label', '\\%_'))->get());
        self::assertSame([], $notes->where($filter::like('label', '\\%Č'))->get());

        try {
            $db->transaction(function () use ($byId): void {
                $byId->update(['label' => 'temporary']);
                self::assertSame('temporary', $byId->first()['label']);
                throw new RuntimeException('rollback');
            });
            self::fail('The transaction must propagate the callback error.');
        } catch (RuntimeException $error) {
            self::assertSame('rollback', $error->getMessage());
        }
        self::assertSame($original, $byId->first());

        $db->transaction(function () use ($db, $byId): void {
            $db->transaction(static fn() => $byId->update(['label' => 'committed']));
        });
        self::assertSame('committed', $byId->first()['label']);
        $byId->delete();
        self::assertNull($byId->first());
    }

    private function runQueries(IDatabaseConnection $db, \dbms\interfaces\ISourceDefinition $articles): array
    {
        $query = $db->query()->from($articles);
        $filter = $db->filters();
        $sorting = $db->sortingOrders();
        self::assertSame('0001', $query->insert(['id' => '0001']));
        $query->insert(['id' => '0002', 'status' => null]);
        $query->insert(['id' => '0003', 'status' => 'draft']);
        $query->insert(['id' => '0004', 'status' => 'published']);
        $comments = $db->query()->from('comments');
        $comments->insert(['id' => 'c', 'article_id' => '0001']);
        $comments->insert(['id' => 'b', 'article_id' => '0001']);

        return [
            $query->where($filter::isNull('status'))->select(['id', 'status'])->orderBy('id', $sorting::descending())->get(),
            $query->where($filter::not($filter::eq('status', 'draft')))->select(['id'])->get(),
            $query->where($filter::anyOf($filter::eq('id', '0001'), $filter::eq('id', '0004')))
                ->with('comments', 'article_id', 'id', left: true)
                ->select(['articles.id', 'comment' => 'comments.id'])
                ->orderBy('articles.id', $sorting::descending())->limit(3)->get(),
        ];
    }
}
