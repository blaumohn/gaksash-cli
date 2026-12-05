<?php

declare(strict_types=1);

namespace App\Tests\Task;

use App\Http\Runtime\RuntimeAtomicWriter;
use App\Http\Task\Publish\PublishTaskHandler;
use App\Http\Task\QueuedTask;
use App\Http\Task\QueuedTaskFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublishTaskHandlerTest extends TestCase
{
    private const HTML = '/var/tmp/publish/html';
    private const PUBLIC = '/var/tmp/publish/public';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/publish-handler-' . bin2hex(random_bytes(4));
        foreach ([self::HTML, self::PUBLIC, '/var/cache/html', '/public'] as $dir) {
            mkdir($this->root . $dir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function testCanHandlePublishType(): void
    {
        $handler = $this->makeHandler();
        $this->assertTrue($handler->canHandle('publish'));
        $this->assertFalse($handler->canHandle('token_add'));
    }

    public function testPublishesHtmlFilesToCache(): void
    {
        $this->put(self::HTML . '/home/de/index.html', '<html>A</html>');
        $this->put(self::HTML . '/home/en/index.html', '<html>B</html>');

        $result = $this->makeHandler()->handle($this->makeTask(), $this->root);

        $this->assertTrue($result->success);
        $this->assertStringEqualsFile($this->root . '/var/cache/html/home/de/index.html', '<html>A</html>');
        $this->assertStringEqualsFile($this->root . '/var/cache/html/home/en/index.html', '<html>B</html>');
    }

    public function testPublishesPublicFilesIncludingBinary(): void
    {
        $binary = "\x89PNG\r\n\x1a\n\x00\xff";
        $this->put(self::HTML . '/index.html', '<html/>');
        $this->put(self::PUBLIC . '/_astro/app.abc.js', 'js');
        $this->put(self::PUBLIC . '/media/bild.png', $binary);

        $result = $this->makeHandler()->handle($this->makeTask(), $this->root);

        $this->assertTrue($result->success);
        $this->assertStringEqualsFile($this->root . '/public/_astro/app.abc.js', 'js');
        $this->assertStringEqualsFile($this->root . '/public/media/bild.png', $binary);
    }

    public function testResultBodyContainsFileCounts(): void
    {
        $this->put(self::HTML . '/index.html', '<html/>');
        $this->put(self::PUBLIC . '/a.css', 'a');
        $this->put(self::PUBLIC . '/b.css', 'b');

        $result = $this->makeHandler()->handle($this->makeTask(), $this->root);

        $this->assertStringContainsString('1 HTML', $result->body);
        $this->assertStringContainsString('2 public', $result->body);
    }

    public function testCleansStagingAfterPublish(): void
    {
        $this->put(self::HTML . '/index.html', '<html/>');
        $this->put(self::PUBLIC . '/a.css', 'a');

        $this->makeHandler()->handle($this->makeTask(), $this->root);

        $this->assertDirectoryDoesNotExist($this->root . '/var/tmp/publish');
    }

    public function testFailsWhenHtmlStagingIsEmpty(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Keine HTML-Dateien');
        $this->makeHandler()->handle($this->makeTask(), $this->root);
    }

    public function testFailsWithoutHtmlAndLeavesPublicUnchanged(): void
    {
        $this->put(self::PUBLIC . '/a.css', 'neu');
        $this->put('/public/a.css', 'alt');

        try {
            $this->makeHandler()->handle($this->makeTask(), $this->root);
            $this->fail('Erwartete Ausnahme fehlt');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Keine HTML-Dateien', $e->getMessage());
        }

        $this->assertStringEqualsFile($this->root . '/public/a.css', 'alt');
        $this->assertDirectoryDoesNotExist($this->root . '/var/tmp/publish');
    }

    #[DataProvider('appEntryProvider')]
    public function testRejectsAppEntryInPublicStaging(string $entry): void
    {
        $this->put(self::HTML . '/index.html', '<html>neu</html>');
        $this->put('/var/cache/html/index.html', '<html>alt</html>');
        $this->put(self::PUBLIC . '/a.css', 'neu');
        $this->put('/public/a.css', 'alt');
        $this->put(self::PUBLIC . '/' . $entry, 'boese');

        try {
            $this->makeHandler()->handle($this->makeTask(), $this->root);
            $this->fail('Erwartete Ausnahme fehlt');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Einstieg der App', $e->getMessage());
        }

        $this->assertStringEqualsFile($this->root . '/public/a.css', 'alt');
        $this->assertFileDoesNotExist($this->root . '/public/' . $entry);
        $this->assertStringEqualsFile($this->root . '/var/cache/html/index.html', '<html>alt</html>');
        $this->assertDirectoryDoesNotExist($this->root . '/var/tmp/publish');
    }

    /** @return array<string, array{string}> */
    public static function appEntryProvider(): array
    {
        return [
            'index.php' => ['index.php'],
            '.htaccess' => ['.htaccess'],
            'Groß geschrieben' => ['INDEX.PHP'],
            'in Unterordner' => ['media/.htaccess'],
        ];
    }

    private function put(string $relative, string $content): void
    {
        $path = $this->root . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $content);
    }

    private function makeHandler(): PublishTaskHandler
    {
        return new PublishTaskHandler(new RuntimeAtomicWriter());
    }

    private function makeTask(): QueuedTask
    {
        $file = $this->root . '/task.ini';
        file_put_contents($file, "[task]\ntype = publish\n");
        return QueuedTaskFile::load($file);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
