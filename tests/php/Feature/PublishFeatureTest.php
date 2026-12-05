<?php

declare(strict_types=1);

use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Task publish über /tasks/dispatch: Staging var/tmp/publish/html nach
 * var/cache/html, var/tmp/publish/public nach public.
 */
final class PublishFeatureTest extends FeatureTestCase
{
    private const HTML = '/var/tmp/publish/html';
    private const PUBLIC = '/var/tmp/publish/public';

    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->root . self::HTML, 0775, true);
        mkdir($this->root . self::PUBLIC, 0775, true);
        mkdir($this->root . '/var/tasks/results', 0775, true);
    }

    public function testPublishTaskMovesHtmlToCacheAndEmptiesStaging(): void
    {
        $app = $this->app();
        $this->put(self::HTML . '/home/de/index.html', '<html><body>Start</body></html>');
        $this->put(self::HTML . '/seite/de/index.html', '<html><body>Seite</body></html>');
        $taskId = $this->placeTask('publish');

        $this->dispatch($app);

        $this->assertSame('ok', substr($this->taskResult($taskId), 0, 2));
        $this->assertStringEqualsFile(
            $this->root . '/var/cache/html/home/de/index.html',
            '<html><body>Start</body></html>'
        );
        $this->assertStringEqualsFile(
            $this->root . '/var/cache/html/seite/de/index.html',
            '<html><body>Seite</body></html>'
        );
        $this->assertDirectoryDoesNotExist($this->root . '/var/tmp/publish');
    }

    public function testPublishTaskMovesPublicOutputsToPublic(): void
    {
        $app = $this->app();
        $this->put(self::HTML . '/home/de/index.html', '<html/>');
        $this->put(self::PUBLIC . '/_astro/app.abc.css', 'body{}');
        $this->put(self::PUBLIC . '/media/bild.svg', '<svg/>');
        $this->placeTask('publish');

        $this->dispatch($app);

        $this->assertStringEqualsFile($this->root . '/public/_astro/app.abc.css', 'body{}');
        $this->assertStringEqualsFile($this->root . '/public/media/bild.svg', '<svg/>');
    }

    public function testPublishedHtmlIsServed(): void
    {
        $app = $this->app();
        $this->put(
            self::HTML . '/start/de/index.html',
            '<html><body>Frisch</body></html>'
        );
        $this->placeTask('publish');
        $this->dispatch($app);

        $response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/?lang=de')
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Frisch', (string) $response->getBody());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('appEntryProvider')]
    public function testAppEntryInPublicStagingFailsAndKeepsPublic(string $entry): void
    {
        $app = $this->app();
        $this->put('/public/media/bild.svg', '<svg>alt</svg>');
        $before = $this->publicSnapshot();
        $this->put(self::HTML . '/home/de/index.html', '<html/>');
        $this->put(self::PUBLIC . '/media/bild.svg', '<svg>neu</svg>');
        $this->put(self::PUBLIC . '/' . $entry, 'ersetzt');
        $taskId = $this->placeTask('publish');

        $this->dispatch($app);

        $this->assertStringStartsWith('error:', $this->taskResult($taskId));
        $this->assertStringContainsString($entry, $this->taskResult($taskId));
        $this->assertSame($before, $this->publicSnapshot());
    }

    /** @return array<string, array{string}> */
    public static function appEntryProvider(): array
    {
        return [
            'index.php' => ['index.php'],
            '.htaccess' => ['.htaccess'],
        ];
    }

    public function testMissingHtmlFailsWithMessage(): void
    {
        $app = $this->app();
        $this->put(self::PUBLIC . '/media/bild.svg', '<svg/>');
        $taskId = $this->placeTask('publish');

        $this->dispatch($app);

        $this->assertStringStartsWith(
            'error: Keine HTML-Dateien in: ',
            $this->taskResult($taskId)
        );
        $this->assertFileDoesNotExist($this->root . '/public/media/bild.svg');
    }

    public function testFormerCvPublishTypeHasNoHandler(): void
    {
        $app = $this->app();
        $this->put(self::HTML . '/home/de/index.html', '<html/>');
        $former = 'cv_publish';
        $taskId = $this->placeTask($former);

        $this->dispatch($app);

        $this->assertSame(
            "error: Kein Handler für Task-Typ: {$former}",
            $this->taskResult($taskId)
        );
        $this->assertFileDoesNotExist($this->root . '/var/cache/html/home/de/index.html');
    }

    private function dispatch(\Slim\App $app): void
    {
        $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/tasks/dispatch')
        );
    }

    private function put(string $relative, string $content): void
    {
        $path = $this->root . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $content);
    }

    private function placeTask(string $type): string
    {
        $taskId = bin2hex(random_bytes(16));
        file_put_contents(
            $this->root . '/var/tasks/publish.ini',
            "[task]\ntype = {$type}\ntask_id = {$taskId}\n"
        );
        return $taskId;
    }

    private function taskResult(string $taskId): string
    {
        $path = $this->root . '/var/tasks/results/' . $taskId . '.result';
        $this->assertFileExists($path);
        return (string) file_get_contents($path);
    }

    /** @return array<string, string> Pfad relativ zu public => Inhalt */
    private function publicSnapshot(): array
    {
        $base = $this->root . '/public';
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[substr($file->getPathname(), strlen($base) + 1)]
                    = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }
}
