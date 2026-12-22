<?php

declare(strict_types=1);

use App\Cli\Setup\ProjectPublicFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Front-Controller und .htaccess aus src/resources/project-public:
 * index.php startet die Laufzeit über den Composer-Autoload, die Zeile
 * mit $vendorDir bleibt der Marker des Uploaders, vorhandene Dateien
 * gelten als erzeugt.
 */
final class ProjectPublicFilesTest extends TestCase
{
    private const UPLOADER =
        'src/cli/py/deploy/sftp_deploy_uploader.py';
    private const AUTOLOAD_LINE =
        "require \$vendorDir . '/autoload.php';";
    private const RUN_LINE =
        '\\Gaksash\\Runtime\\Runtime::run($appSlot);';

    private string $base;
    private string $project;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/project-public-'
            . bin2hex(random_bytes(6));
        mkdir($base . '/projekt', 0775, true);
        $this->base = (string) realpath($base);
        $this->project = $this->base . '/projekt';
    }

    protected function tearDown(): void
    {
        @chmod($this->project . '/public', 0775);
        (new Filesystem())->remove($this->base);
    }

    public function testWritesBothFilesFromSource(): void
    {
        $written = $this->files()->write();

        $public = $this->project . '/public';
        self::assertSame(
            [$public . '/index.php', $public . '/.htaccess'],
            $written
        );
        self::assertStringEqualsFile(
            $public . '/index.php',
            $this->source('index.php')
        );
        self::assertStringEqualsFile(
            $public . '/.htaccess',
            $this->source('.htaccess')
        );
        self::assertStringContainsString(
            'RewriteRule ^ index.php [L]',
            (string) file_get_contents($public . '/.htaccess')
        );
    }

    /** Autoload, Runtime::run und Marker des Uploaders je genau einmal. */
    public function testIndexRunsRuntimeAndHasUploaderMarkerOnce(): void
    {
        $this->files()->write();
        $index = (string) file_get_contents(
            $this->project . '/public/index.php'
        );

        self::assertSame(1, substr_count($index, self::AUTOLOAD_LINE));
        self::assertSame(1, substr_count($index, self::RUN_LINE));
        self::assertStringNotContainsString('{{', $index);
        self::assertStringNotContainsString('blaumohn', $index);
        self::assertStringNotContainsString('bootstrap', $index);
        $marker = $this->uploaderMarker();
        self::assertSame(1, substr_count($index, $marker));
        self::assertSame(
            1,
            preg_match_all(
                '/^.*\$vendorDir\s*=.*$/m',
                $index,
                $lines
            )
        );
        self::assertSame('    ' . $marker, $lines[0][0]);
    }

    public function testSameContentIsNotRewritten(): void
    {
        $this->files()->write();
        $index = $this->project . '/public/index.php';
        touch($index, 1000000000);
        clearstatcache();

        self::assertSame([], $this->files()->write());
        clearstatcache();
        self::assertSame(1000000000, filemtime($index));
    }

    public function testOtherContentIsReplaced(): void
    {
        $fs = new Filesystem();
        $index = $this->project . '/public/index.php';
        $fs->dumpFile($index, "<?php\n");
        $fs->dumpFile($this->project . '/public/robots.txt', "x\n");

        $written = $this->files()->write();

        self::assertContains($index, $written);
        self::assertStringContainsString(
            self::AUTOLOAD_LINE,
            (string) file_get_contents($index)
        );
        self::assertStringEqualsFile(
            $this->project . '/public/robots.txt',
            "x\n"
        );
    }

    public function testMissingSourceFails(): void
    {
        $package = $this->base . '/paket';
        mkdir($package);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Quelle für public/ fehlt: ' . $package . '/'
                . ProjectPublicFiles::SOURCE_DIR . '/index.php'
        );

        (new ProjectPublicFiles($package, $this->project))->write();
    }

    public function testUnwritablePublicNamesPath(): void
    {
        $public = $this->project . '/public';
        mkdir($public, 0555);
        self::assertFalse(is_writable($public), 'beschreibbar');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'public/ nicht beschreibbar: ' . $public
        );

        $this->files()->write();
    }

    /** Auch wenn beide Dateien schon stimmen. */
    public function testUnwritablePublicFailsWithCurrentFiles(): void
    {
        $this->files()->write();
        $public = $this->project . '/public';
        chmod($public, 0555);
        self::assertFalse(is_writable($public), 'beschreibbar');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'public/ nicht beschreibbar: ' . $public
        );

        $this->files()->write();
    }

    private function files(): ProjectPublicFiles
    {
        return new ProjectPublicFiles($this->repoRoot(), $this->project);
    }

    private function source(string $name): string
    {
        return (string) file_get_contents(
            $this->repoRoot() . '/' . ProjectPublicFiles::SOURCE_DIR
                . '/' . $name
        );
    }

    /** Alte Zeile aus _inject_vendor_dir() des Uploaders. */
    private function uploaderMarker(): string
    {
        $uploader = (string) file_get_contents(
            $this->repoRoot() . '/' . self::UPLOADER
        );
        self::assertSame(
            1,
            preg_match('/^\s*old = "(.*)"$/m', $uploader, $match)
        );
        return $match[1];
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
