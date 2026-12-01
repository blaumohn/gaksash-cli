<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Cli\Setup\TemplateNodeDependencies;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Node-Abhängigkeiten einer Vorlage: Befehl und echte Installation
 * mit npm ci aus der Lockdatei der Fixture-Vorlage.
 */
final class TemplateNodeDependenciesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/template-node';
    private const PACKAGE = 'pruef-lokal-paket';

    private string $base;
    private string $appRoot;
    private string $templateRoot;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/template-node-'
            . bin2hex(random_bytes(6));
        $this->appRoot = $this->base . '/app';
        $this->templateRoot = $this->appRoot . '/vorlagen/pruef';
        (new Filesystem())->mkdir($this->templateRoot);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->base);
    }

    public function testInstallsLocalDependencyWithNpmCi(): void
    {
        (new Filesystem())->mirror(self::FIXTURE, $this->templateRoot);
        $dependencies = new TemplateNodeDependencies(
            $this->templateRoot
        );

        $command = $dependencies->command($this->base . '/npm-cache');
        self::assertNotNull($command);
        $process = new Process(
            $command,
            $dependencies->workingDir(),
            [
                'npm_config_audit' => 'false',
                'npm_config_fund' => 'false',
                'npm_config_update_notifier' => 'false',
                'npm_config_offline' => 'true',
            ]
        );
        $process->setTimeout(120);
        $process->run();

        self::assertTrue(
            $process->isSuccessful(),
            $process->getOutput() . $process->getErrorOutput()
        );
        self::assertFileExists(
            $this->templateRoot . '/node_modules/' . self::PACKAGE
            . '/package.json'
        );
        self::assertDirectoryDoesNotExist(
            $this->appRoot . '/node_modules'
        );
    }

    public function testWorkingDirIsTemplateRoot(): void
    {
        $dependencies = new TemplateNodeDependencies(
            $this->templateRoot
        );

        self::assertSame(
            $this->templateRoot,
            $dependencies->workingDir()
        );
    }

    public function testCommandIsNullWithoutPackageJson(): void
    {
        $dependencies = new TemplateNodeDependencies(
            $this->templateRoot
        );

        self::assertNull($dependencies->command(null));
    }

    public function testCommandFailsWithoutLockFile(): void
    {
        copy(
            self::FIXTURE . '/package.json',
            $this->templateRoot . '/package.json'
        );
        $dependencies = new TemplateNodeDependencies(
            $this->templateRoot
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Lockdatei fehlt: ' . $this->templateRoot
            . '/package-lock.json'
        );

        $dependencies->command(null);
    }

    public function testCommandUsesNpmCiFromLockFile(): void
    {
        $this->copyManifestAndLock();
        $dependencies = new TemplateNodeDependencies(
            $this->templateRoot
        );

        self::assertSame(
            ['npm', 'ci', '--loglevel=error'],
            $dependencies->command(null)
        );
    }

    public function testCommandPassesCacheDir(): void
    {
        $this->copyManifestAndLock();
        $dependencies = new TemplateNodeDependencies(
            $this->templateRoot
        );

        self::assertSame(
            ['npm', 'ci', '--loglevel=error', '--cache', '/tmp/c'],
            $dependencies->command('/tmp/c')
        );
    }

    private function copyManifestAndLock(): void
    {
        foreach (['package.json', 'package-lock.json'] as $file) {
            copy(
                self::FIXTURE . '/' . $file,
                $this->templateRoot . '/' . $file
            );
        }
    }
}
