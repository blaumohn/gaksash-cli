<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\SetupCommand;
use App\Cli\Setup\ProjectPublicFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * cli setup mit getrennten Wurzeln: requirements.txt kommt aus der
 * Paketwurzel, .venv wird in der Projektwurzel gesucht und angelegt,
 * npm ci läuft in der Paketwurzel, jeder andere npm-Aufruf mit
 * --prefix der Paketwurzel. Eine npm-Attrappe vorn im PATH
 * protokolliert Arbeitsordner und Argumente und legt bei ci
 * node_modules an.
 */
final class SetupRootsTest extends TestCase
{
    private const CONFIG_DIR = 'src/resources/pipeline-config';
    private const PUBLIC_SOURCE = ProjectPublicFiles::SOURCE_DIR;
    private const PIPELINE_DIR = 'pipeline-config';
    private const TEMPLATE = 'vorlagen/pruef';

    private string $base;
    private string $package;
    private string $project;
    private string $log;
    private string|false|null $path = null;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/setup-roots-'
            . bin2hex(random_bytes(6));
        $fs = new Filesystem();
        $fs->mirror(
            dirname(__DIR__, 3) . '/' . self::CONFIG_DIR,
            $base . '/paket/' . self::CONFIG_DIR
        );
        $fs->mirror(
            dirname(__DIR__, 3) . '/' . self::PUBLIC_SOURCE,
            $base . '/paket/' . self::PUBLIC_SOURCE
        );
        $fs->mirror(
            dirname(__DIR__, 3) . '/' . self::PIPELINE_DIR,
            $base . '/projekt/' . self::PIPELINE_DIR
        );
        $fs->mkdir($base . '/projekt/' . self::TEMPLATE);
        $this->base = (string) realpath($base);
        $this->package = $this->base . '/paket';
        $this->project = $this->base . '/projekt';
        $this->log = $this->base . '/aufrufe.log';
        $this->writeManifest(
            '{"scripts": {"qa:a11y:ensure-browser": "node x.mjs"}}'
        );
        $this->installNpmStub();
    }

    protected function tearDown(): void
    {
        $this->restorePath();
        @chmod($this->project . '/public', 0775);
        (new Filesystem())->remove($this->base);
    }

    public function testInstallsPackageRequirementsIntoVenv(): void
    {
        file_put_contents(
            $this->package . '/requirements.txt',
            "probe\n"
        );
        $python = $this->installFakePython();

        $tester = $this->runSetup();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertSame(
            [
                $this->project . '|' . $python
                    . ' -m pip install -q -r '
                    . $this->package . '/requirements.txt',
                $this->package . '|npm ci --loglevel=error',
                $this->project . '|npm --prefix ' . $this->package
                    . ' run qa:a11y:ensure-browser',
            ],
            $this->logLines()
        );
        self::assertDirectoryDoesNotExist($this->package . '/.venv');
    }

    /** Front-Controller und .htaccess aus der Quelle des Pakets. */
    public function testWritesProjectPublicFiles(): void
    {
        $tester = $this->runSetup();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        $expected = (new ProjectPublicFiles(
            dirname(__DIR__, 3),
            $this->base . '/unbenutzt'
        ))->contents();
        foreach ($expected as $name => $content) {
            self::assertStringEqualsFile(
                $this->project . '/public/' . $name,
                $content
            );
        }
        self::assertDirectoryDoesNotExist($this->package . '/public');
    }

    public function testUnwritablePublicFailsWithPath(): void
    {
        $public = $this->project . '/public';
        mkdir($public, 0555);
        self::assertFalse(is_writable($public), 'beschreibbar');

        $tester = $this->runSetup();

        self::assertNotSame(0, $tester->getStatusCode());
        self::assertStringContainsString(
            'public/ nicht beschreibbar: ' . $public,
            $this->flatten($tester->getDisplay())
        );
        self::assertSame([], $this->logLines());
        self::assertDirectoryDoesNotExist($this->project . '/.venv');
    }

    public function testCreatesVenvInProjectRoot(): void
    {
        $tester = $this->runSetup();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertFileExists($this->project . '/.venv/bin/python');
        self::assertDirectoryDoesNotExist($this->package . '/.venv');
    }

    /** @return iterable<string, array{string|null}> */
    public static function manifestsWithoutScript(): iterable
    {
        yield 'package.json fehlt' => [null];
        yield 'ohne scripts' => ['{"name": "verbraucher"}'];
        yield 'anderes Skript' => ['{"scripts": {"qa:a11y": "x"}}'];
        yield 'kein Objekt' => ['"qa:a11y:ensure-browser"'];
    }

    #[DataProvider('manifestsWithoutScript')]
    public function testMissingScriptGivesHintAndSucceeds(
        ?string $manifest
    ): void {
        $this->writeManifest($manifest);

        $tester = $this->runSetup();

        $display = $tester->getDisplay();
        self::assertSame(0, $tester->getStatusCode(), $display);
        self::assertMatchesRegularExpression(
            '/^Hinweis: .*qa:a11y:ensure-browser/m',
            $display
        );
        self::assertSame(
            $manifest === null
                ? []
                : [$this->package . '|npm ci --loglevel=error'],
            $this->logLines()
        );
    }

    public function testSecondSetupSkipsNpmCi(): void
    {
        $first = $this->runSetup();
        self::assertSame(
            0,
            $first->getStatusCode(),
            $first->getDisplay()
        );
        self::assertDirectoryExists($this->package . '/node_modules');
        self::assertDirectoryDoesNotExist(
            $this->project . '/node_modules'
        );

        $second = $this->runSetup();

        self::assertSame(
            0,
            $second->getStatusCode(),
            $second->getDisplay()
        );
        $ci = array_filter(
            $this->logLines(),
            static fn (string $line): bool
                => str_contains($line, 'npm ci')
        );
        self::assertSame(
            [$this->package . '|npm ci --loglevel=error'],
            array_values($ci)
        );
    }

    public function testNewerLockFileRunsNpmCiAgain(): void
    {
        mkdir($this->package . '/node_modules');
        touch($this->package . '/node_modules', time() - 60);

        $tester = $this->runSetup();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertContains(
            $this->package . '|npm ci --loglevel=error',
            $this->logLines()
        );
    }

    public function testMissingNodeFailsBeforeFirstStep(): void
    {
        $this->setPath($this->base . '/bin');

        $tester = $this->runSetup();

        self::assertNotSame(0, $tester->getStatusCode());
        self::assertStringContainsString(
            'node fehlt in PATH',
            $tester->getDisplay()
        );
        self::assertSame([], $this->logLines());
        self::assertDirectoryDoesNotExist($this->project . '/.venv');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidManifests(): iterable
    {
        yield 'abgeschnitten' => ['{"scripts": {'];
        yield 'leer' => [''];
    }

    #[DataProvider('invalidManifests')]
    public function testInvalidManifestFailsBeforeFirstStep(
        string $manifest
    ): void {
        $this->writeManifest($manifest);

        $tester = $this->runSetup();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            'Kein gültiges JSON: ' . $this->package . '/package.json',
            $tester->getDisplay()
        );
        self::assertSame([], $this->logLines());
        self::assertDirectoryDoesNotExist($this->project . '/.venv');
    }

    /**
     * Schreibt package.json der Paketwurzel mit Lockdatei; null
     * entfernt beide.
     */
    private function writeManifest(?string $json): void
    {
        $path = $this->package . '/package.json';
        $lock = $this->package . '/package-lock.json';
        if ($json === null) {
            unlink($path);
            unlink($lock);
            return;
        }
        file_put_contents($path, $json);
        file_put_contents($lock, '{}');
    }

    private function runSetup(): CommandTester
    {
        $tester = new CommandTester(new SetupCommand(
            new CliContext($this->package, $this->project)
        ));
        $tester->execute(
            [
                'pipeline' => 'dev',
                '--overrides' => json_encode(
                    ['TEMPLATE_PATH' => self::TEMPLATE]
                ),
            ],
            ['interactive' => false]
        );
        return $tester;
    }

    private function installFakePython(): string
    {
        $bin = $this->project . '/.venv/bin';
        mkdir($bin, 0775, true);
        $python = $bin . '/python3';
        file_put_contents(
            $python,
            "#!/bin/sh\n"
                . 'printf \'%s|%s %s\n\' "$(pwd -P)" "$0" "$*" >> '
                . escapeshellarg($this->log) . "\n"
        );
        chmod($python, 0755);
        return $python;
    }

    private function installNpmStub(): void
    {
        $bin = $this->base . '/bin';
        mkdir($bin, 0775, true);
        file_put_contents(
            $bin . '/npm',
            "#!/bin/sh\n"
                . 'printf \'%s|npm %s\n\' "$(pwd -P)" "$*" >> '
                . escapeshellarg($this->log) . "\n"
                . 'if [ "$1" = ci ]; then mkdir -p node_modules; fi'
                . "\n"
        );
        chmod($bin . '/npm', 0755);

        $this->path = getenv('PATH');
        $this->setPath(
            $bin . ':' . ($this->path === false ? '' : $this->path)
        );

        $probe = new Process(['sh', '-c', 'command -v npm']);
        $probe->run();
        self::assertSame($bin . '/npm', trim($probe->getOutput()));
    }

    private function setPath(string $path): void
    {
        putenv('PATH=' . $path);
        if (array_key_exists('PATH', $_ENV)) {
            $_ENV['PATH'] = $path;
        }
    }

    private function restorePath(): void
    {
        if ($this->path === null) {
            return;
        }
        if ($this->path === false) {
            putenv('PATH');
            unset($_ENV['PATH']);
            return;
        }
        putenv('PATH=' . $this->path);
        if (array_key_exists('PATH', $_ENV)) {
            $_ENV['PATH'] = $this->path;
        }
    }

    /** @return list<string> */
    private function logLines(): array
    {
        if (!is_file($this->log)) {
            return [];
        }
        return file($this->log, FILE_IGNORE_NEW_LINES) ?: [];
    }

    /** Ausgabe ohne Zeilenumbrüche der Konsole. */
    private function flatten(string $display): string
    {
        return (string) preg_replace('/\s*\n\s*/', ' ', $display);
    }
}
