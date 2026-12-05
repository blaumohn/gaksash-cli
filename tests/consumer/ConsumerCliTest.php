<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

/** Gerüst beim Verbraucher: vendor/bin/cli des installierten Pakets. */
final class ConsumerCliTest extends ConsumerTestCase
{
    private const TEMPLATE_ROOT = [
        'template',
        'dev',
        'root',
        '--',
        'x',
    ];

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

    public function testPackagesHaveVersionsOfRepoVendor(): void
    {
        $this->createConsumer($this->repoComposerData(), false);
        $this->install();
        $expected = $this->versions($this->repoRoot());

        $actual = $this->versions($this->consumer);

        unset($actual[self::PACKAGE]);
        self::assertArrayHasKey(self::LIBRARY, $actual);
        self::assertSame(
            array_intersect_key($expected, $actual),
            $actual
        );
    }

    public function testMissingPackageFailsInstall(): void
    {
        $missing = 'opis/json-schema';
        $this->createConsumer(
            $this->repoComposerData(),
            false,
            $this->packagesWithout($missing)
        );

        $install = $this->composer(['install', '--no-progress']);

        self::assertNotSame(0, $install->getExitCode());
        self::assertStringContainsString(
            $missing,
            $this->outputOf($install)
        );
        self::assertDirectoryDoesNotExist($this->installedPackage());
    }

    /**
     * Die Bibliothek kommt aus dem vendor des Repos, und zwar nur über
     * das path-Repository. Die Gerüst-Kopie verlangt dieselbe Quelle
     * und Version, wie nach scripts/set-config-spec-repo.py.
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
        $this->createConsumer(
            $data,
            true,
            $this->packagesWithout(self::LIBRARY)
        );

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

    /** @return list<array<string, mixed>> Pakete im vendor des Repos */
    private function packagesWithout(string $name): array
    {
        $all = $this->installedPackages($this->repoRoot());
        $packages = array_values(array_filter(
            $all,
            fn (array $package): bool => $package['name'] !== $name
        ));
        self::assertCount(count($all) - 1, $packages);
        return $packages;
    }

    /** @return array<string, string> Paketname => Version, sortiert */
    private function versions(string $project): array
    {
        $versions = array_column(
            $this->installedPackages($project),
            'version',
            'name'
        );
        ksort($versions);
        return $versions;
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
        foreach (['de', 'en'] as $lang) {
            self::assertFileExists("{$html}/start/{$lang}/index.html");
            self::assertFileExists("{$html}/privat-demo.{$lang}.html");
            self::assertFileExists(
                "{$html}/notizen/{$lang}/erste.html"
            );
        }
        self::assertFileExists(
            $this->consumer . '/public/notizen-media/punkt.svg'
        );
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
}
