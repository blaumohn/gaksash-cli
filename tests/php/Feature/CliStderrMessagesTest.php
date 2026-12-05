<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * PHP-Meldungen während eines bin/cli-Laufs gehen auf stderr, damit
 * maschinenlesbare Ausgaben auf stdout frei von Meldungen bleiben.
 * Die Meldung wird über PHP_INI_SCAN_DIR per auto_prepend_file als
 * Shutdown-Funktion ausgelöst, also während des bin/cli-Laufs.
 */
final class CliStderrMessagesTest extends TestCase
{
    private const MESSAGE = 'cli-stderr-84419 Meldung';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cli-stderr-'
            . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->dir);
        file_put_contents(
            $this->dir . '/melde.php',
            "<?php\nregister_shutdown_function("
                . "static function (): void {\n"
                . "    trigger_error('" . self::MESSAGE
                . "', E_USER_DEPRECATED);\n});\n"
        );
        file_put_contents(
            $this->dir . '/melde.ini',
            'auto_prepend_file=' . $this->dir . "/melde.php\n"
                . "error_reporting=E_ALL\n"
                . "display_errors=On\n"
                . "log_errors=Off\n"
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testMessageGoesToStderrStdoutHoldsOnlyRoot(): void
    {
        $project = dirname(__DIR__, 3);
        $process = new Process(
            [
                PHP_BINARY,
                'bin/cli',
                'template',
                'dev',
                'root',
                '--overrides',
                '{"TEMPLATE_PATH":"tests/vorlage"}',
            ],
            $project,
            [
                'PHP_INI_SCAN_DIR' => ':' . $this->dir,
                'TEMPLATE_PATH' => false,
            ]
        );
        $process->setTimeout(120);
        $process->run();

        self::assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput()
        );
        self::assertSame(
            realpath($project . '/tests/vorlage') . "\n",
            $process->getOutput()
        );
        self::assertStringContainsString(
            self::MESSAGE,
            $process->getErrorOutput()
        );
    }
}
