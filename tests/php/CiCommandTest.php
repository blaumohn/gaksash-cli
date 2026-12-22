<?php

declare(strict_types=1);

namespace App\Tests;

use App\Cli\CliContext;
use App\Cli\Command\CiCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * cli ci: unbekannte Pipeline endet vor dem Start von Python und
 * Docker.
 */
final class CiCommandTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ci-command-'
            . bin2hex(random_bytes(6));
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->root . '/pipeline-config');
        $filesystem->touch($this->root . '/pipeline-config/dev.yaml');
        // Python-Ersatz: hinterlässt eine Marke, wenn er startet.
        $python = $this->root . '/.venv/bin/python';
        $marker = $this->root . '/gestartet';
        $filesystem->dumpFile(
            $python,
            "#!/bin/sh\ntouch '" . $marker . "'\nexit 0\n"
        );
        chmod($python, 0755);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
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
        self::assertFileDoesNotExist($this->root . '/gestartet');
    }

    public function testPipelineNameIsOnlyAFileName(): void
    {
        (new Filesystem())->touch($this->root . '/aussen.yaml');
        $tester = $this->tester();

        $exitCode = $tester->execute(['pipeline' => '../aussen']);

        self::assertSame(1, $exitCode);
        self::assertFileDoesNotExist($this->root . '/gestartet');
    }

    public function testKnownPipelineStartsPython(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['pipeline' => 'dev']);

        self::assertSame(0, $exitCode);
        self::assertFileExists($this->root . '/gestartet');
    }

    private function tester(): CommandTester
    {
        return new CommandTester(
            new CiCommand(new CliContext($this->root))
        );
    }
}
