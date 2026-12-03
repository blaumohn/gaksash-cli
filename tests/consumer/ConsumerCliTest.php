<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Gerüst beim Verbraucher: Ein Projekt in einem Temp-Ordner installiert
 * eine Kopie dieses Repos mit Composer über ein path-Repository und
 * startet vendor/bin/cli. Braucht Netz oder einen gefüllten
 * Composer-Cache, deshalb nur über composer test:consumer.
 */
final class ConsumerCliTest extends TestCase
{
    private const PACKAGE = 'local/shared-hosting-site-toolkit';
    private const LIBRARY = 'pipeline-config-spec/lib';
    /** Vorlagenpfad relativ zur Projektwurzel, kein Standardwert. */
    private const TEMPLATE_PATH = 'vorlagen/eigene';
    private const TEMPLATE_ROOT = [
        'template',
        'dev',
        'root',
        '--',
        'x',
    ];

    private string $base;
    private string $package;
    private string $consumer;
    private string $foreign;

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

    #[DataProvider('installModes')]
    public function testConsumerRunsCliOfInstalledPackage(
        bool $symlink
    ): void {
        $this->createConsumer($this->repoComposerData(), $symlink);
        $this->install();
        $installed = $this->installedPackage();
        self::assertSame($symlink, is_link($installed));
        self::assertSame(
            $symlink,
            realpath($installed) === $this->package
        );
        self::assertDirectoryDoesNotExist($installed . '/vendor');

        $this->assertBuildKeepsPackage($installed);
        $this->assertHelp();
        $this->assertTemplateRoot($installed);
        $this->assertOtherProjectRoot();
        $this->assertMissingProjectRoot();
    }

    /** @return array<string, array{bool}> */
    public static function installModes(): array
    {
        return ['verlinkt' => [true], 'kopiert' => [false]];
    }

    /**
     * Die Bibliothek kommt aus dem vendor des Repos. Die Gerüst-Kopie
     * verlangt dieselbe Quelle und Version, wie nach
     * scripts/set-config-spec-repo.py.
     */
    public function testRelativePathRepositoryUsesRepoRoot(): void
    {
        $data = $this->repoComposerData();
        $relative = 'vendor/' . self::LIBRARY;
        $data['repositories'] = [
            ['type' => 'path', 'url' => $relative],
        ];
        $data['require'][self::LIBRARY] = '@dev';
        $this->writeJson($this->package . '/composer.json', $data);
        $this->createConsumer($data, true);

        $this->install();

        $show = $this->composer([
            'show',
            '--format=json',
            self::LIBRARY,
        ]);
        self::assertSame(
            0,
            $show->getExitCode(),
            $this->outputOf($show)
        );
        $library = json_decode(
            $show->getOutput(),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        self::assertSame('path', $library['dist']['type']);
        self::assertSame(
            $this->repoRoot() . '/' . $relative,
            $library['dist']['url']
        );
    }

    #[DataProvider('unchangedRepositories')]
    public function testOtherRepositoriesStayUnchanged(
        mixed $repository
    ): void {
        self::assertSame(
            $repository,
            $this->resolveRepository($repository)
        );
    }

    /** @return array<string, array{mixed}> */
    public static function unchangedRepositories(): array
    {
        return [
            'absolut' => [['type' => 'path', 'url' => '/a/b']],
            'Heimordner' => [['type' => 'path', 'url' => '~/b']],
            'Variable' => [['type' => 'path', 'url' => '$HOME/b']],
            'vcs' => [['type' => 'vcs', 'url' => '../b']],
            'abgeschaltet' => [['packagist.org' => false]],
        ];
    }

    private function assertBuildKeepsPackage(string $installed): void
    {
        $before = $this->snapshot($installed);

        $build = $this->vendorCli(['build', 'dev']);

        self::assertSame(
            0,
            $build->getExitCode(),
            $this->outputOf($build)
        );
        $configFile = $this->consumer . '/var/config/config.json';
        self::assertFileExists($configFile);
        $config = json_decode(
            (string) file_get_contents($configFile),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        self::assertSame(
            self::TEMPLATE_PATH,
            $config['values']['TEMPLATE_PATH']
        );
        $html = $this->consumer . '/var/cache/html';
        foreach (['de', 'es'] as $lang) {
            self::assertFileExists("{$html}/home/{$lang}/index.html");
            self::assertFileExists(
                "{$html}/cv-private-demo.{$lang}.html"
            );
        }
        self::assertSame($before, $this->snapshot($installed));
        self::assertSame([], $this->filesIn($this->foreign));
    }

    private function assertHelp(): void
    {
        $help = $this->vendorCli(['--help']);

        self::assertSame(
            0,
            $help->getExitCode(),
            $this->outputOf($help)
        );
    }

    private function assertTemplateRoot(string $installed): void
    {
        $expected = $this->consumer . "/x\n";
        $proxy = $this->vendorCli(self::TEMPLATE_ROOT);
        self::assertSame(
            $expected,
            $proxy->getOutput(),
            $this->outputOf($proxy)
        );
        self::assertSame(0, $proxy->getExitCode());

        $direct = $this->runProcess(
            [
                PHP_BINARY,
                $installed . '/bin/cli',
                ...self::TEMPLATE_ROOT,
            ],
            $this->foreign,
            ['APP_PROJECT_ROOT' => $this->consumer]
        );
        self::assertSame(
            $expected,
            $direct->getOutput(),
            $this->outputOf($direct)
        );
        self::assertSame(0, $direct->getExitCode());
    }

    private function assertOtherProjectRoot(): void
    {
        $other = $this->base . '/anderer';

        $process = $this->vendorCli(self::TEMPLATE_ROOT, $other);

        self::assertSame(
            $other . "/x\n",
            $process->getOutput(),
            $this->outputOf($process)
        );
        self::assertSame(0, $process->getExitCode());
    }

    private function assertMissingProjectRoot(): void
    {
        $missing = $this->base . '/gibt-es-nicht';

        $process = $this->vendorCli(['--help'], $missing);

        self::assertSame(1, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertStringContainsString(
            $missing,
            $process->getErrorOutput()
        );
    }

    /**
     * Arbeitsbaum ohne ignorierte Dateien (also ohne vendor), mit nicht
     * eingecheckten Änderungen. Gelöschte Dateien nennt git weiter.
     */
    private function copyPackage(): void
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
    private function createConsumer(array $data, bool $symlink): void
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
    private function consumerRepositories(array $data): array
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
    private function resolveRepository(mixed $repository): mixed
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

    private function install(): void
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
    private function composer(array $args): Process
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
    private function vendorCli(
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
    private function runProcess(
        array $command,
        string $cwd,
        array $env = []
    ): Process {
        $env += ['APP_PROJECT_ROOT' => false];
        $process = new Process($command, $cwd, $env, null, null);
        $process->run();
        return $process;
    }

    private function outputOf(Process $process): string
    {
        return $process->getOutput() . $process->getErrorOutput();
    }

    private function installedPackage(): string
    {
        return $this->consumer . '/vendor/' . self::PACKAGE;
    }

    /** @return array<string, string> relativer Pfad => sha1 */
    private function snapshot(string $dir): array
    {
        $root = (string) realpath($dir);
        $snapshot = [];
        foreach ($this->filesIn($root) as $path) {
            $snapshot[$path] = is_dir($root . '/' . $path)
                ? 'dir'
                : (string) sha1_file($root . '/' . $path);
        }
        self::assertArrayHasKey('bin/cli', $snapshot);
        return $snapshot;
    }

    /** @return list<string> Pfade relativ zu $root, sortiert */
    private function filesIn(string $root): array
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $root,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $paths = [];
        foreach ($files as $file) {
            $paths[] = substr(
                $file->getPathname(),
                strlen($root) + 1
            );
        }
        sort($paths);
        return $paths;
    }

    /** @return array<string, mixed> */
    private function repoComposerData(): array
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
    private function writeJson(string $file, array $data): void
    {
        (new Filesystem())->dumpFile(
            $file,
            json_encode($data, JSON_THROW_ON_ERROR)
        );
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
