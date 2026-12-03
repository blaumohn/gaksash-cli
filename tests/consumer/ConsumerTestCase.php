<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Verbraucher-Projekt in einem Temp-Ordner. Composer installiert dort
 * eine Kopie dieses Repos über ein path-Repository. Braucht Netz oder
 * einen gefüllten Composer-Cache, deshalb nur über
 * composer test:consumer.
 */
abstract class ConsumerTestCase extends TestCase
{
    protected const PACKAGE = 'local/shared-hosting-site-toolkit';
    protected const LIBRARY = 'pipeline-config-spec/lib';
    /** Vorlagenpfad relativ zur Projektwurzel, kein Standardwert. */
    protected const TEMPLATE_PATH = 'vorlagen/eigene';

    protected string $base;
    protected string $package;
    protected string $consumer;
    protected string $foreign;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/verbraucher-'
            . bin2hex(random_bytes(6));
        mkdir($base);
        $this->base = (string) realpath($base);
        $this->package = $this->base . '/paket';
        $this->consumer = $this->base . '/projekt';
        $this->foreign = $this->base . '/fremd';
        mkdir($this->foreign);
        mkdir($this->base . '/anderer/x', 0775, true);

        // Vor allem anderen, damit die Meldung eindeutig bleibt.
        $modules = $this->repoRoot() . '/node_modules';
        if (!is_dir($modules)) {
            self::fail(
                "Ordner fehlt: {$modules} (node_modules installiert"
                    . ' composer setup:dev)'
            );
        }
        $this->copyPackage();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->base);
    }

    /**
     * Arbeitsbaum ohne ignorierte Dateien (also ohne vendor), mit nicht
     * eingecheckten Änderungen. Gelöschte Dateien nennt git weiter.
     */
    protected function copyPackage(): void
    {
        $git = $this->runProcess(
            [
                'git',
                'ls-files',
                '-z',
                '--cached',
                '--others',
                '--exclude-standard',
            ],
            $this->repoRoot()
        );
        self::assertSame(0, $git->getExitCode(), $this->outputOf($git));
        $files = array_filter(
            explode("\0", $git->getOutput()),
            fn (string $file): bool => $file !== ''
                && is_file($this->repoRoot() . '/' . $file)
        );
        $fs = new Filesystem();
        foreach ($files as $file) {
            $fs->copy(
                $this->repoRoot() . '/' . $file,
                $this->package . '/' . $file
            );
        }
        self::assertDirectoryDoesNotExist($this->package . '/vendor');
    }

    /**
     * Projekt mit Vorlage samt fixtures, .local/dev.yaml und
     * Node-Werkzeug. Das Ziel des Symlinks muss node_modules heißen,
     * sonst findet Node die Module nicht.
     *
     * @param array<string, mixed> $data composer.json des Repos
     */
    protected function createConsumer(array $data, bool $symlink): void
    {
        $repo = $this->repoRoot();
        $fs = new Filesystem();
        $fs->mkdir($this->consumer . '/x');
        $this->writeJson($this->consumer . '/composer.json', [
            'name' => 'local/verbraucher',
            'repositories' => [
                [
                    'type' => 'path',
                    'url' => $this->package,
                    'options' => ['symlink' => $symlink],
                ],
                ...$this->consumerRepositories($data),
            ],
            'require' => [
                self::PACKAGE => '*@dev',
                self::LIBRARY => $data['require'][self::LIBRARY],
            ],
            // Über git statt API: Ohne Anmeldung erlaubt GitHub nur
            // 60 API-Anfragen je Stunde.
            'config' => ['use-github-api' => false],
        ]);
        $fs->mirror(
            $repo . '/vorlagen/karriere',
            $this->consumer . '/' . self::TEMPLATE_PATH
        );
        $fs->symlink(
            $repo . '/node_modules',
            $this->consumer . '/node_modules'
        );
        $fs->copy(
            $repo . '/postcss.config.cjs',
            $this->consumer . '/postcss.config.cjs'
        );
        $fs->dumpFile(
            $this->consumer . '/.local/dev.yaml',
            "app:\n"
                . '  TEMPLATE_PATH: ' . self::TEMPLATE_PATH . "\n"
                . "content:\n"
                . '  CONTENT_PATH: ' . self::TEMPLATE_PATH
                . "/fixtures\n"
        );
    }

    /**
     * Repositories des Repos als Liste. Composer erlaubt auch die Form
     * mit Namen als Schlüssel, darin false zum Abschalten.
     *
     * @param array<string, mixed> $data composer.json des Repos
     *
     * @return list<mixed>
     */
    protected function consumerRepositories(array $data): array
    {
        $repositories = [];
        foreach ($data['repositories'] ?? [] as $name => $repository) {
            $repositories[] = $repository === false
                ? [$name => false]
                : $this->resolveRepository($repository);
        }
        return $repositories;
    }

    /** Relative url eines path-Repositorys gegen die Wurzel des Repos. */
    protected function resolveRepository(mixed $repository): mixed
    {
        if (($repository['type'] ?? null) !== 'path') {
            return $repository;
        }
        $url = (string) $repository['url'];
        if (preg_match('/^[~$]/', $url) === 1) {
            return $repository;
        }
        if ((new Filesystem())->isAbsolutePath($url)) {
            return $repository;
        }
        $repository['url'] = $this->repoRoot() . '/' . $url;
        return $repository;
    }

    protected function install(): void
    {
        self::assertDirectoryDoesNotExist($this->consumer . '/vendor');
        $install = $this->composer(['install', '--no-progress']);
        self::assertSame(
            0,
            $install->getExitCode(),
            "composer install beim Verbraucher:\n"
                . $this->outputOf($install)
        );
    }

    /** @param list<string> $args */
    protected function composer(array $args): Process
    {
        return $this->runProcess(
            ['composer', '--no-interaction', ...$args],
            $this->consumer
        );
    }

    /**
     * Start aus einem fremden Ordner.
     *
     * @param list<string> $args
     * @param string|false $projectRoot false entfernt APP_PROJECT_ROOT
     */
    protected function vendorCli(
        array $args,
        string|false $projectRoot = false
    ): Process {
        return $this->runProcess(
            [$this->consumer . '/vendor/bin/cli', ...$args],
            $this->foreign,
            ['APP_PROJECT_ROOT' => $projectRoot]
        );
    }

    /**
     * Umgebung des Aufrufers (auch COMPOSER_-Variablen), ohne
     * APP_PROJECT_ROOT, wenn $env nichts anderes sagt.
     *
     * @param list<string> $command
     * @param array<string, string|false> $env
     */
    protected function runProcess(
        array $command,
        string $cwd,
        array $env = []
    ): Process {
        $env += ['APP_PROJECT_ROOT' => false];
        $process = new Process($command, $cwd, $env, null, null);
        $process->run();
        return $process;
    }

    protected function outputOf(Process $process): string
    {
        return $process->getOutput() . $process->getErrorOutput();
    }

    protected function installedPackage(): string
    {
        return $this->consumer . '/vendor/' . self::PACKAGE;
    }

    /** @return array<string, mixed> */
    protected function repoComposerData(): array
    {
        return json_decode(
            (string) file_get_contents(
                $this->repoRoot() . '/composer.json'
            ),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }

    /** @param array<string, mixed> $data */
    protected function writeJson(string $file, array $data): void
    {
        (new Filesystem())->dumpFile(
            $file,
            json_encode($data, JSON_THROW_ON_ERROR)
        );
    }

    protected function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
