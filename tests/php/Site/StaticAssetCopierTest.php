<?php

declare(strict_types=1);

use App\Cli\Site\StaticAssetCopier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Herkunft der Einträge in build/assets/static.json: Vorlagenwurzel
 * (Standard) oder Asset-Ordner des Gerüsts, mit temporären Wurzeln.
 */
final class StaticAssetCopierTest extends TestCase
{
    private string $base;
    private string $root;
    private string $template;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir()
            . '/static-asset-copier-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/app';
        $this->template = $this->root . '/vorlagen/probe';
        mkdir($this->template . '/build/assets', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->base);
    }

    public function testScaffoldEntryCopiesFromScaffoldAssets(): void
    {
        $content = "(function () { 'use strict'; })();\n\u{00e4}";
        $this->writeFile(
            $this->root . '/' . StaticAssetCopier::SCAFFOLD_ASSETS
                . '/js/keep.js',
            $content
        );
        $this->writeList([[
            'source' => 'scaffold',
            'input' => 'js/keep.js',
            'output' => 'public/js/keep.js',
        ]]);

        $output = $this->copy();

        self::assertFileEquals(
            $this->root . '/src/resources/assets/js/keep.js',
            $this->root . '/public/js/keep.js'
        );
        self::assertStringContainsString('1 kopiert', $output);
    }

    public function testEntryWithoutSourceCopiesFromTemplateRoot(): void
    {
        $this->writeFile(
            $this->template . '/build/assets/js/a.js',
            'vorlage'
        );
        $this->writeFile(
            $this->root . '/src/resources/assets/build/assets/js/a.js',
            'geruest'
        );
        $this->writeList([[
            'input' => 'build/assets/js/a.js',
            'output' => 'public/js/a.js',
        ]]);

        $this->copy();

        self::assertFileEquals(
            $this->template . '/build/assets/js/a.js',
            $this->root . '/public/js/a.js'
        );
    }

    public function testTemplateSourceCopiesFromTemplateRoot(): void
    {
        $this->writeFile($this->template . '/js/b.js', 'vorlage');
        $this->writeList([[
            'source' => 'template',
            'input' => 'js/b.js',
            'output' => 'public/js/b.js',
        ]]);

        $this->copy();

        self::assertFileEquals(
            $this->template . '/js/b.js',
            $this->root . '/public/js/b.js'
        );
    }

    public function testUnknownSourceNamesEntryAndValue(): void
    {
        $this->writeFile($this->template . '/js/b.js', 'vorlage');
        $this->writeList([
            ['input' => 'js/b.js', 'output' => 'public/js/b.js'],
            [
                'source' => 'woanders',
                'input' => 'js/b.js',
                'output' => 'public/js/c.js',
            ],
        ]);

        $this->expectFailure(
            'Statische Dateiliste, Eintrag 2: source unbekannt: '
                . 'woanders (' . $this->listPath() . ')'
        );
    }

    public function testMissingScaffoldFileNamesResolvedPath(): void
    {
        $this->writeList([[
            'source' => 'scaffold',
            'input' => 'js/fehlt.js',
            'output' => 'public/js/fehlt.js',
        ]]);

        $this->expectFailure(
            'Statische Datei fehlt: ' . $this->root
                . '/src/resources/assets/js/fehlt.js (deklariert in '
                . $this->listPath() . ')'
        );
    }

    public function testScaffoldInputWithParentSegmentFails(): void
    {
        $this->writeList([[
            'source' => 'scaffold',
            'input' => '../schemas/build-plan.schema.json',
            'output' => 'public/js/x.js',
        ]]);

        $this->expectFailure(
            'Statische Dateiliste, Eintrag 1: Pfad ungültig: '
                . '../schemas/build-plan.schema.json'
        );
    }

    public function testAbsoluteScaffoldInputFails(): void
    {
        $this->writeList([[
            'source' => 'scaffold',
            'input' => '/etc/passwd',
            'output' => 'public/js/x.js',
        ]]);

        $this->expectFailure(
            'Statische Dateiliste, Eintrag 1: Pfad ungültig: '
                . '/etc/passwd'
        );
        self::assertFileDoesNotExist($this->root . '/public/js/x.js');
    }

    private function expectFailure(string $message): void
    {
        try {
            $this->copy();
        } catch (RuntimeException $e) {
            self::assertStringContainsString(
                $message,
                $e->getMessage()
            );
            self::assertDirectoryDoesNotExist($this->root . '/public');
            return;
        }
        self::fail('Erwartete RuntimeException: ' . $message);
    }

    private function copy(): string
    {
        $output = new BufferedOutput();
        (new StaticAssetCopier(
            $this->root,
            $this->root,
            $this->template
        ))->copy($output);
        return $output->fetch();
    }

    /** @param list<array<string, string>> $files */
    private function writeList(array $files): void
    {
        $this->writeFile(
            $this->listPath(),
            json_encode(['files' => $files], JSON_THROW_ON_ERROR)
        );
    }

    private function listPath(): string
    {
        return $this->template . '/' . StaticAssetCopier::LIST_FILE;
    }

    private function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, $content);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $dir,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir()
                ? rmdir($item->getPathname())
                : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
