<?php

declare(strict_types=1);

use database\DatabaseManager;
use dbms\facade\DataBase;
use dbms\facade\Field;
use dbms\source\SourceRegistry;
use installer\framework\FrameworkInstallService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class FrameworkDatabaseTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testInstalledFrameworkRunsMigrationsAndDatabaseOperations(): void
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

            $this->verifyDatabaseOperations($database);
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
}
