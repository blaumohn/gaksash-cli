<?php

declare(strict_types=1);

namespace App\Tests;

use App\Cli\CliContext;
use App\Cli\Command\DeployCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * cli deploy: unbekannte Pipeline und dev enden vor dem Start von
 * bin/cd; sonst läuft bin/cd des Pakets in der Projektwurzel mit
 * PIPELINE und liefert seinen Exit-Code.
 */
final class DeployCommandTest extends TestCase
{
    private string $package = '';
    private string $project = '';

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/deploy-command-'
            . bin2hex(random_bytes(6));
        $this->package = $base . '/paket';
        $this->project = $base . '/projekt';
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->project . '/pipeline-config');
        $dir = $this->project . '/pipeline-config/';
        foreach (['dev', 'preview', 'prod'] as $pipeline) {
            $filesystem->touch($dir . $pipeline . '.yaml');
        }
        $this->writeScript('exit 0');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(dirname($this->package));
    }

    public function testUnknownPipelineStartsNothing(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['pipeline' => 'gibtsnicht']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            'Unbekannte Pipeline gibtsnicht',
            $tester->getDisplay()
        );
        self::assertFileDoesNotExist($this->marker());
    }

    public function testPipelineNameIsOnlyFileName(): void
    {
        (new Filesystem())->touch($this->project . '/aussen.yaml');
        $tester = $this->tester();

        $exitCode = $tester->execute(['pipeline' => '../aussen']);

        self::assertSame(1, $exitCode);
        self::assertFileDoesNotExist($this->marker());
    }

    public function testDevIsNoDeployTarget(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['pipeline' => 'dev']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            'Pipeline dev ist kein Deploy-Ziel',
            $tester->getDisplay()
        );
        self::assertFileDoesNotExist($this->marker());
    }

    public function testKnownPipelineStartsScriptInProjectRoot(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['pipeline' => 'preview']);

        self::assertSame(0, $exitCode);
        $lines = file($this->marker(), FILE_IGNORE_NEW_LINES);
        self::assertSame(
            [
                'PIPELINE=preview',
                'PWD=' . realpath($this->project),
                'ARGS=0',
            ],
            $lines
        );
    }

    public function testExitCodeIsExitCodeOfScript(): void
    {
        $this->writeScript('exit 7');
        $tester = $this->tester();

        $exitCode = $tester->execute(['pipeline' => 'prod']);

        self::assertSame(7, $exitCode);
    }

    public function testMissingScriptIsReported(): void
    {
        unlink($this->package . '/bin/cd');
        $tester = $this->tester();

        $exitCode = $tester->execute(['pipeline' => 'prod']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            'Paket-Datei fehlt: ' . $this->package . '/bin/cd',
            $tester->getDisplay()
        );
    }

    private function marker(): string
    {
        return dirname($this->package) . '/gestartet';
    }

    /** bin/cd-Ersatz: hinterlässt eine Marke, dann $tail. */
    private function writeScript(string $tail): void
    {
        $script = "{\n"
            . "  echo \"PIPELINE=\$PIPELINE\"\n"
            . "  echo \"PWD=\$(pwd -P)\"\n"
            . "  echo \"ARGS=\$#\"\n"
            . "} > '" . $this->marker() . "'\n"
            . $tail . "\n";
        $file = $this->package . '/bin/cd';
        (new Filesystem())->dumpFile($file, $script);
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new DeployCommand(
            new CliContext($this->package, $this->project)
        ));
    }
}
