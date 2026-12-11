<?php

declare(strict_types=1);

use database\DatabaseManager;
use database\interface\IRecordQuery;
use database\provider\RecordProvider;
use database\provider\SqlRecordProvider;
use fixtures\DocumentRecordProvider;
use fixtures\DocumentRecordService;
use fixtures\SqlRecordService;
use model\Model;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use service\ServiceRepository;

final class RecordProviderTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRegisteredProviderSupportsModelsWithStringKeys(): void
    {
        $root = dirname(__DIR__, 2);
        $config = sys_get_temp_dir() . '/awt-records-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($config, 0700));
        define('CONFIG', $config . '/');
        define('CLASSES', $root . '/awt_src/classes/');
        define('PACKAGES', $root . '/awt_packages/');

        try {
            require_once CLASSES . 'service/interfaces/IServiceProvider.php';
            require_once CLASSES . 'service/interfaces/IServiceRepository.php';
            require_once CLASSES . 'service/ServiceRepository.php';
            require_once CLASSES . 'database/interface/IRecordProvider.php';
            require_once dirname(__DIR__) . '/fixtures/RecordProvider.php';

            $services = new ServiceRepository();
            self::assertTrue($services->addService(new DocumentRecordService()));
            self::assertTrue($services->saveOnChanges());
            require $root . '/awt_src/functions/autoloader.php';

            $id = '012345678901234567890123';
            $query = $this->createMock(IRecordQuery::class);
            $query->expects(self::exactly(4))->method('source')->with('articles');
            $query->expects(self::once())->method('insert')->with(['title' => 'Draft']);
            $query->expects(self::once())->method('executeInsert')->willReturn($id);
            $query->expects(self::exactly(3))->method('where')->with(['_id' => $id]);
            $query->expects(self::once())->method('get')->with(1, null)
                ->willReturn([['_id' => $id, 'title' => 'Draft']]);
            $query->expects(self::once())->method('update')->with(['title' => 'Published'])->willReturn(true);
            $query->expects(self::once())->method('delete')->willReturn(true);
            DocumentRecordProvider::$query = $query;

            self::assertInstanceOf(DocumentRecordProvider::class, new RecordProvider());
            $model = new class extends Model {
                public ?string $model_source = 'articles';
                public ?string $id_column = '_id';
            };

            $model->title = 'Draft';
            self::assertSame($id, $model->saveModel());
            $model->selectByID($id);
            self::assertSame($id, $model->getKey());
            $model->title = 'Published';
            self::assertTrue($model->save());
            self::assertTrue($model->deleteModel());

            $independentQuery = $this->createMock(IRecordQuery::class);
            $query->expects(self::once())->method('newQuery')->with(true)->willReturn($independentQuery);
            $independentQuery->expects(self::once())->method('source')->with('notes');
            $independentQuery->expects(self::once())->method('get')->with(1, null)->willReturn([['text' => 'Hello']]);
            $reader = (new DatabaseManager())->useConnectionFrom($model);
            self::assertSame(['text' => 'Hello'], $reader->from('notes')->first());

            $reloaded = new ServiceRepository();
            $reloaded->loadServices();
            self::assertTrue($reloaded->removeService(DocumentRecordService::getName()));
            self::assertTrue($reloaded->addService(new SqlRecordService()));
            self::assertTrue($reloaded->saveOnChanges());
            self::assertSame([strtolower(RecordProvider::class) => SqlRecordProvider::class], ServiceRepository::getStoredReplacements());
        } finally {
            if (is_file($config . '/services')) {
                unlink($config . '/services');
            }
            rmdir($config);
        }
    }
}
