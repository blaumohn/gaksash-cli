<?php

declare(strict_types=1);

use App\Cli\Application;
use App\Cli\CliContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * cli start reicht --port nur weiter, wenn er gesetzt ist. Ein
 * aufzeichnendes .venv/bin/python ersetzt den Dev-Server, damit kein
 * Port gebunden wird.
 */
final class StartCommandPortTest extends TestCase
{
    private const CONFIG_DIR = 'src/resources/pipeline-config';
    private const PIPELINE_DIR = 'pipeline-config';
    private const SCRIPT = 'src/cli/py/dev/dev.py';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/start-command-'
            . bin2hex(random_bytes(6));
        $fs = new Filesystem();
        foreach ([self::CONFIG_DIR, self::PIPELINE_DIR] as $dir) {
            $fs->mirror(
                dirname(__DIR__, 2) . '/' . $dir,
                $this->root . '/' . $dir
            );
        }
        $python = $this->root . '/.venv/bin/python';
        $fs->dumpFile(
            $python,
            "#!/bin/sh\n"
                . 'printf \'%s\n\' "$@" > "$(dirname "$0")/../args.txt"'
                . "\n"
        );
        chmod($python, 0755);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testStartWithoutPortPassesNoPortArgument(): void
    {
        self::assertSame(
            [],
            $this->scriptArgs(['pipeline' => 'dev'])
        );
    }

    public function testStartPassesPortToDevServer(): void
    {
        self::assertSame(
            ['--port', '18123'],
            $this->scriptArgs(
                ['pipeline' => 'dev', '--port' => '18123']
            )
        );
    }

    /**
     * @param array<string, string> $input
     * @return list<string> Argumente nach dem Skriptpfad
     */
    private function scriptArgs(array $input): array
    {
        $app = new Application(new CliContext($this->root));
        $tester = new CommandTester($app->find('start'));
        $tester->execute($input);
        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );

        $file = $this->root . '/.venv/args.txt';
        self::assertFileExists($file);
        $text = rtrim((string) file_get_contents($file), "\n");
        $lines = explode("\n", $text);
        self::assertSame(
            $this->root . '/' . self::SCRIPT,
            array_shift($lines)
        );
        return $lines;
    }
}
