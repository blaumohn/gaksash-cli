<?php

declare(strict_types=1);

use App\Cli\Setup\ProjectPublicFiles;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

/**
 * public/index.php des Verbrauchers erzeugt vendor/bin/cli setup: Sie
 * startet die Laufzeit über den Composer-Autoload (Runtime::run), ohne
 * Handarbeit und ohne Paketpfad, und mit der Ersetzung des Uploaders
 * auch mit vendor neben dem Projekt. Geprüft werden die Wege der
 * Testvorlage: Startseite, Token-Seite, Kontaktformular und die Wege
 * ihres Laufzeit-Moduls (/angebot).
 */
final class ConsumerFrontControllerTest extends ConsumerServerTestCase
{
    /** Zeilen der index.php, die die Laufzeit starten. */
    private const AUTOLOAD_LINE =
        "require \$vendorDir . '/autoload.php';";
    private const RUN_LINE =
        '\\Gaksash\\Runtime\\Runtime::run($appSlot);';
    private const UPLOADER =
        'src/cli/py/deploy/sftp_deploy_uploader.py';

    public function testFrontControllerRunsRuntimeViaAutoload(): void
    {
        $this->createConsumer($this->repoComposerData(), false);
        $this->install();
        $public = $this->consumer . '/public';
        self::assertFileDoesNotExist($public . '/index.php');
        $this->runSetup();
        $this->build();
        $this->token = $this->addToken();
        self::assertDirectoryDoesNotExist($this->consumer . '/src');
        $this->assertPublicLikeRepo();
        $index = (string) file_get_contents(
            $this->consumer . '/public/index.php'
        );
        self::assertSame(1, substr_count($index, self::AUTOLOAD_LINE));
        self::assertSame(1, substr_count($index, self::RUN_LINE));
        self::assertStringNotContainsString('{{', $index);
        self::assertStringNotContainsString(self::RUNTIME, $index);
        self::assertSame(1, substr_count($index, self::VENDOR_LINE));

        $this->assertPages();
        $this->assertAngebotAnnehmen();

        (new Filesystem())->rename(
            $this->consumer . '/vendor',
            $this->base . '/' . self::VENDOR_SLOT
        );
        $this->assertFatal(
            $index,
            $this->consumer . '/vendor/autoload.php'
        );
        $this->assertPages($this->injectVendorDir($index));
    }

    /** Die Ersetzung im Test bleibt gleich der im Uploader. */
    public function testReplacementMatchesUploader(): void
    {
        $uploader = (string) file_get_contents(
            $this->repoRoot() . '/' . self::UPLOADER
        );

        self::assertStringContainsString(
            'old = "' . self::VENDOR_LINE . '"',
            $uploader
        );
        self::assertStringContainsString(
            'new = f"' . self::SLOT_LINE . '"',
            $uploader
        );
    }

    #[DataProvider('wrongCounts')]
    public function testReplacementNeedsExactlyOneLine(
        string $line,
        int $count
    ): void {
        $text = str_repeat($line . "\n", $count);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('genau einmal');

        $this->replaceOnce($text, $line, '');
    }

    /** @return array<string, array{string, int}> */
    public static function wrongCounts(): array
    {
        return [
            'vendor fehlt' => [self::VENDOR_LINE, 0],
            'vendor doppelt' => [self::VENDOR_LINE, 2],
        ];
    }

    /**
     * public/ des Verbrauchers gleicht dem, was die CLI des Repos
     * erzeugt: Front-Controller und .htaccess.
     */
    private function assertPublicLikeRepo(): void
    {
        $repo = new ProjectPublicFiles(
            $this->repoRoot(),
            $this->base . '/repo-projekt'
        );
        foreach ($repo->contents() as $name => $content) {
            self::assertStringEqualsFile(
                $this->consumer . '/public/' . $name,
                $content
            );
        }
    }

    /** Antwort 500; die Fehlerdatei nennt den Pfad $missing. */
    private function assertFatal(string $index, string $missing): void
    {
        $logDir = $this->base . '/log';
        (new Filesystem())->remove($logDir);

        $this->startServer($index);
        [$status, $body] = $this->get();
        $this->stopServer();

        self::assertSame(500, $status, $body);
        self::assertStringContainsString(
            $missing,
            (string) file_get_contents($logDir . '/error.log')
        );
    }
}
