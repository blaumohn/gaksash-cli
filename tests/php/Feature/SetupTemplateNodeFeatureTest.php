<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\SetupCommand;
use App\Cli\Setup\ProjectPublicFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * cli setup <pipeline> installiert Node-Abhängigkeiten einer Vorlage
 * mit npm ci in deren Wurzel. Eine npm-Attrappe vorn im PATH
 * protokolliert je Aufruf Arbeitsverzeichnis und Argumente; die
 * venv-Anlage im Test-Root läuft echt.
 */
final class SetupTemplateNodeFeatureTest extends TestCase
{
    private const CONFIG_DIR = 'src/resources/pipeline-config';
    private const PIPELINE_DIR = 'pipeline-config';
    private const TEMPLATE = 'vorlagen/pruef';
    private const FIXTURE = __DIR__
        . '/../Setup/fixtures/template-node';

    private string $base;
    private string $root;
    private string $log;
    private string $failMarker;
    private string|false|null $path = null;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/setup-template-node-'
            . bin2hex(random_bytes(6));
        $this->root = $this->base . '/app';
        $fs = new Filesystem();
        $dirs = [
            self::CONFIG_DIR,
            self::PIPELINE_DIR,
            ProjectPublicFiles::SOURCE_DIR,
        ];
        foreach ($dirs as $dir) {
            $fs->mirror(
                dirname(__DIR__, 3) . '/' . $dir,
                $this->root . '/' . $dir
            );
        }
        $fs->mkdir($this->templateDir());
        $this->root = (string) realpath($this->root);
        $this->log = $this->base . '/npm.log';
        $this->failMarker = $this->base . '/npm-ci-fails';
        file_put_contents(
            $this->root . '/package.json',
            '{"scripts": {"qa:a11y:ensure-browser": "node x.mjs"}}'
        );
        file_put_contents($this->root . '/package-lock.json', '{}');
        $this->installNpmStub();
    }

    protected function tearDown(): void
    {
        $this->restorePath();
        (new Filesystem())->remove($this->base);
    }

    public function testMissingLockFileFailsBeforeFirstStep(): void
    {
        copy(
            self::FIXTURE . '/package.json',
            $this->templateDir() . '/package.json'
        );

        $tester = $this->runSetup();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            'Lockdatei fehlt: ' . $this->templateDir()
            . '/package-lock.json',
            $tester->getDisplay()
        );
        self::assertDirectoryDoesNotExist($this->root . '/.venv');
        self::assertFileDoesNotExist($this->log);
    }

    public function testRunsNpmCiInTemplateRootBetweenSteps(): void
    {
        $this->copyManifestAndLock();
        $cache = $this->base . '/npm-cache';

        $tester = $this->runSetup(['--npm-cache-dir' => $cache]);

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertDirectoryExists($this->root . '/.venv');
        self::assertSame(
            [
                $this->root . '|ci --loglevel=error --cache '
                    . $cache,
                $this->templateDir() . '|ci --loglevel=error --cache '
                    . $cache,
                $this->root . '|--prefix ' . $this->root
                    . ' run qa:a11y:ensure-browser',
            ],
            $this->logLines()
        );
    }

    public function testFailingNpmCiFailsSetup(): void
    {
        $this->copyManifestAndLock();
        touch($this->failMarker);
        // Aktuelles node_modules der Paketwurzel: nur npm ci der
        // Vorlage läuft und scheitert.
        mkdir($this->root . '/node_modules');

        $tester = $this->runSetup();

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame(
            [
                $this->templateDir() . '|ci --loglevel=error',
            ],
            $this->logLines()
        );
    }

    public function testWithoutPackageJsonSkipsNpmCi(): void
    {
        $tester = $this->runSetup();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertSame(
            [
                $this->root . '|ci --loglevel=error',
                $this->root . '|--prefix ' . $this->root
                    . ' run qa:a11y:ensure-browser',
            ],
            $this->logLines()
        );
    }

    /**
     * Eine Wurzel wie im CLI-Repo (Paket = Projekt): setup schreibt
     * public/index.php und .htaccess wie ProjectPublicFiles des Repos.
     */
    public function testSingleRootWritesProjectPublicFiles(): void
    {
        $tester = $this->runSetup();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        $single = new ProjectPublicFiles($this->root, $this->root);
        $repo = new ProjectPublicFiles(
            dirname(__DIR__, 3),
            $this->base . '/unbenutzt'
        );
        self::assertSame($repo->contents(), $single->contents());
        foreach ($repo->contents() as $name => $content) {
            self::assertStringEqualsFile(
                $this->root . '/public/' . $name,
                $content
            );
        }
    }

    /** @param array<string, string> $options */
    private function runSetup(array $options = []): CommandTester
    {
        self::assertFileDoesNotExist($this->root . '/requirements.txt');
        $tester = new CommandTester(
            new SetupCommand(new CliContext($this->root))
        );
        $tester->execute(
            [
                'pipeline' => 'dev',
                '--overrides' => json_encode(
                    ['TEMPLATE_PATH' => self::TEMPLATE]
                ),
            ] + $options,
            ['interactive' => false]
        );
        return $tester;
    }

    private function installNpmStub(): void
    {
        $bin = $this->base . '/bin';
        mkdir($bin, 0775, true);
        $script = "#!/bin/sh\n"
            . 'printf \'%s|%s\n\' "$(pwd -P)" "$*" >> '
            . escapeshellarg($this->log) . "\n"
            . "for arg in \"\$@\"; do\n"
            . '  if [ "$arg" = ci ] && [ -e '
            . escapeshellarg($this->failMarker) . " ]; then\n"
            . "    exit 1\n"
            . "  fi\n"
            . "done\n"
            . "exit 0\n";
        file_put_contents($bin . '/npm', $script);
        chmod($bin . '/npm', 0755);

        $this->path = getenv('PATH');
        $path = $bin . ':' . ($this->path === false ? '' : $this->path);
        putenv('PATH=' . $path);
        if (array_key_exists('PATH', $_ENV)) {
            $_ENV['PATH'] = $path;
        }

        $probe = new Process(['sh', '-c', 'command -v npm']);
        $probe->run();
        self::assertSame($bin . '/npm', trim($probe->getOutput()));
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
        return file(
            $this->log,
            FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES
        ) ?: [];
    }

    private function copyManifestAndLock(): void
    {
        foreach (['package.json', 'package-lock.json'] as $file) {
            copy(
                self::FIXTURE . '/' . $file,
                $this->templateDir() . '/' . $file
            );
        }
    }

    private function templateDir(): string
    {
        return $this->root . '/' . self::TEMPLATE;
    }
}
