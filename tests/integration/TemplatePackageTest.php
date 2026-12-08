<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TemplatePackageTest extends TestCase
{
    private const TEMPLATE_REVISION = 'e9f5f6fb614fbde5052d6b9d7ec90e714ec1eb05';

    public function testInstalledTemplatePackageRendersWelcomePage(): void
    {
        $workspace = sys_get_temp_dir() . '/awt-template-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($workspace, 0700));
        $server = null;

        try {
            $app = $workspace . '/app';
            $this->copyFramework($app);

            $archive = $this->prepareTemplateArchive($workspace);
            fwrite(STDOUT, "[Template Package] Prepared the installable ZIP from revision " . substr(self::TEMPLATE_REVISION, 0, 12) . "\n");

            $installation = $this->runAwt($app, ['install', 'type:sqlite', 'name:Template integration test'], "n\nn\n");
            self::assertStringContainsString('Installation completed.', $installation);
            fwrite(STDOUT, "[Template Package] Installed a clean AWT instance with SQLite\n");

            $installation = $this->runAwt($app, ['pm', 'install', $archive]);
            self::assertStringContainsString('Package installed successfully.', $installation);

            $database = new PDO("sqlite:$app/awt_db.sqlite");
            $query = $database->prepare('SELECT id FROM awt_package WHERE name = ?');
            $query->execute(['PackageName']);
            $packageId = $query->fetchColumn();
            unset($query, $database);
            self::assertNotFalse($packageId, 'Template Package was not registered.');
            fwrite(STDOUT, "[Template Package] Installed and registered PackageName (ID $packageId)\n");

            $activation = $this->runAwt($app, ['pm', 'enable', (string) $packageId]);
            self::assertStringContainsString("Package $packageId enabled.", $activation);
            fwrite(STDOUT, "[Template Package] Enabled PackageName\n");

            $serverLog = $workspace . '/server.log';
            $server = $this->startProcess(
                [PHP_BINARY, '-S', '127.0.0.1:0', '-t', 'public', 'public/index.php'],
                $app,
                $serverLog,
            );
            $address = $this->waitForServer($server, $serverLog);
            fwrite(STDOUT, "[Template Package] Started the AWT test server at $address\n");

            [$status, $body] = $this->get($address . '/');
            self::assertSame(200, $status, file_get_contents($serverLog) . "\n" . substr($body, 0, 4000));
            self::assertStringContainsString('<h1 id="welcome-heading">Welcome to PackageName</h1>', $body);
            fwrite(STDOUT, "[Template Package] GET / returned HTTP $status with the heading \"Welcome to PackageName\"\n");
        } finally {
            if ($server !== null) {
                $this->closeProcess($server);
            }
            $this->removeWorkspace($workspace);
        }
    }

    /** @param resource $server */
    private function waitForServer($server, string $log): string
    {
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $output = (string) file_get_contents($log);
            if (preg_match('/\((http:\/\/127\.0\.0\.1:\d+)\) started/', $output, $matches) === 1) {
                return $matches[1];
            }
            usleep(50_000);
        } while (proc_get_status($server)['running'] && hrtime(true) < $deadline);

        self::fail("Could not start the AWT test server.\n" . file_get_contents($log));
    }

    private function prepareTemplateArchive(string $workspace): string
    {
        $revision = self::TEMPLATE_REVISION;
        $sourcePath = getenv('AWT_TEMPLATE_SOURCE_ARCHIVE');
        if ($sourcePath === false || $sourcePath === '') {
            [$status, $body] = $this->get("https://codeload.github.com/Advanced-Web-Tools/Template-Package/zip/$revision");
            self::assertSame(200, $status, 'Could not download the pinned Template Package archive.');
            $sourcePath = $workspace . '/template-source.zip';
            self::assertSame(strlen($body), file_put_contents($sourcePath, $body));
        }

        $source = new ZipArchive();
        self::assertTrue($source->open($sourcePath, ZipArchive::RDONLY), 'Could not open the Template Package source ZIP.');
        $archive = new ZipArchive();
        $archivePath = $workspace . '/template.zip';
        try {
            self::assertTrue($archive->open($archivePath, ZipArchive::CREATE));
            $prefix = "Template-Package-$revision/";
            self::assertNotFalse($source->locateName($prefix . 'PackageName/manifest.json'), 'The pinned package manifest is missing.');
            for ($index = 0; $index < $source->numFiles; $index++) {
                $entry = $source->getNameIndex($index);
                if ($entry === false || !str_starts_with($entry, $prefix . 'PackageName/') || str_ends_with($entry, '/')) {
                    continue;
                }

                $contents = $source->getFromIndex($index);
                if ($contents === false || !$archive->addFromString(substr($entry, strlen($prefix)), $contents)) {
                    self::fail("Could not add $entry to the installable ZIP.");
                }
            }

            self::assertTrue($archive->close(), 'Could not write the installable ZIP.');
        } finally {
            $source->close();
        }

        return $archivePath;
    }

    private function runAwt(string $app, array $arguments, string $input = ''): string
    {
        $log = dirname($app) . '/awt.log';
        $process = $this->startProcess([PHP_BINARY, 'awt', ...$arguments], $app, $log, $input);
        $deadline = hrtime(true) + 30_000_000_000;
        try {
            $status = proc_get_status($process);
            while ($status['running'] && hrtime(true) < $deadline) {
                usleep(50_000);
                $status = proc_get_status($process);
            }

            $output = (string) file_get_contents($log);
            self::assertFalse($status['running'], "AWT CLI timed out.\n$output");
            self::assertSame(0, $status['exitcode'], $output);

            return $output;
        } finally {
            $this->closeProcess($process);
        }
    }

    /** @return resource */
    private function startProcess(array $command, string $directory, string $log, string $input = '')
    {
        $stdin = tmpfile();
        if ($stdin === false) {
            throw new RuntimeException('Could not open a stream for subprocess input.');
        }

        try {
            fwrite($stdin, $input);
            rewind($stdin);
            $environment = getenv();
            unset($environment['PHP_CLI_SERVER_WORKERS']);
            $process = proc_open($command, [$stdin, ['file', $log, 'wb'], ['redirect', 1]], $pipes, $directory, $environment);
            if ($process === false) {
                throw new RuntimeException('Could not start subprocess: ' . implode(' ', $command));
            }

            return $process;
        } finally {
            fclose($stdin);
        }
    }

    /** @param resource $process */
    private function closeProcess($process): void
    {
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }
        proc_close($process);
    }

    private function copyFramework(string $app): void
    {
        $root = dirname(__DIR__, 2);
        mkdir("$app/awt_data/config", 0700, true);
        foreach (['awt', 'awt_data/config/awt_config.php', 'awt_data/config/awt_dirMap.php'] as $file) {
            if (!copy("$root/$file", "$app/$file")) {
                throw new RuntimeException("Could not copy $file into the test installation.");
            }
        }

        foreach (['awt_src', 'bootstrap', 'public'] as $directory) {
            mkdir("$app/$directory", 0700);
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator("$root/$directory", FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($entries as $entry) {
                $destination = $app . substr($entry->getPathname(), strlen($root));
                $copied = $entry->isDir() ? mkdir($destination, 0700) : copy($entry->getPathname(), $destination);
                if (!$copied) {
                    throw new RuntimeException("Could not copy {$entry->getPathname()} into the test installation.");
                }
            }
        }
    }

    private function removeWorkspace(string $workspace): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($workspace);
    }

    private function get(string $url): array
    {
        $request = curl_init($url);
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_NOPROXY => '127.0.0.1',
        ]);
        $body = curl_exec($request);
        self::assertIsString($body, "GET $url failed: " . curl_error($request));

        return [curl_getinfo($request, CURLINFO_RESPONSE_CODE), $body];
    }
}
