<?php

declare(strict_types=1);

use App\Cli\Setup\ProjectPublicFiles;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * public/index.php des Verbrauchers erzeugt vendor/bin/cli setup: Sie
 * lädt den Bootstrap aus dem installierten Paket, ohne Handarbeit, und
 * mit der Ersetzung des Uploaders auch mit vendor neben dem Projekt.
 * Geprüft werden die Wege der Testvorlage: Startseite, Token-Seite,
 * Kontaktformular und der Weg ihres Laufzeit-Moduls (/echo).
 */
final class ConsumerFrontControllerTest extends ConsumerTestCase
{
    /** Zeile der index.php, die auf die Laufzeit im vendor zeigt. */
    private const BOOTSTRAP_LINE =
        "require \$vendorDir . '/" . self::RUNTIME
        . "/src/Http/bootstrap.php';";
    /** Beide Zeilen wie in _inject_vendor_dir() des Uploaders. */
    private const VENDOR_LINE = "\$vendorDir  = \$appSlot . '/vendor';";
    private const SLOT_LINE =
        "\$vendorDir  = dirname(__DIR__, 2) . '/{vendor_dir}';";
    private const UPLOADER =
        'src/cli/py/deploy/sftp_deploy_uploader.py';
    private const VENDOR_SLOT = 'vendor-a';
    private const TIMEOUT = 60;
    /** Token-Profil mit privater Seite in der Testinstanz. */
    private const PROFILE = 'demo';

    private ?Process $server = null;
    private string $token = '';

    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    public function testFrontControllerLoadsBootstrapOfPackage(): void
    {
        $this->createConsumer($this->repoComposerData(), false);
        $this->install();
        $public = $this->consumer . '/public';
        self::assertFileDoesNotExist($public . '/index.php');
        $this->runSetup();
        $this->build();
        $this->token = $this->addToken();
        self::assertDirectoryDoesNotExist($this->consumer . '/src');
        self::assertFileExists(
            $this->consumer . '/vendor/' . self::RUNTIME
                . '/src/Http/bootstrap.php'
        );
        $this->assertPublicLikeRepo();
        $index = (string) file_get_contents(
            $this->consumer . '/public/index.php'
        );
        self::assertSame(1, substr_count($index, self::BOOTSTRAP_LINE));
        self::assertSame(1, substr_count($index, self::VENDOR_LINE));

        $this->assertPages();

        (new Filesystem())->rename(
            $this->consumer . '/vendor',
            $this->base . '/' . self::VENDOR_SLOT
        );
        $this->assertFatal(
            $index,
            $this->consumer . '/vendor/' . self::RUNTIME
                . '/src/Http/bootstrap.php'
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

    /**
     * Jede Sprache liefert ihre Startseite, Token-Seite und ihr
     * Kontaktformular; ohne Sprache kommt die Auswahl. Ohne $index
     * bleibt public/index.php, wie setup sie erzeugt hat.
     */
    private function assertPages(?string $index = null): void
    {
        $langs = $this->contentLangs();

        $this->startServer($index);
        $pages = [];
        foreach ($langs as $lang) {
            $pages[$lang] = $this->assertHomePage($lang);
            $this->assertTokenPage($lang);
            $this->assertContactForm($lang);
            $this->assertEchoModule($lang);
        }
        self::assertSame($pages, array_unique($pages));
        $this->assertLangSelect($langs);
        $this->stopServer();
    }

    private function assertHomePage(string $lang): string
    {
        [$status, $body] = $this->get("Accept-Language: {$lang}\r\n");

        self::assertSame(200, $status, "{$lang}: {$body}");
        self::assertStringEqualsFile(
            $this->consumer
                . "/var/cache/html/start/{$lang}/index.html",
            $body
        );
        self::assertStringContainsString(
            "<html lang=\"{$lang}\"",
            $body
        );
        return $body;
    }

    /** Mit gültigem Token die private Seite des Profils. */
    private function assertTokenPage(string $lang): void
    {
        [$status, $body] = $this->get(
            "Accept-Language: {$lang}\r\n",
            '/privat?token=' . rawurlencode($this->token)
        );

        self::assertSame(200, $status, "{$lang}: {$body}");
        self::assertStringEqualsFile(
            $this->consumer . '/var/cache/html/privat-'
                . self::PROFILE . ".{$lang}.html",
            $body
        );
    }

    private function assertContactForm(string $lang): void
    {
        [$status, $body] = $this->get(
            "Accept-Language: {$lang}\r\n",
            '/kontakt'
        );

        self::assertSame(200, $status, "{$lang}: {$body}");
        self::assertStringContainsString(
            "<html lang=\"{$lang}\"",
            $body
        );
        self::assertStringContainsString('data-kontakt', $body);
        self::assertStringContainsString('name="captcha_id"', $body);
    }

    /** Laufzeit-Modul der Vorlage (php/Runtime): antwortet mit Sprache. */
    private function assertEchoModule(string $lang): void
    {
        [$status, $body] = $this->get(
            "Accept-Language: {$lang}\r\n",
            '/echo'
        );

        self::assertSame(200, $status, "{$lang}: {$body}");
        self::assertSame($lang, $body);
    }

    /** @param list<string> $langs */
    private function assertLangSelect(array $langs): void
    {
        [$status, $body] = $this->get();

        self::assertSame(300, $status, $body);
        preg_match_all('/href="\?lang=([^"]+)"/', $body, $links);
        self::assertSame($langs, $links[1], $body);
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

    /** Token für das Profil mit privater Seite, ohne Ablauf. */
    private function addToken(): string
    {
        $add = $this->vendorCli([
            'token',
            'dev',
            'add',
            self::PROFILE,
            '--no-expiry',
        ]);
        self::assertSame(0, $add->getExitCode(), $this->outputOf($add));
        $token = trim($add->getOutput());
        self::assertNotSame('', $token);
        return $token;
    }

    /**
     * vendor/bin/cli setup dev ohne Netz: npm-Attrappe vorn im PATH
     * und eine vorab angelegte .venv mit Python-Attrappe; beide
     * entfernt der Test danach wieder, build und token laufen wie
     * zuvor.
     */
    private function runSetup(): void
    {
        $bin = $this->base . '/attrappen';
        $python = $this->consumer . '/.venv/bin/python3';
        $fs = new Filesystem();
        $fs->dumpFile($bin . '/npm', "#!/bin/sh\nexit 0\n");
        $fs->dumpFile($python, "#!/bin/sh\nexit 0\n");
        $fs->chmod([$bin . '/npm', $python], 0755);

        $setup = $this->runProcess(
            [$this->consumer . '/vendor/bin/cli', 'setup', 'dev'],
            $this->foreign,
            ['PATH' => $bin . ':' . (string) getenv('PATH')]
        );

        $fs->remove([$bin, $this->consumer . '/.venv']);
        self::assertSame(
            0,
            $setup->getExitCode(),
            $this->outputOf($setup)
        );
        self::assertFileExists($this->consumer . '/public/index.php');
        self::assertFileExists($this->consumer . '/public/.htaccess');
    }

    private function build(): void
    {
        $build = $this->vendorCli(['build', 'dev']);
        self::assertSame(
            0,
            $build->getExitCode(),
            $this->outputOf($build)
        );
    }

    /** @return non-empty-list<string> CONTENT_LANGS beim Verbraucher */
    private function contentLangs(): array
    {
        $config = json_decode(
            (string) file_get_contents(
                $this->consumer . '/var/config/config.json'
            ),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $langs = preg_split(
            '/[\s,]+/',
            strtolower($config['values']['CONTENT_LANGS']),
            -1,
            PREG_SPLIT_NO_EMPTY
        );
        self::assertIsArray($langs);
        self::assertNotEmpty($langs, 'CONTENT_LANGS ist leer');
        return $langs;
    }

    private function injectVendorDir(string $index): string
    {
        return $this->replaceOnce(
            $index,
            self::VENDOR_LINE,
            str_replace(
                '{vendor_dir}',
                self::VENDOR_SLOT,
                self::SLOT_LINE
            )
        );
    }

    private function replaceOnce(
        string $text,
        string $old,
        string $new
    ): string {
        self::assertSame(
            1,
            substr_count($text, $old),
            "index.php enthält nicht genau einmal: {$old}"
        );
        return str_replace($old, $new, $text);
    }

    /**
     * Schreibt public/index.php, wenn $index gesetzt ist, und startet
     * dafür einen neuen Server, damit kein Zwischenspeicher von PHP
     * alten Stand liefert. Port 0 lässt das System einen freien Port
     * wählen.
     */
    private function startServer(?string $index): void
    {
        $public = $this->consumer . '/public';
        if ($index !== null) {
            (new Filesystem())->dumpFile(
                $public . '/index.php',
                $index
            );
        }
        $this->server = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:0', '-t', $public],
            $this->foreign,
            [
                'APP_PROJECT_ROOT' => false,
                'PHP_CLI_SERVER_WORKERS' => false,
            ],
            null,
            self::TIMEOUT
        );
        $output = '';
        $this->server->start();
        $started = $this->server->waitUntil(
            function (string $type, string $data) use (&$output): bool {
                $output .= $data;
                return $this->portIn($output) !== null;
            }
        );
        self::assertTrue($started, "PHP-Server:\n" . $output);
    }

    private function stopServer(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    private function portIn(string $output): ?int
    {
        $pattern = '~http://127\.0\.0\.1:(\d+)\) started~';
        return preg_match($pattern, $output, $match) === 1
            ? (int) $match[1]
            : null;
    }

    /** @return array{int, string} Status und Text der Antwort */
    private function get(string $header = '', string $path = '/'): array
    {
        $output = (string) $this->server?->getErrorOutput();
        $port = $this->portIn($output);
        $context = stream_context_create(['http' => [
            'header' => $header,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => self::TIMEOUT,
        ]]);
        $body = file_get_contents(
            "http://127.0.0.1:{$port}{$path}",
            false,
            $context
        );
        self::assertIsString($body);
        $status = explode(' ', $http_response_header[0])[1];
        return [(int) $status, $body];
    }
}
