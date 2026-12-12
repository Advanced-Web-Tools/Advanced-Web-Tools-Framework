<?php

use database\DatabaseManager;
use database\creator\ColumnCreator;
use database\creator\TableWizard;
use database\creator\table\TableRegistry;
use database\interface\ICache;
use database\interface\IRecordQuery;
use database\provider\DatabaseProvider;
use database\provider\RecordProvider;
use dbms\DBMS;
use dbms\exceptions\DBMSException;
use dbms\exceptions\FieldException;
use dbms\exceptions\ProviderException;
use dbms\exceptions\QueryException;
use dbms\exceptions\SourceException;
use dbms\facade\DataBase;
use dbms\facade\Field;
use dbms\interfaces\IAdapterFactory;
use dbms\interfaces\IConnection;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDBMSCache;
use dbms\provider\mariadb\IMariaDbAdapterFactory;
use dbms\provider\postgresql\IPostgreSqlAdapterFactory;
use dbms\provider\sql\SqlAdapterFactory;
use dbms\provider\sqlite\ISqliteAdapterFactory;
use dbms\source\SourceRegistry;
use fixtures\dbms\RoutingFactory;
use fixtures\dbms\PackageConfigurationServices;
use fixtures\dbms\PackageFilter;
use fixtures\dbms\PackageServices;
use fixtures\dbms\PackageSortingOrder;
use fixtures\dbms\TestDBMSCache;
use fixtures\DocumentRecordProvider;
use fixtures\DocumentRecordService;
use package\facade\PackageFacade;
use package\model\repository\PackageRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use runtime\api\RuntimeAPI;
use runtime\enums\ERuntimeFlags;
use runtime\interface\IRuntime;
use service\ServiceRepository;
use uninstaller\cleanup\StorageCleanup;
use uninstaller\interfaces\IPackageCleanup;
use uninstaller\PackageUninstaller;
use vfs\storage\services\LocalFileSystemService;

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
            foreach (['services', 'services.lock', 'awt_db.php', 'package-registry.sqlite', 'owned-file', 'other-file'] as $file) {
                $path = $this->config . '/' . $file;
                if (is_file($path)) {
                    unlink($path);
                }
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
        file_put_contents(CONFIG . 'awt_db.php', "<?php\nconst DB_TYPE = 'sqlite';\nconst DB_NAME = ':memory:';\n");

        $dbms = new DBMS();
        self::assertFalse(defined('DB_TYPE'));
        $writer = $dbms->open();
        self::assertSame('sqlite', DB_TYPE);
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

    public function testPackageCanReplaceAutomaticConnectionConfiguration(): void
    {
        file_put_contents(CONFIG . 'awt_db.php', "<?php\nconst DB_TYPE = 'sqlite';\nconst DB_NAME = ':memory:';\n");
        $services = new ServiceRepository();
        self::assertTrue($services->addService(new PackageConfigurationServices()));
        self::assertTrue($services->saveOnChanges());

        $package = (new DBMS())->open('package');
        self::assertSame($package, DBMS::configure()->open('package'));
        self::assertFalse(defined('DB_TYPE'));

        $override = DBMS::configure(['default' => ['options' => ['path' => ':memory:']]])->open();
        self::assertNotSame($package, $override);
        self::assertFalse(defined('DB_TYPE'));
    }

    public function testServicesCanBeRemovedByTheirPersistedRuntimeName(): void
    {
        require_once dirname(__DIR__) . '/fixtures/RecordProvider.php';
        $serviceName = PackageServices::getName();
        $providerClass = PackageServices::class;
        $legacyServices = sprintf('a:1:{%sO:%d:"%s":0:{}}', serialize($serviceName), strlen($providerClass), $providerClass);
        file_put_contents(ServiceRepository::getStoragePath(), $legacyServices);
        $repository = new ServiceRepository();
        $repository->loadServices();

        $runtime = $this->createStub(IRuntime::class);
        $runtime->method('getFlags')->willReturn([ERuntimeFlags::ServiceProvider]);
        $runtime->method('getRuntimeName')->willReturn('dbms-package');
        $runtime->method('getServiceRepository')->willReturn($repository);
        $api = new class($runtime) extends RuntimeAPI {
            public function __construct(IRuntime $runtime) { $this->runtime = $runtime; }
            public function main(): void {}
        };

        self::assertSame('', $repository->getService($serviceName)->getProviderName());
        self::assertFalse($repository->saveOnChanges());
        $api->addServiceProvider(new PackageServices());
        self::assertTrue($repository->saveOnChanges());

        $api->addServiceProvider(new PackageConfigurationServices());
        $other = new DocumentRecordService();
        $other->setProviderName('records-package');
        self::assertTrue($repository->addService($other));
        self::assertTrue($repository->saveOnChanges());

        $repository->loadServices();
        self::assertSame('dbms-package', $repository->getService($serviceName)->getProviderName());
        self::assertFalse($api->removeServiceByProviderName('unknown'));
        self::assertTrue($api->removeServiceByProviderName('dbms-package'));
        self::assertFalse($api->removeServiceByProviderName('dbms-package'));
        self::assertTrue($repository->saveOnChanges());
        self::assertSame([$other::getName()], array_keys($repository->loadServices()));
    }

    public function testDisablingPackagePersistsServiceRemovalAndRejectsStaleRegistrations(): void
    {
        $database = DataBase::open(dbms: DBMS::configure(['default' => ['options' => ['path' => ':memory:']]]));
        $database->schema()->define('awt_package')
            ->field(Field::INT('id')->primary())
            ->field(Field::VARCHAR('name', 50))
            ->field(Field::INT('status'))
            ->create();
        $packages = $database->source('awt_package');
        $packages->insert(['id' => 7, 'name' => 'Notes', 'status' => 1]);
        $facade = new PackageFacade(new PackageRepository($database));

        $owner = new PackageServices();
        $owner->setProviderName('Notes');
        $other = new PackageConfigurationServices();
        $other->setProviderName('Other');
        $services = new ServiceRepository();
        self::assertTrue($services->addService($owner));
        self::assertTrue($services->addService($other));
        self::assertTrue($services->saveOnChanges());

        $stale = new ServiceRepository();
        $stale->loadServices();
        self::assertTrue($stale->removeService($other::getName()));

        $storage = ServiceRepository::getStoragePath();
        $contents = file_get_contents($storage);
        file_put_contents($storage, 'invalid registry');
        try {
            $facade->disablePackage(7);
            self::fail('Disabling a package must report a failed service cleanup.');
        } catch (RuntimeException $error) {
            self::assertSame('Failed to remove stored services for package Notes.', $error->getMessage());
        }
        self::assertSame(0, (int) $packages->whereEquals('id', 7)->first()['status']);
        file_put_contents($storage, $contents);

        $hookCalls = 0;
        PackageServices::$disableHook = static function () use (&$hookCalls): void {
            if (++$hookCalls === 1) {
                throw new RuntimeException('Retry disabling the service.');
            }
        };
        PackageConfigurationServices::$disableHook = static function (): void {
            self::fail('Disabling a package must only call its own service hooks.');
        };
        try {
            $facade->disablePackage(7);
            self::fail('Disabling a package must report a failed service hook.');
        } catch (RuntimeException $error) {
            self::assertSame('Disable hook for service test.dbms: Retry disabling the service.', $error->getMessage());
        }
        self::assertSame($contents, file_get_contents($storage));

        $facade->disablePackage(7);
        self::assertFalse($stale->saveOnChanges());
        self::assertSame([$other::getName()], array_keys($services->loadServices()));

        $facade->disablePackage(7);
        self::assertSame(2, $hookCalls);
        self::assertSame([$other::getName()], array_keys($services->loadServices()));
    }

    public function testAutomaticConfigurationReusesTheInstallersStagedConnection(): void
    {
        global $shared;
        define('DB_TYPE', '');
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE staged (id INTEGER NOT NULL)');
        $pdo->exec('INSERT INTO staged VALUES (7)');
        $shared['DBEngine']['PDO'] = $pdo;

        self::assertSame(['id' => 7], (new DBMS())->open()->query()->from('staged')->first());
    }

    public function testFacadeProvidesIndependentQueriesOnTheDefaultConnection(): void
    {
        define('DB_TYPE', 'sqlite');
        define('DB_NAME', ':memory:');

        $db = new DataBase();
        $connection = $db->connection();
        $schema = $db->schema();
        $field = $connection->fieldDefinitions();
        $schema->define('notes')
            ->field(new $field('id', 'integer'))
            ->field(new $field('status', 'string', required: false, nullable: true))
            ->primaryKey('id')
            ->create();

        $notes = $db->source('notes')->select(['id']);
        $published = $notes->whereEquals('status', 'published')->orderByDescending('id');
        $drafts = $notes->whereNull('status')->orderByAscending('id');

        $db->transaction(static function (DataBase $transaction): void {
            $transaction->source('notes')->insert(['id' => 1, 'status' => 'published']);
            $transaction->source('notes')->insert(['id' => 2]);
            $transaction->source('notes')->insert(['id' => 3, 'status' => 'published']);
        });

        self::assertSame($connection, DataBase::open()->connection());
        self::assertSame([['id' => 3], ['id' => 1]], $published->get());
        self::assertSame(['id' => 2], $drafts->first());
        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $notes->orderByAscending('id')->get());
        $db->source('notes')->whereEquals('id', 2)->update(['status' => 'published']);
        self::assertNull($drafts->first());
        $db->source('notes')->whereEquals('id', 3)->delete();
        self::assertSame([['id' => 2], ['id' => 1]], $published->get());
    }

    public function testLegacyManagerUsesAReplacedRecordProviderThroughTheFacade(): void
    {
        require dirname(__DIR__) . '/fixtures/RecordProvider.php';
        self::assertTrue(class_alias(DocumentRecordProvider::class, RecordProvider::class));

        $query = $this->createMock(IRecordQuery::class);
        $query->expects(self::once())->method('source')->with('notes');
        $query->expects(self::once())->method('get')->with(1, null)->willReturn([['id' => 'note-1']]);
        DocumentRecordProvider::$query = $query;

        self::assertSame(['id' => 'note-1'], (new DatabaseManager())->table('notes')->first());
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
        $facade = DataBase::open();
        $query = $facade->source('articles')->select(['id'])->whereNull('status')->orderByDescending('id');
        $definition = $query->build();
        self::assertInstanceOf(PackageFilter::class, $definition->filter);
        self::assertInstanceOf(PackageSortingOrder::class, $definition->order['id']);
        self::assertSame([['id' => '0002'], ['id' => '0001']], $query->get());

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

    public function testDbmsErrorsExposeSpecificTypesAndOriginalCauses(): void
    {
        $dbms = DBMS::configure([
            'default' => ['options' => ['path' => ':memory:']],
            'broken' => ['options' => ['path' => CONFIG . 'missing/notes.sqlite']],
        ]);
        $db = DataBase::open(dbms: $dbms);
        $field = $db->connection()->fieldDefinitions();
        $notes = $db->schema()->define('notes')
            ->field(new $field('id', 'integer'))
            ->field(new $field('metadata', 'array', required: false))
            ->primaryKey('id');
        $notes->create();
        $db->source('notes')->insert(['id' => 1]);

        $failures = [
            [FieldException::class, fn() => $db->source('notes')->insert(['id' => 'one']), null],
            [FieldException::class, fn() => $db->source('notes')->insert(['id' => 2, 'metadata' => [INF]]), JsonException::class],
            [SourceException::class, fn() => $db->source('invalid source'), null],
            [SourceException::class, $notes->create(...), null],
            [QueryException::class, fn() => $db->source('notes')->delete(), null],
            [QueryException::class, fn() => $db->source('notes')->insert(['id' => 1]), PDOException::class],
            [ProviderException::class, fn() => $dbms->open('broken'), PDOException::class],
        ];

        foreach ($failures as [$expected, $operation, $previous]) {
            try {
                $operation();
                self::fail("Expected {$expected}.");
            } catch (DBMSException $error) {
                self::assertInstanceOf($expected, $error);
                if ($previous === null) {
                    self::assertNull($error->getPrevious());
                } else {
                    self::assertInstanceOf($previous, $error->getPrevious());
                }
            }
        }
    }

    public function testSourceManagerEditsPhysicalSchemaAndKeepsLogicalFieldsInSync(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $db = DBMS::configure(['default' => ['options' => ['pdo' => $pdo]]])->open();
        $schema = $db->schema();
        $field = $db->fieldDefinitions();
        $default = $db->fieldDefaults();
        $database = new DataBase($db);
        $schema->define('awt_package')->field($schema->field('id', 'integer')->build())->primaryKey('id')->create();
        $database->source('awt_package')->insert(['id' => 7]);
        (new SourceRegistry($database))->install();

        $schema->define('articles')
            ->ownedBy(7)
            ->field(new $field('id', 'integer', generated: true))
            ->field(new $field('title', 'string'))
            ->primaryKey('id')
            ->index('articles_title', ['title'], unique: true)
            ->create();
        $schema->define('comments')
            ->field(new $field('id', 'integer'))
            ->primaryKey('id')
            ->create();
        $schema->addField('comments', new $field('article_id', 'integer', nullable: true), [
            'name' => 'comments_article_id', 'fields' => ['article_id'], 'unique' => false,
        ], [
            'name' => 'comments_article', 'fields' => ['article_id'], 'referencedSource' => 'articles',
            'referencedFields' => ['id'], 'onDelete' => 'CASCADE', 'onUpdate' => 'CASCADE',
        ]);
        $id = $db->query()->from('articles')->insert(['title' => 'First']);
        self::assertSame(1, $id);
        $db->query()->from('comments')->insert(['id' => 5, 'article_id' => $id]);

        $schema->renameSource('articles', 'posts');
        $schema->renameField('posts', 'id', 'post_id');
        $schema->renameField('posts', 'title', 'heading');
        $schema->addField('posts', new $field('active', 'boolean', defaultValue: $default::boolean(true)));
        $schema->addIndex('posts', 'posts_heading_active', ['heading', 'active']);
        self::assertFalse($schema->sourceExists('articles'));
        self::assertTrue($schema->sourceExists('posts'));
        self::assertSame(7, $schema->definition('posts')->ownerId);
        self::assertFalse($schema->fieldExists('posts', 'title'));
        self::assertTrue($schema->fieldExists('posts', 'heading'));
        self::assertSame(['post_id' => 1, 'heading' => 'First', 'active' => true], $db->query()->from('posts')->first());
        self::assertSame(2, $db->query()->from('posts')->insert(['heading' => 'Second']));

        try {
            $schema->dropIndex('comments', 'posts_heading_active');
            self::fail('An index must belong to the specified source.');
        } catch (SourceException $error) {
            self::assertStringContainsString('does not belong', $error->getMessage());
        }
        $schema->dropIndex('posts', 'posts_heading_active');
        $schema->dropField('posts', 'active');
        self::assertFalse($schema->fieldExists('posts', 'active'));

        $freshConnection = DBMS::configure(['default' => ['options' => ['pdo' => $pdo]]])->open();
        self::assertTrue($freshConnection->schema()->fieldExists('posts', 'heading'));
        $filter = $db->filters();
        $db->query()->from('posts')->where($filter::eq('post_id', $id))->delete();
        self::assertSame([], $db->query()->from('comments')->get());
        $schema->drop('comments');
        $schema->drop('posts');
        self::assertFalse($schema->sourceExists('posts'));
    }

    public function testFieldFacadeMapsPhpTypesToBlueprints(): void
    {
        foreach ([
            'int' => 'integer', 'double' => 'float', 'bool' => 'boolean',
            'array' => 'array', 'string' => 'string', 'mixed' => 'string',
        ] as $type => $expected) {
            $field = Field::fromType($type, 'value')->build();
            self::assertSame($expected, $field->type);
            self::assertSame('value', $field->name);
            self::assertFalse($field->nullable);
        }
        $value = new class {
            public ?int $value;
        };
        $type = new ReflectionProperty($value, 'value')->getType();
        $field = Field::fromType($type, 'value')->build();
        self::assertSame('integer', $field->type);
        self::assertTrue($field->nullable);
        self::assertTrue(Field::fromType('null|string', 'value')->build()->nullable);
        self::assertTrue(Field::fromType('int', 'id')->generated()->build()->generated);

        $this->expectException(FieldException::class);
        Field::fromType('int|string', 'ambiguous');
    }

    public function testFieldBlueprintDeclaresPrimaryKeysAndIndexes(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $database = DataBase::open(dbms: DBMS::configure(['default' => ['options' => ['pdo' => $pdo]]]));
        $schema = $database->schema();
        $schema->define('blueprint_notes')
            ->field(Field::INT('id')->generated()->primary())
            ->field(Field::VARCHAR('slug', 80)->unique())
            ->field(Field::VARCHAR('title', 255)->index())
            ->create();
        self::assertSame(['id'], $schema->definition('blueprint_notes')->primaryKeyFields);
        self::assertSame(1, $database->source('blueprint_notes')->insert(['slug' => 'draft', 'title' => 'Draft']));
        $schema->addField('blueprint_notes', Field::VARCHAR('category', 80)->nullable()->index('notes_category'));
        $indexes = array_column($pdo->query("PRAGMA index_list('blueprint_notes')")->fetchAll(PDO::FETCH_ASSOC), 'unique', 'name');
        self::assertSame(1, $indexes['idx_blueprint_notes_slug']);
        self::assertSame(0, $indexes['idx_blueprint_notes_title']);
        self::assertSame(0, $indexes['notes_category']);

        $schema->define('blueprint_tags')
            ->field(Field::INT('note_id')->primary())
            ->field(Field::INT('tag_id')->primary())
            ->create();
        self::assertSame(['note_id', 'tag_id'], $schema->definition('blueprint_tags')->primaryKeyFields);

        $this->expectException(QueryException::class);
        $database->source('blueprint_notes')->insert(['slug' => 'draft', 'title' => 'Other', 'category' => null]);
    }

    public function testPackageUninstallUsesThePersistentBlueprintRegistry(): void
    {
        $config = ['default' => ['options' => ['path' => $this->config . '/package-registry.sqlite']]];
        $database = DataBase::open(dbms: DBMS::configure($config));
        $schema = $database->schema();
        $schema->define('awt_package')
            ->field($schema->field('id', 'integer')->build())
            ->field($schema->field('name', 'string')->build())
            ->field($schema->field('status', 'integer')->build())
            ->primaryKey('id')->create();
        $database->source('awt_package')->insert(['id' => 7, 'name' => 'Notes', 'status' => 1]);
        $database->source('awt_package')->insert(['id' => 8, 'name' => 'Other', 'status' => 1]);
        $registry = new SourceRegistry($database);
        $registry->install();
        $registry->install();

        try {
            $schema->define('missing_owner')->ownedBy(999)
                ->field($schema->field('id', 'integer')->build())->primaryKey('id')->create();
            self::fail('An unknown owner must not leave an unregistered table.');
        } catch (DBMSException) {
            self::assertFalse($schema->sourceExists('missing_owner'));
            self::assertNull($registry->getTableId('missing_owner'));
        }

        $schema->define('notes')->ownedBy(7)
            ->field(Field::INT('id')->generated())->create();
        $id = $registry->getTableId('notes');
        self::assertNotNull($id);
        $schema->addField('notes', Field::VARCHAR('body', 255)->nullable());
        $schema->addField('notes', $schema->field('obsolete', 'string')->nullable()->build());
        $schema->renameField('notes', 'body', 'content');
        $schema->dropField('notes', 'obsolete');
        $schema->renameSource('notes', 'package_notes');
        self::assertSame($id, $registry->getTableId('package_notes'));
        self::assertNull($registry->getTableId('notes'));

        $schema->define('note_tags')->ownedBy(7)
            ->field($schema->field('id', 'integer')->build())
            ->field($schema->field('note_id', 'integer')->build())
            ->primaryKey('id')
            ->foreignKey('note_tags_note', ['note_id'], 'package_notes', ['id'])
            ->create();
        $schema->define('other_notes')->ownedBy(8)
            ->field($schema->field('id', 'integer')->build())->primaryKey('id')->create();
        self::assertSame(1, $database->source('package_notes')->insert(['content' => 'Keep until cleanup']));
        $database->source('note_tags')->insert(['id' => 1, 'note_id' => 1]);
        $schema->define('awt_storage')
            ->field($schema->field('id', 'integer')->build())
            ->field($schema->field('path', 'string')->build())
            ->field($schema->field('ownerId', 'integer')->build())
            ->field($schema->field('ownerType', 'string')->build())
            ->primaryKey('id')->create();
        $ownedFile = $this->config . '/owned-file';
        $otherFile = $this->config . '/other-file';
        file_put_contents($ownedFile, 'remove');
        file_put_contents($otherFile, 'keep');
        $database->source('awt_storage')->insert(['id' => 1, 'path' => $ownedFile, 'ownerId' => 7, 'ownerType' => 'package']);
        $database->source('awt_storage')->insert(['id' => 2, 'path' => $otherFile, 'ownerId' => 7, 'ownerType' => 'user']);

        $fresh = DataBase::open(dbms: DBMS::configure($config));
        self::assertNotSame($database->connection(), $fresh->connection());
        self::assertNull($fresh->schema()->definition('package_notes'));
        $registry = new SourceRegistry($fresh);
        self::assertSame(['package_notes', 'note_tags'], $registry->findByOwner(7));
        $columns = $fresh->source(SourceRegistry::COLUMNS)->whereEquals('table_id', $id)->orderByAscending('id')->get();
        self::assertSame(['id', 'content'], array_column($columns, 'column_name'));
        self::assertSame(['integer', 'string'], array_column($columns, 'column_type'));

        require_once dirname(__DIR__) . '/fixtures/RecordProvider.php';
        $services = new ServiceRepository();
        foreach ([new PackageServices(), new DocumentRecordService()] as $provider) {
            $provider->setProviderName('Notes');
            self::assertTrue($services->addService($provider));
        }
        $otherService = new PackageConfigurationServices();
        $otherService->setProviderName('Other');
        self::assertTrue($services->addService($otherService));
        self::assertTrue($services->saveOnChanges());

        $hookCalls = 0;
        PackageServices::$disableHook = static function (): void {
            self::fail('Uninstalling a package must run its uninstall hook.');
        };
        PackageServices::$uninstallHook = static function () use (&$hookCalls, $ownedFile): void {
            self::assertFileExists($ownedFile);
            ++$hookCalls;
        };

        $verifyOrder = $this->createMock(IPackageCleanup::class);
        $verifyOrder->expects(self::once())->method('clean')->with(7, 'Notes')->willReturnCallback(
            static function () use ($fresh, $registry, $otherService): array {
                self::assertFalse($fresh->schema()->sourceExists('package_notes'));
                self::assertFalse($fresh->schema()->sourceExists('note_tags'));
                self::assertSame([], $registry->findByOwner(7));
                self::assertNotNull($fresh->source('awt_package')->whereEquals('id', 7)->first());
                self::assertSame([$otherService::getName()], array_keys((new ServiceRepository())->loadServices()));
                return [];
            },
        );
        $uninstaller = new PackageUninstaller([$verifyOrder, new StorageCleanup($fresh, new LocalFileSystemService())], $fresh);
        self::assertTrue($uninstaller->uninstall(7), implode("\n", $uninstaller->getErrors()));
        self::assertSame(1, $hookCalls);
        self::assertNull($fresh->source('awt_package')->whereEquals('id', 7)->first());
        self::assertSame(['other_notes'], $registry->findByOwner(8));
        self::assertTrue($fresh->schema()->sourceExists('other_notes'));
        self::assertSame([], $fresh->source(SourceRegistry::COLUMNS)->whereEquals('table_id', $id)->get());
        self::assertFileDoesNotExist($ownedFile);
        self::assertFileExists($otherFile);
        self::assertSame([['id' => 2]], $fresh->source('awt_storage')->select(['id'])->get());

        $freshSchema = $fresh->schema();
        $freshSchema->define('external_notes')
            ->field($freshSchema->field('id', 'integer')->build())
            ->field($freshSchema->field('note_id', 'integer')->build())
            ->primaryKey('id')
            ->foreignKey('external_notes_note', ['note_id'], 'other_notes', ['id'])
            ->create();
        $fresh->source('other_notes')->insert(['id' => 1]);
        $fresh->source('external_notes')->insert(['id' => 1, 'note_id' => 1]);
        $retry = new PackageUninstaller([], $fresh);
        self::assertFalse($retry->uninstall(8));
        self::assertSame(['other_notes'], $registry->findByOwner(8));
        self::assertNotNull($fresh->source('awt_package')->whereEquals('id', 8)->first());
        $freshSchema->drop('external_notes');

        (new PackageFacade(new PackageRepository($fresh)))->disablePackage(8);
        self::assertSame([], $services->loadServices());
        self::assertSame([], ServiceRepository::getStoredBindings());
        self::assertTrue($services->saveServices());

        $otherHookCalls = 0;
        PackageConfigurationServices::$uninstallHook = static function () use (&$otherHookCalls): void {
            if (++$otherHookCalls === 1) {
                throw new RuntimeException('Retry service cleanup.');
            }
        };
        self::assertFalse($retry->uninstall(8));
        self::assertSame(['Package services: Uninstall hook for service test.dbms.configuration: Retry service cleanup.'], $retry->getErrors());
        self::assertNotNull($fresh->source('awt_package')->whereEquals('id', 8)->first());
        self::assertTrue($retry->uninstall(8), implode("\n", $retry->getErrors()));
        self::assertSame(2, $otherHookCalls);
        self::assertSame([], (new ServiceRepository())->loadServices());
    }

    public function testFailedBundledIndexLeavesSqliteFieldAndCatalogUnchanged(): void
    {
        $db = DBMS::configure(['default' => ['options' => ['path' => ':memory:']]])->open();
        $schema = $db->schema();
        $field = $db->fieldDefinitions();
        $schema->define('articles')->field(new $field('id', 'integer'))->index('used_index', ['id'])->create();
        $schema->define('notes')->field(new $field('id', 'integer'))->create();
        $text = new $field('body', 'string', nullable: true);
        try {
            $schema->addField('notes', $text, ['name' => 'used_index', 'fields' => ['body'], 'unique' => false]);
            self::fail('Creating an index with a duplicate name should fail.');
        } catch (SourceException $error) {
            self::assertInstanceOf(PDOException::class, $error->getPrevious());
        }
        self::assertFalse($schema->fieldExists('notes', 'body'));
        $schema->addField('notes', $text);
        $db->query()->from('notes')->insert(['id' => 1, 'body' => 'Kept']);
        self::assertSame(['id' => 1, 'body' => 'Kept'], $db->query()->from('notes')->first());

        $this->expectExceptionMessage('requires a source migration');
        $schema->modifyField('notes', new $field('body', 'integer'));
    }

    public function testTableWizardUsesSourceManagerAndPreservesTheAwtRegistry(): void
    {
        define('DB_TYPE', 'sqlite');
        define('DB_NAME', ':memory:');
        $db = DBMS::configure()->open();
        $schema = $db->schema();
        $headless = TableWizard::create()->headless();
        self::assertTrue($headless
            ->addColumn(ColumnCreator::INT('id')->autoIncrement())
            ->addColumn(ColumnCreator::TEXT('name'))
            ->addColumn(ColumnCreator::INT('creator'))
            ->createTable('awt_table'));
        self::assertTrue($headless
            ->addColumn(ColumnCreator::INT('id')->autoIncrement())
            ->addColumn(ColumnCreator::INT('table_id'))
            ->addColumn(ColumnCreator::TEXT('column_name'))
            ->addColumn(ColumnCreator::TEXT('column_type'))
            ->createTable('awt_table_structure'));

        $registry = new TableRegistry(new DataBase($db));
        $wizard = new TableWizard(42, registry: $registry);
        self::assertTrue($wizard
            ->addColumn(ColumnCreator::INT('id')->autoIncrement())
            ->addColumn(ColumnCreator::VARCHAR('label', '40')->default('Draft')->index())
            ->createTable('legacy_notes'));
        self::assertTrue($schema->sourceExists('legacy_notes'));
        self::assertSame(['legacy_notes'], $registry->findByOwner(42));
        $id = $registry->getTableId('legacy_notes');
        self::assertNotNull($id);
        self::assertSame(1, $db->query()->from('legacy_notes')->insert([]));
        self::assertSame(['id' => 1, 'label' => 'Draft'], $db->query()->from('legacy_notes')->first());

        self::assertTrue($wizard->addColumnToTable('legacy_notes', ColumnCreator::TEXT('body')->nullable()));
        self::assertTrue($wizard->renameColumn('legacy_notes', 'body', 'content'));
        self::assertFalse($schema->fieldExists('legacy_notes', 'body'));
        self::assertTrue($registry->columnExists('legacy_notes', 'content'));
        self::assertTrue($wizard->renameTable('legacy_notes', 'notes'));
        self::assertFalse($schema->sourceExists('legacy_notes'));
        self::assertSame($id, $registry->getTableId('notes'));
        self::assertSame(['notes'], $registry->findByOwner(42));
        self::assertTrue($wizard->dropColumn('notes', 'content'));
        self::assertTrue($wizard->dropIndex('notes', 'idx_legacy_notes_label'));
        self::assertTrue($wizard->dropTable('notes'));
        self::assertSame([], $registry->findByOwner(42));
        self::assertFalse($schema->sourceExists('notes'));

        $field = $db->fieldDefinitions();
        $schema->define('new_source')->field(new $field('id', 'integer'))->create();
        self::assertTrue($headless->addColumnToTable('new_source', ColumnCreator::VARCHAR('title', '20')->default('New')));
        self::assertTrue($headless->renameColumn('new_source', 'title', 'heading'));
        $db->query()->from('new_source')->insert(['id' => 7]);
        self::assertSame(['id' => 7, 'heading' => 'New'], $db->query()->from('new_source')->first());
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
