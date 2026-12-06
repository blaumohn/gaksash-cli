<?php

declare(strict_types=1);

use App\Cli\Application;
use App\Cli\CliContext;
use App\Cli\RuntimePackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Paketwurzel der Laufzeit aus Composer, der Pfadbefehl und der frühe
 * Abbruch von bin/cli ohne Laufzeit-Paket.
 */
final class RuntimePackageTest extends TestCase
{
    private ?string $base = null;

    protected function tearDown(): void
    {
        if ($this->base !== null) {
            (new Filesystem())->remove($this->base);
        }
    }

    public function testRootIsRuntimePackageInRepoVendor(): void
    {
        $expected = realpath(
            self::repoRoot() . '/vendor/blaumohn/gaksash-runtime'
        );

        self::assertNotFalse($expected);
        self::assertSame($expected, RuntimePackage::root());
        self::assertFileExists(
            RuntimePackage::root() . '/src/Http/bootstrap.php'
        );
    }

    public function testCheckedRootNormalizesPath(): void
    {
        $vendor = self::repoRoot() . '/vendor';
        self::assertSame(
            RuntimePackage::root(),
            RuntimePackage::checkedRoot(
                $vendor . '/composer/../blaumohn/gaksash-runtime'
            )
        );
    }

    public function testCheckedRootRejectsPackageNotInstalled(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('blaumohn/gaksash-runtime');
        RuntimePackage::checkedRoot(null);
    }

    public function testCheckedRootRejectsMissingDirectory(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('blaumohn/gaksash-runtime');
        RuntimePackage::checkedRoot($this->base() . '/fehlt');
    }

    public function testCheckedRootRejectsMissingBootstrap(): void
    {
        $dir = $this->base() . '/ohne-bootstrap';
        mkdir($dir . '/src/Http', 0775, true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('src/Http/bootstrap.php');
        RuntimePackage::checkedRoot($dir);
    }

    public function testPathCommandPrintsRuntimeRoot(): void
    {
        $command = (new Application(new CliContext(self::repoRoot())))
            ->find('runtime');
        $tester = new CommandTester($command);

        $status = $tester->execute(['action' => 'path']);

        self::assertSame(0, $status);
        self::assertSame(
            RuntimePackage::root() . "\n",
            $tester->getDisplay()
        );
    }

    public function testPathCommandRejectsUnknownAction(): void
    {
        $command = (new Application(new CliContext(self::repoRoot())))
            ->find('runtime');
        $tester = new CommandTester($command);

        $status = $tester->execute(['action' => 'wurzel']);

        self::assertNotSame(0, $status);
    }

    public function testBinCliPrintsRuntimeRoot(): void
    {
        $process = new Process(
            [
                PHP_BINARY,
                self::repoRoot() . '/bin/cli',
                'runtime',
                'path',
            ],
            null,
            ['APP_PROJECT_ROOT' => false]
        );
        $process->run();

        self::assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput()
        );
        self::assertSame(
            RuntimePackage::root() . "\n",
            $process->getOutput()
        );
    }

    /** @return array<string, array{?string}> */
    public static function missingRuntime(): array
    {
        return [
            'nicht in installed.php' => [null],
            'Ordner fehlt' => ['/blaumohn/gaksash-runtime'],
        ];
    }

    /**
     * bin/cli in einer Paketwurzel, deren Composer-Daten die Laufzeit
     * nicht nennen oder auf einen fehlenden Ordner zeigen.
     */
    #[DataProvider('missingRuntime')]
    public function testBinCliStopsWithoutRuntimePackage(
        ?string $installPath
    ): void {
        $package = $this->packageWithoutRuntime($installPath);
        $process = new Process(
            [PHP_BINARY, $package . '/bin/cli', 'list'],
            null,
            ['APP_PROJECT_ROOT' => false]
        );
        $process->run();

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString(
            'blaumohn/gaksash-runtime',
            $process->getErrorOutput()
        );
        self::assertSame('', $process->getOutput());
    }

    /**
     * Kopie von bin/cli mit eigenem vendor: InstalledVersions von
     * Composer, App\Cli aus dem Repo, installed.php ohne Laufzeit oder
     * mit fehlendem Ordner. Weitere Klassen lädt dieses vendor nicht.
     */
    private function packageWithoutRuntime(?string $installPath): string
    {
        $package = $this->base() . '/paket';
        $fs = new Filesystem();
        $fs->copy(self::repoRoot() . '/bin/cli', $package . '/bin/cli');
        $fs->copy(
            self::repoRoot() . '/vendor/composer/InstalledVersions.php',
            $package . '/vendor/composer/InstalledVersions.php'
        );
        $cli = var_export(self::repoRoot() . '/src/cli/php/', true);
        $fs->dumpFile(
            $package . '/vendor/autoload.php',
            "<?php\n"
                . "require __DIR__"
                . " . '/composer/InstalledVersions.php';\n"
                . "spl_autoload_register(static function (\$class) {\n"
                . "    \$prefix = 'App\\\\Cli\\\\';\n"
                . "    if (str_starts_with(\$class, \$prefix)) {\n"
                . "        require {$cli} . str_replace('\\\\', '/',"
                . " substr(\$class, strlen(\$prefix))) . '.php';\n"
                . "    }\n"
                . "});\n"
        );
        $versions = [];
        if ($installPath !== null) {
            $versions['blaumohn/gaksash-runtime'] = [
                'install_path' => $package . '/vendor' . $installPath,
            ];
        }
        $installed = [
            'root' => [
                'name' => 'local/shared-hosting-site-toolkit',
                'install_path' => $package,
            ],
            'versions' => $versions,
        ];
        $fs->dumpFile(
            $package . '/vendor/composer/installed.php',
            "<?php\nreturn " . var_export($installed, true) . ";\n"
        );
        return $package;
    }

    private function base(): string
    {
        if ($this->base === null) {
            $this->base = sys_get_temp_dir() . '/runtime-package-'
                . bin2hex(random_bytes(6));
            mkdir($this->base, 0775, true);
        }
        return $this->base;
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
