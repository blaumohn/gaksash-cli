<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Deploy-Bündel aus einem Projekt mit der Laufzeit unter require und der
 * CLI unter require-dev: prepare_deploy des installierten Pakets legt es
 * unter var/deploy an. Es antwortet wie das Projekt, sein vendor enthält
 * nur, was die Laufzeit braucht.
 */
final class ConsumerDeployBundleTest extends ConsumerServerTestCase
{
    private const DEPLOY_DIR = 'var/deploy';
    private const BOOTSTRAP = '/src/Http/bootstrap.php';
    private const PREPARE =
        'set -euo pipefail; . "$1/scripts/pipeline_lib.sh"; '
        . 'prepare_deploy "$2"';

    /** @param array<string, bool> $linkOption */
    #[DataProvider('linkOptions')]
    public function testBundleHasOnlyRuntime(array $linkOption): void
    {
        $this->createBundleConsumer($linkOption);
        $this->install();
        $runtime = '/vendor/' . self::RUNTIME;
        self::assertTrue(is_link($this->consumer . $runtime));
        $this->runSetup();
        $this->build();
        $this->token = $this->addToken();
        $before = $this->tree($this->consumer . '/vendor');

        $bundle = $this->prepareBundle();

        self::assertSame(
            $before,
            $this->tree($this->consumer . '/vendor')
        );
        self::assertSame(
            [],
            glob($this->consumer . '/.vendor-buendel-*')
        );
        self::assertFalse(is_link($bundle . $runtime));
        self::assertFileEquals(
            $this->runtimeSource() . self::BOOTSTRAP,
            $bundle . $runtime . self::BOOTSTRAP
        );
        $this->assertNoTools($bundle);

        $this->served = $bundle;
        $this->copyTokens($bundle);
        $this->assertPages();

        $this->assertPagesWithVendorSlot($bundle);
    }

    /**
     * Verlinkt, weil das Projekt es ausdrücklich verlangt (hat bei
     * Composer Vorrang vor der Umgebung) oder als Vorgabe von Composer.
     *
     * @return array<string, array{array<string, bool>}>
     */
    public static function linkOptions(): array
    {
        return [
            'symlink: true' => [['symlink' => true]],
            'Vorgabe' => [[]],
        ];
    }

    /**
     * Laufzeit als verlinktes path-Paket unter require, CLI und ihre
     * Bibliothek unter require-dev.
     *
     * @param array<string, bool> $linkOption
     */
    private function createBundleConsumer(array $linkOption): void
    {
        $version = $this->runtimeVersion();
        (new Filesystem())->mirror(
            $this->repoRoot() . '/vendor/' . self::RUNTIME . '/src',
            $this->runtimeSource() . '/src'
        );
        (new Filesystem())->copy(
            $this->repoRoot() . '/vendor/' . self::RUNTIME
                . '/composer.json',
            $this->runtimeSource() . '/composer.json'
        );
        $this->createConsumer(
            $this->repoComposerData(),
            false,
            $this->packagesWithout(self::RUNTIME)
        );
        $file = $this->consumer . '/composer.json';
        $data = $this->readJson($file);
        array_unshift($data['repositories'], [
            'type' => 'path',
            'url' => '../laufzeit',
            'options' => $linkOption + [
                'versions' => [self::RUNTIME => $version],
            ],
        ]);
        $runtime = [self::RUNTIME => $data['require'][self::RUNTIME]];
        $data['require-dev'] = array_diff_key(
            $data['require'],
            $runtime
        );
        $data['require'] = $runtime;
        $this->writeJson($file, $data);
    }

    private function runtimeSource(): string
    {
        return $this->base . '/laufzeit';
    }

    private function runtimeVersion(): string
    {
        return array_column(
            $this->installedPackages($this->repoRoot()),
            'version',
            'name'
        )[self::RUNTIME];
    }

    /** Bündeln und Prüfen mit den Skripten des installierten Pakets. */
    private function prepareBundle(): string
    {
        $prepare = $this->runProcess(
            [
                'bash',
                '-c',
                self::PREPARE,
                '_',
                $this->installedPackage(),
                self::DEPLOY_DIR,
            ],
            $this->consumer,
            $this->offlineEnv()
        );
        self::assertSame(
            0,
            $prepare->getExitCode(),
            $this->outputOf($prepare)
        );
        return $this->consumer . '/' . self::DEPLOY_DIR;
    }

    private function assertNoTools(string $bundle): void
    {
        $packages = array_column(
            $this->installedPackages($bundle),
            'name'
        );
        self::assertContains(self::RUNTIME, $packages);
        foreach ([self::PACKAGE, 'symfony/console'] as $name) {
            self::assertFileExists($this->consumer . "/vendor/{$name}");
            self::assertFileDoesNotExist($bundle . "/vendor/{$name}");
            self::assertNotContains($name, $packages);
        }
        $tools = array_filter(
            array_keys($this->tree($bundle)),
            fn (string $path): bool => str_ends_with($path, '.py')
                || basename($path) === 'node_modules'
        );
        self::assertSame([], $tools);
    }

    /**
     * Wie auf dem Host: App-Slot und Vendor-Slot als Geschwister, ohne
     * das Projekt darüber.
     */
    private function assertPagesWithVendorSlot(string $bundle): void
    {
        $slot = $this->base . '/host/app-a';
        $fs = new Filesystem();
        $fs->mkdir(dirname($slot));
        $fs->rename($bundle, $slot);
        $fs->rename(
            $slot . '/vendor',
            dirname($slot) . '/' . self::VENDOR_SLOT
        );
        $index = (string) file_get_contents($slot . '/public/index.php');

        $this->served = $slot;
        $this->assertPages($this->injectVendorDir($index));
    }

    /** Auf dem Host liegt der Token-Stand schon dort. */
    private function copyTokens(string $bundle): void
    {
        $tokens = '/var/state/tokens';
        (new Filesystem())->mirror(
            $this->consumer . $tokens,
            $bundle . $tokens
        );
    }

    /**
     * Relativer Pfad => Linkziel, Prüfsumme oder leer bei Ordnern.
     * Folgt keinem Symlink.
     *
     * @return array<string, string>
     */
    private function tree(string $root): array
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $root,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $tree = [];
        foreach ($items as $path => $item) {
            $tree[substr($path, strlen($root) + 1)] = match (true) {
                $item->isLink() => '-> ' . $item->getLinkTarget(),
                $item->isDir() => '',
                default => (string) md5_file($path),
            };
        }
        ksort($tree);
        return $tree;
    }
}
