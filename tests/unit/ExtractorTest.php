<?php

declare(strict_types=1);

use installer\package\Extractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use vfs\transient\TransientStorageEntry;

final class ExtractorTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'awt-extractor-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tmpDir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tmpDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->tmpDir);
    }

    public function testExtractsValidArchive(): void
    {
        $zipPath = $this->createZip(['hello.txt' => 'world']);
        $extractor = new Extractor(
            new ZipArchive(),
            new TransientStorageEntry('valid.zip', $zipPath),
            $this->tmpDir . DIRECTORY_SEPARATOR . 'out-'
        );

        $extractor->extract();

        self::assertFileExists($extractor->getDestination() . DIRECTORY_SEPARATOR . 'hello.txt');
        self::assertSame('world', file_get_contents($extractor->getDestination() . DIRECTORY_SEPARATOR . 'hello.txt'));
    }

    #[DataProvider('unsafeEntryProvider')]
    public function testRejectsZipSlipEntries(string $unsafeEntry): void
    {
        $zipPath = $this->createZip([$unsafeEntry => 'bad']);
        $extractor = new Extractor(
            new ZipArchive(),
            new TransientStorageEntry('unsafe.zip', $zipPath),
            $this->tmpDir . DIRECTORY_SEPARATOR . 'out-'
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsafe ZIP entry path.');
        $extractor->extract();
    }

    public static function unsafeEntryProvider(): array
    {
        return [
            'parent traversal' => ['../evil.txt'],
            'nested traversal' => ['sub/../../evil.txt'],
            'leading slash' => ['/etc/passwd'],
            'windows drive' => ['C:evil.txt'],
        ];
    }

    private function createZip(array $entries): string
    {
        $path = $this->tmpDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return $path;
    }
}
