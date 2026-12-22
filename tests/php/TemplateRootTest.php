<?php

declare(strict_types=1);

use Gaksash\Runtime\TemplateRoot;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Jede Pfadregel für TEMPLATE_PATH wird mit einer eigenen Eingabe
 * geprüft, damit kein gemeinsamer Fehlergrund eine andere Regel
 * verdeckt.
 */
final class TemplateRootTest extends TestCase
{
    private string $base;
    private string $appRoot;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/template-root-'
            . bin2hex(random_bytes(6));
        $this->appRoot = $this->base . '/app';
        $fs = new Filesystem();
        $fs->mkdir([
            $this->appRoot . '/vorlagen/eins/build',
            $this->appRoot . '/public/vorlage',
            $this->base . '/aussen',
        ]);
        $link = $this->appRoot . '/vorlagen/link-aussen';
        symlink('../../aussen', $link);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->base);
    }

    public function testResolvesRelativeDirectoryCanonically(): void
    {
        self::assertSame(
            realpath($this->appRoot . '/vorlagen/eins'),
            TemplateRoot::resolve($this->appRoot, 'vorlagen/eins')
        );
    }

    public function testRejectsEmptyValue(): void
    {
        $this->expectRejection('', 'TEMPLATE_PATH: Wert ist leer');
    }

    public function testRejectsExistingAbsolutePathInsideAppRoot(): void
    {
        $absolute = $this->appRoot . '/vorlagen/eins';
        self::assertDirectoryExists($absolute);
        $this->expectRejection(
            $absolute,
            'TEMPLATE_PATH: absoluter Pfad nicht erlaubt: ' . $absolute
        );
    }

    public function testRejectsDotDotSegmentOfExistingPath(): void
    {
        $value = 'vorlagen/eins/build/..';
        self::assertDirectoryExists($this->appRoot . '/' . $value);
        $this->expectRejection(
            $value,
            'TEMPLATE_PATH: Pfad mit ..-Segment nicht erlaubt: '
                . $value
        );
    }

    public function testRejectsRelativeSymlinkLeavingAppRoot(): void
    {
        self::assertDirectoryExists(
            $this->appRoot . '/vorlagen/link-aussen'
        );
        $this->expectRejection(
            'vorlagen/link-aussen',
            'TEMPLATE_PATH: Vorlagenwurzel liegt außerhalb des '
                . 'App-Roots: vorlagen/link-aussen'
        );
    }

    public function testRejectsExistingDirectoryUnderPublic(): void
    {
        $this->expectRejection(
            'public/vorlage',
            'TEMPLATE_PATH: Vorlagenwurzel liegt in der öffentlichen '
                . 'Ablage public/: public/vorlage'
        );
    }

    public function testRejectsMissingRelativePath(): void
    {
        $this->expectRejection(
            'vorlagen/fehlt',
            'TEMPLATE_PATH: Vorlagenwurzel fehlt: '
                . realpath($this->appRoot) . '/vorlagen/fehlt'
        );
    }

    private function expectRejection(
        string $value,
        string $message
    ): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        TemplateRoot::resolve($this->appRoot, $value);
    }
}
