<?php

declare(strict_types=1);

use admin\model\AdminModel;
use database\DatabaseManager;
use dbms\DBMS;
use dbms\facade\DataBase;
use dbms\facade\Field;
use dbms\source\SourceRegistry;
use fixtures\TestModel;
use installer\framework\FrameworkInstallService;
use model\Model;
use package\model\InstalledPackage;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use setting\Settings;
use vfs\storage\enums\EOwnerType;
use vfs\storage\StorageEntry;
use vfs\storage\StorageRepository;

final class FrameworkDatabaseTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testInstalledFrameworkRunsMigrationsAndDatabaseAndModelOperations(): void
    {
        $workspace = sys_get_temp_dir() . '/awt-framework-db-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($workspace, 0700));

        try {
            $root = dirname(__DIR__, 2);
            define('ROOT', $workspace);
            define('CONFIG', $workspace . '/');
            define('DATA', $workspace . '/');
            define('CLASSES', $root . '/awt_src/classes/');
            define('PACKAGES', $root . '/awt_packages/');
            define('AWT_VERSION', '27.4.0');
            define('DB_TYPE', '');
            require $root . '/awt_src/functions/autoloader.php';
            require dirname(__DIR__) . '/fixtures/TestModel.php';

            $installer = new FrameworkInstallService();
            $configuration = $installer->validateConfiguration([
                'database_type' => 'sqlite',
                'database_name' => '',
                'host' => '',
                'username' => '',
                'password' => '',
                'website_name' => 'Integration website',
                'host_path' => '/',
            ]);

            // Stage the installation, then verify that migrations run before it is published.
            $installer->assertAvailable();
            $installer->prepareDatabase($configuration);
            self::assertFileDoesNotExist(CONFIG . 'awt_db.php');
            $database = $installer->database();
            $schema = $database->schema();
            foreach (['awt_package', SourceRegistry::TABLES, SourceRegistry::COLUMNS, 'awt_storage', 'awt_setting', 'awt_admin'] as $source) {
                self::assertTrue($schema->sourceExists($source), $source);
            }
            $packages = $database->source('awt_package')->whereEquals('id', 1);
            self::assertSame('AWT', $packages->first()['name']);
            $settings = $database->source('awt_setting')->whereEquals('name', 'Website Name');
            self::assertSame('Integration website', $settings->first()['value']);

            $installer->createAdmin([
                'email' => 'integration@example.test',
                'password' => 'integration-only-password',
                'username' => 'integration',
                'firstname' => 'Integration',
                'lastname' => 'User',
            ]);
            self::assertSame('integration', $database->source('awt_admin')->first()['username']);
            $installer->completeInstallation($configuration);
            self::assertFileExists(CONFIG . 'awt_db.php');

            $schema->define('integration_notes')->ownedBy(1)
                ->field(Field::INT('id')->generated())
                ->field(Field::VARCHAR('subject', 100))
                ->create();
            $schema->renameField('integration_notes', 'subject', 'title');
            $schema->addField('integration_notes', Field::TEXT('body')->nullable());
            self::assertTrue($schema->fieldExists('integration_notes', 'title'));
            self::assertFalse($schema->fieldExists('integration_notes', 'subject'));
            self::assertContains('integration_notes', (new SourceRegistry($database))->findByOwner(1));

            $model = $this->verifyModelMigration($database);
            $this->verifyDatabaseOperations($database);
            $this->verifyModelOperations($database, $model);
            $this->verifyFrameworkModels($database);
        } finally {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($workspace);
        }
    }

    private function verifyDatabaseOperations(DataBase $database): void
    {
        $legacy = new DatabaseManager();
        $id = $legacy->table('integration_notes')->insert(['title' => 'Original'])->executeInsert();
        self::assertSame(1, (int) $id);

        $query = $database->source('integration_notes')->whereEquals('id', $id);
        self::assertSame('Original', $query->first()['title']);

        $query->update(['title' => 'Updated', 'body' => 'From DBMS']);
        $legacyRow = $legacy->table('integration_notes')->select()->where(['id' => $id])->first();
        self::assertSame('Updated', $legacyRow['title']);
        self::assertSame('From DBMS', $legacyRow['body']);

        self::assertTrue($legacy->table('integration_notes')->where(['id' => $id])->delete());
        self::assertNull($query->first());
    }

    private function verifyModelMigration(DataBase $database): TestModel
    {
        $model = new TestModel(source: 'model_records', database: $database);
        $registry = new SourceRegistry($database);
        $schema = $database->schema();
        $model->runtimeAttribute = true;
        self::assertFalse($model->checkTable('model_records'));
        self::assertFalse($model->checkColumn('model_records', 'title'));
        self::assertTrue($model->migrate(1));
        self::assertFalse($model->migrate(1));
        self::assertTrue($model->checkTable('model_records'));
        self::assertTrue($model->checkColumn('model_records', 'title'));
        self::assertFalse($model->checkColumn('model_records', 'excluded'));
        self::assertContains('model_records', $registry->findByOwner(1));
        $columns = $schema->definition('model_records')->fields;
        self::assertSame(
            ['id', 'title', 'summary', 'value', 'creation_date', 'modification_date'],
            array_column($columns, 'name'),
        );
        self::assertTrue($columns[2]->nullable);
        self::assertSame('string', $columns[3]->type);

        return $model;
    }

    private function verifyModelOperations(DataBase $database, TestModel $model): void
    {
        $model->blacklistedProperties = ['excluded', 'runtimeAttribute'];
        $model->title = 'First';
        self::assertSame(1, $model->save());
        $row = $database->source('model_records')->whereEquals('id', 1);
        $created = $row->first();
        self::assertNotNull($created['creation_date']);
        self::assertSame($created['creation_date'], $created['modification_date']);
        $row->update(['modification_date' => '2000-01-01 00:00:00']);
        $loaded = new TestModel(1, 'model_records', database: $database);
        self::assertSame('First', $loaded->title);
        $loaded->title = 'Updated';
        $loaded->update();
        $updated = $row->first();
        self::assertSame('Updated', $updated['title']);
        self::assertSame($created['creation_date'], $updated['creation_date']);
        self::assertNotSame('2000-01-01 00:00:00', $updated['modification_date']);

        $loaded->delete();
        self::assertNull($row->first());

        $other = new class(source: 'unused_source', selectorField: 'slug', database: $database) extends Model {
            public ?int $id = null;
            public string $slug = 'first';
        };
        self::assertTrue($other->migrate(1, 'other_model_records'));
        self::assertSame('other_model_records', $other->source);
        self::assertFalse($database->schema()->sourceExists('unused_source'));
        self::assertSame(1, $other->save());
        self::assertSame(1, $other->id);
        self::assertSame('first', $other->selectorValue);
        $other->delete();
        self::assertNull($database->source('other_model_records')->first());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testModelCanChangeTheSchemaOnItsOwnDatabaseConnection(): void
    {
        $root = dirname(__DIR__, 2);
        define('CLASSES', $root . '/awt_src/classes/');
        require $root . '/awt_src/functions/autoloader.php';

        $database = DataBase::open(dbms: DBMS::configure(['default' => ['options' => ['path' => ':memory:']]]));
        $model = new class(source: 'notes', database: $database) extends Model {
            public string $title = 'First';
        };
        self::assertSame($database->schema(), $model->schema());
        self::assertTrue($model->migrate(0));
        self::assertSame(1, $model->save());

        $model->schema()->addField('notes', Field::TEXT('summary')->nullable());
        self::assertTrue($model->checkColumn('notes', 'summary'));
        $model->schema()->renameField('notes', 'summary', 'description');
        self::assertFalse($model->checkColumn('notes', 'summary'));
        self::assertTrue($model->checkColumn('notes', 'description'));
        self::assertSame('First', $database->source('notes')->first()['title']);
        $model->schema()->dropField('notes', 'description');
        self::assertFalse($model->checkColumn('notes', 'description'));
    }

    private function verifyFrameworkModels(DataBase $database): void
    {
        $package = new InstalledPackage(1, $database);
        self::assertSame('AWT', $package->getName());

        $admin = new AdminModel(1, database: $database);
        self::assertSame('integration', $admin->username);
        self::assertArrayNotHasKey('password', $admin->export());
        self::assertArrayNotHasKey('token', $admin->export());
        self::assertTrue($admin->changePassword('integration-only-password', 'changed-integration-password'));

        $setting = (new Settings($database))->fetchSettings()->getSetting('Website Name');
        self::assertNotNull($setting);
        self::assertSame('Integration website', $setting->getValue());
        $setting->setValue('Updated website');
        self::assertSame('Updated website', $database->source('awt_setting')->whereEquals('id', $setting->id)->first()['value']);

        $storage = new StorageRepository($database);
        $entry = (new StorageEntry())->setName('notes.txt')->setPath('notes.txt')->setSize(5)
            ->setOwnerId(1)->setOwnerType(EOwnerType::PACKAGE);
        $storage->create($entry);
        $stored = $storage->fetchById($entry->getId());
        self::assertSame('notes.txt', $stored->getName());
        self::assertSame(EOwnerType::PACKAGE, $stored->getOwnerType());
        self::assertSame('/storage/' . $entry->getId() . '/notes.txt', $stored->getUrl());
        self::assertTrue($storage->delete($stored));
        self::assertSame([], $storage->fetchByName('notes.txt'));
    }
}
