<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Verbraucher-Projekt in einem Temp-Ordner. Composer installiert dort
 * eine Kopie dieses Repos über ein path-Repository, alle anderen
 * Pakete aus dem vendor des Repos. Läuft ohne Netz und ohne
 * Composer-Cache, braucht aber vendor und node_modules des Repos.
 */
abstract class ConsumerTestCase extends TestCase
{
    protected const PACKAGE = 'local/shared-hosting-site-toolkit';
    protected const LIBRARY = 'pipeline-config-spec/lib';
    /** Laufzeit als eigenes Paket, wie LIBRARY aus dem Repo-vendor. */
    protected const RUNTIME = 'blaumohn/gaksash-runtime';
    /** Angaben aus installed.json, nur für die alte Quelle. */
    private const SOURCE_KEYS = [
        'source',
        'install-path',
        'installation-source',
        'notification-url',
        'time',
        'version_normalized',
    ];
    /**
     * Vorlagen- und Inhaltspfad relativ zur Projektwurzel, wie in
     * tests/instanz/dev.yaml; kein Standardwert.
     */
    protected const TEMPLATE_PATH = 'vorlage';
    protected const CONTENT_PATH = 'inhalt';
    /** Werte der Testinstanz je Pipeline (Format <pipeline>.yaml). */
    protected const INSTANCE_CONFIG = 'tests/instanz/dev.yaml';
    /** Ort der versionierten Pipeline-Datei im Projekt. */
    protected const PIPELINE_FILE = 'pipeline-config/dev.yaml';

    protected string $base;
    protected string $package;
    protected string $consumer;
    protected string $foreign;
    private string $cache;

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
        $this->cache = $this->base . '/cache';
        mkdir($this->cache);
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
     * Projekt mit der Testvorlage des Gerüsts (tests/vorlage) und den
     * Inhalten und Werten der Testinstanz (tests/instanz), die Werte als
     * pipeline-config/dev.yaml. Das Node-Werkzeug liegt nicht im Projekt,
     * sondern kommt aus dem installierten Paket (install()).
     *
     * @param array<string, mixed> $data composer.json des Repos
     * @param list<array<string, mixed>>|null $packages Pakete für den
     *     Verbraucher, sonst alle aus dem vendor des Repos
     */
    protected function createConsumer(
        array $data,
        bool $symlink,
        ?array $packages = null
    ): void {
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
                ...$this->pathRepositories($data),
                $this->vendorRepository(
                    $packages ?? $this->installedPackages($repo)
                ),
                ['packagist.org' => false],
            ],
            'require' => [
                self::PACKAGE => '*@dev',
                self::LIBRARY => $data['require'][self::LIBRARY],
                self::RUNTIME => $data['require'][self::RUNTIME],
            ],
        ]);
        $fs->mirror(
            $repo . '/tests/vorlage',
            $this->consumer . '/' . self::TEMPLATE_PATH
        );
        $fs->mirror(
            $repo . '/tests/instanz/inhalt',
            $this->consumer . '/' . self::CONTENT_PATH
        );
        $this->copyInstanceConfig($this->consumer);
    }

    /** Werte der Testinstanz als pipeline-config/dev.yaml in $project. */
    protected function copyInstanceConfig(string $project): void
    {
        (new Filesystem())->copy(
            $this->repoRoot() . '/' . self::INSTANCE_CONFIG,
            $project . '/' . self::PIPELINE_FILE
        );
    }

    /**
     * path-Repositories des Repos. Andere Arten brauchen Netz.
     *
     * @param array<string, mixed> $data composer.json des Repos
     *
     * @return list<array<string, mixed>>
     */
    private function pathRepositories(array $data): array
    {
        $repositories = [];
        foreach ($data['repositories'] ?? [] as $repository) {
            if (($repository['type'] ?? null) === 'path') {
                $repositories[] = $this->resolveRepository($repository);
            }
        }
        return $repositories;
    }

    /**
     * Repository aus den Paketen, die im vendor des Repos liegen.
     *
     * @param list<array<string, mixed>> $packages
     *
     * @return array<string, mixed>
     */
    private function vendorRepository(array $packages): array
    {
        return [
            'type' => 'package',
            'package' => array_map(
                $this->vendorPackage(...),
                $packages
            ),
        ];
    }

    /**
     * Kopie aus dem vendor des Repos. Ein Metapaket hat keinen Ordner.
     *
     * @param array<string, mixed> $package
     *
     * @return array<string, mixed>
     */
    private function vendorPackage(array $package): array
    {
        $path = $package['install-path'] ?? null;
        $package = array_diff_key(
            $package,
            array_flip(self::SOURCE_KEYS)
        );
        unset($package['dist']);
        if ($path === null) {
            return $package;
        }
        $dir = $this->repoRoot() . '/vendor/composer/' . $path;
        self::assertDirectoryExists($dir, $package['name']);
        $package['dist'] = ['type' => 'path', 'url' => realpath($dir)];
        $package['transport-options'] = ['symlink' => false];
        return $package;
    }

    /** @return list<array<string, mixed>> Pakete aus installed.json */
    protected function installedPackages(string $project): array
    {
        $file = $project . '/vendor/composer/installed.json';
        return $this->readJson($file)['packages'];
    }

    /** @return list<array<string, mixed>> Pakete im vendor des Repos */
    protected function packagesWithout(string $name): array
    {
        $all = $this->installedPackages($this->repoRoot());
        $packages = array_values(array_filter(
            $all,
            fn (array $package): bool => $package['name'] !== $name
        ));
        self::assertCount(count($all) - 1, $packages);
        return $packages;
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
        $this->linkPackageNodeModules();
    }

    /**
     * node_modules des Repos in der Paketwurzel des installierten
     * Pakets, ohne Netz statt npm ci. Das Ziel des Symlinks muss
     * node_modules heißen, sonst findet Node die Module nicht.
     */
    private function linkPackageNodeModules(): void
    {
        $link = $this->installedPackage() . '/node_modules';
        if (!file_exists($link)) {
            (new Filesystem())->symlink(
                $this->repoRoot() . '/node_modules',
                $link
            );
        }
    }

    /**
     * Ohne Netz und mit leerem Cache, gleich was der Aufrufer setzt.
     *
     * @param list<string> $args
     */
    protected function composer(array $args): Process
    {
        return $this->runProcess(
            ['composer', '--no-interaction', ...$args],
            $this->consumer,
            $this->offlineEnv()
        );
    }

    /** @return array<string, string> Composer ohne Netz und Cache */
    protected function offlineEnv(): array
    {
        return [
            'COMPOSER_DISABLE_NETWORK' => '1',
            'COMPOSER_CACHE_DIR' => $this->cache,
        ];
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
     * Umgebung des Aufrufers ohne APP_PROJECT_ROOT, wenn $env nichts
     * anderes sagt.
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
        return $this->readJson($this->repoRoot() . '/composer.json');
    }

    /** @return array<string, mixed> */
    protected function readJson(string $file): array
    {
        return json_decode(
            (string) file_get_contents($file),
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
