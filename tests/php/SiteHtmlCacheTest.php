<?php

declare(strict_types=1);

use App\Http\SiteHtmlCache;
use App\Http\Storage\FileStorage;
use PHPUnit\Framework\TestCase;

final class SiteHtmlCacheTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/cv-storage-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testSavePageHtmlWritesNestedArtifact(): void
    {
        $cache = new SiteHtmlCache(new FileStorage(), $this->tempDir);
        $cache->savePageHtml('angebot/privat/kunde.de.html', '<h1>A</h1>');

        $this->assertStringEqualsFile(
            $this->tempDir . '/angebot/privat/kunde.de.html',
            '<h1>A</h1>'
        );
        $this->assertSame(
            '<h1>A</h1>',
            $cache->getPageHtml('angebot/privat/kunde.de.html')
        );
        $this->assertNull($cache->getPageHtml('angebot/privat/x.de.html'));
    }

    /** @return iterable<string, array{string}> */
    public static function pathsOutsideCache(): iterable
    {
        yield 'führendes ..' => ['../ausserhalb.html'];
        yield '.. mit Schrägstrich' => ['a/../../ausserhalb.html'];
        yield '.. mit Backslash' => ['a\\..\\ausserhalb.html'];
        yield 'absolut' => ['/tmp/ausserhalb.html'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pathsOutsideCache')]
    public function testSavePageHtmlRejectsPathOutsideCache(string $path): void
    {
        $cache = new SiteHtmlCache(new FileStorage(), $this->tempDir);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ungültiger Artefaktpfad');

        $cache->savePageHtml($path, '<h1>X</h1>');
    }

    public function testDotsInsideNamesAreNoPathSegment(): void
    {
        $cache = new SiteHtmlCache(new FileStorage(), $this->tempDir);
        foreach (['cv-private-a..b.de.html', 'cv-private-max..de.html'] as $file) {
            $cache->savePageHtml($file, '<h1>' . $file . '</h1>');

            $this->assertFileExists($this->tempDir . '/' . $file);
            $this->assertSame('<h1>' . $file . '</h1>', $cache->getPageHtml($file));
        }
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
