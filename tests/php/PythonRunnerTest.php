<?php

declare(strict_types=1);

use App\Cli\Util\PythonRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * PythonRunner mit getrennten Wurzeln: Skript und PYTHONPATH aus der
 * Paketwurzel, Python aus .venv, Arbeitsordner und APP_PROJECT_ROOT
 * aus der Projektwurzel. Das Python der Projektwurzel ist ein
 * Shell-Skript, das seine Aufrufdaten in eine Logdatei schreibt.
 */
final class PythonRunnerTest extends TestCase
{
    private string $base;
    private string $package;
    private string $project;
    private string $log;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/python-runner-'
            . bin2hex(random_bytes(6));
        mkdir($base . '/paket', 0775, true);
        mkdir($base . '/projekt', 0775, true);
        $this->base = (string) realpath($base);
        $this->package = $this->base . '/paket';
        $this->project = $this->base . '/projekt';
        $this->log = $this->base . '/python.log';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->base);
    }

    public function testRunnerDoesNotFallbackWithoutVenvPython(): void
    {
        $runner = new PythonRunner($this->package, $this->project);

        self::assertNull($this->resolveCommand($runner));
    }

    public function testRunnerIgnoresVenvOfPackageRoot(): void
    {
        $this->installFakePython($this->package);
        $runner = new PythonRunner($this->package, $this->project);

        self::assertNull($this->resolveCommand($runner));
    }

    public function testRunsPackageScriptWithProjectPythonAndCwd(): void
    {
        $python = $this->installFakePython($this->project);
        $runner = new PythonRunner($this->package, $this->project);

        $exitCode = $runner->runScript(
            'src/cli/py/probe.py',
            ['KEY' => 'wert'],
            ['dev', '--port', '8081']
        );

        self::assertSame(0, $exitCode);
        $lines = $this->logLines();
        self::assertSame($python, $lines['python']);
        self::assertSame(
            $this->package . '/src/cli/py/probe.py dev --port 8081',
            $lines['argv']
        );
        self::assertSame($this->project, $lines['cwd']);
        self::assertSame($this->project, $lines['project']);
        self::assertStringStartsWith(
            $this->package . '/src' . PATH_SEPARATOR
                . $this->package . '/scripts',
            $lines['pythonpath']
        );
        self::assertSame('{"KEY":"wert"}', $lines['cfg']);
    }

    /** @return ?list<string> */
    private function resolveCommand(PythonRunner $runner): ?array
    {
        $method = new ReflectionMethod(
            PythonRunner::class,
            'resolveCommand'
        );
        return $method->invoke($runner);
    }

    private function installFakePython(string $root): string
    {
        $bin = $root . '/.venv/bin';
        mkdir($bin, 0775, true);
        $python = $bin . '/python';
        $log = escapeshellarg($this->log);
        file_put_contents(
            $python,
            "#!/bin/sh\n"
                . "{\n"
                . "  printf 'python=%s\\n' \"\$0\"\n"
                . "  printf 'argv=%s\\n' \"\$*\"\n"
                . "  printf 'cwd=%s\\n' \"\$(pwd -P)\"\n"
                . "  printf 'pythonpath=%s\\n' \"\$PYTHONPATH\"\n"
                . "  printf 'project=%s\\n' \"\$APP_PROJECT_ROOT\"\n"
                . "  printf 'cfg=%s\\n' \"\$PIPELINE_CFG_JSON\"\n"
                . "} > {$log}\n"
        );
        chmod($python, 0755);
        return $python;
    }

    /** @return array<string, string> */
    private function logLines(): array
    {
        self::assertFileExists($this->log);
        $lines = [];
        $content = file($this->log, FILE_IGNORE_NEW_LINES) ?: [];
        foreach ($content as $line) {
            [$key, $value] = explode('=', $line, 2);
            $lines[$key] = $value;
        }
        return $lines;
    }
}
