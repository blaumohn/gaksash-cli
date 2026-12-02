<?php

declare(strict_types=1);

use App\Cli\Util\TemplateCssScript;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * TemplateCssScript nimmt nur die Aufgaben build und lint an und
 * startet scripts/template-css.mjs aus der Paketwurzel mit der
 * Projektwurzel als Arbeitsordner. Eine node-Attrappe vorn im PATH
 * protokolliert Arbeitsordner und Argumente; das Prozessverhalten des
 * echten Skripts belegen die Python-Tests.
 */
final class TemplateCssScriptTest extends TestCase
{
    private ?string $base = null;
    private string|false|null $path = null;

    protected function tearDown(): void
    {
        $this->restorePath();
        if ($this->base !== null) {
            (new Filesystem())->remove($this->base);
        }
    }

    public function testRunRejectsOtherTaskBeforeStartingProcess(): void
    {
        $missing = sys_get_temp_dir() . '/template-css-gibt-es-nicht';
        $script = new TemplateCssScript($missing, $missing);
        $output = new BufferedOutput();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('bauen');
        try {
            $script->run('bauen', '/irgendwo', $output);
        } finally {
            self::assertSame('', $output->fetch());
        }
    }

    public function testRunsPackageScriptInProjectRoot(): void
    {
        $base = sys_get_temp_dir() . '/template-css-'
            . bin2hex(random_bytes(6));
        mkdir($base . '/paket', 0775, true);
        mkdir($base . '/projekt', 0775, true);
        $this->base = (string) realpath($base);
        $package = $this->base . '/paket';
        $project = $this->base . '/projekt';
        $log = $this->base . '/node.log';
        $this->installNodeStub($log);

        $output = new BufferedOutput();
        $exitCode = (new TemplateCssScript($package, $project))
            ->run('build', '/vorlage', $output);

        self::assertSame(0, $exitCode, $output->fetch());
        self::assertSame(
            $project . '|' . $package
                . '/scripts/template-css.mjs build /vorlage',
            trim((string) file_get_contents($log))
        );
    }

    private function installNodeStub(string $log): void
    {
        $bin = $this->base . '/bin';
        mkdir($bin, 0775, true);
        file_put_contents(
            $bin . '/node',
            "#!/bin/sh\n"
                . 'printf \'%s|%s\n\' "$(pwd -P)" "$*" > '
                . escapeshellarg($log) . "\n"
        );
        chmod($bin . '/node', 0755);

        $this->path = getenv('PATH');
        $path = $bin . ':' . ($this->path === false ? '' : $this->path);
        putenv('PATH=' . $path);
        if (array_key_exists('PATH', $_ENV)) {
            $_ENV['PATH'] = $path;
        }

        $probe = new Process(['sh', '-c', 'command -v node']);
        $probe->run();
        self::assertSame($bin . '/node', trim($probe->getOutput()));
    }

    private function restorePath(): void
    {
        if ($this->path === null) {
            return;
        }
        if ($this->path === false) {
            putenv('PATH');
            unset($_ENV['PATH']);
            return;
        }
        putenv('PATH=' . $this->path);
        if (array_key_exists('PATH', $_ENV)) {
            $_ENV['PATH'] = $this->path;
        }
    }
}
