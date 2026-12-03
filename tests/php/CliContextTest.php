<?php

declare(strict_types=1);

use App\Cli\CliContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Paketwurzel und Projektwurzel im CliContext und in bin/cli
 * (APP_PROJECT_ROOT).
 */
final class CliContextTest extends TestCase
{
    private ?string $base = null;

    protected function tearDown(): void
    {
        if ($this->base !== null) {
            (new Filesystem())->remove($this->base);
        }
    }

    public function testWithoutProjectRootBothArePackageRoot(): void
    {
        $context = new CliContext('/paket');

        self::assertSame('/paket', $context->packageRoot());
        self::assertSame('/paket', $context->projectRoot());
    }

    public function testSeparateRootsStaySeparate(): void
    {
        $context = new CliContext('/paket', '/projekt');

        self::assertSame('/paket', $context->packageRoot());
        self::assertSame('/projekt', $context->projectRoot());
    }

    public function testContextHasNoAppRoot(): void
    {
        self::assertFalse(method_exists(CliContext::class, 'appRoot'));
        self::assertFalse(method_exists(
            \App\Cli\Command\BaseCliCommand::class,
            'appRoot'
        ));
    }

    public function testCliStopsForProjectRootThatIsNoFolder(): void
    {
        $missing = sys_get_temp_dir() . '/cli-projekt-gibt-es-nicht-'
            . bin2hex(random_bytes(6));

        $process = $this->runCli(['list'], $missing);

        self::assertSame(1, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertSame(
            'APP_PROJECT_ROOT ist kein Ordner: ' . $missing . "\n",
            $process->getErrorOutput()
        );
    }

    public function testCliResolvesTemplateAgainstProjectRoot(): void
    {
        $base = sys_get_temp_dir() . '/cli-projekt-'
            . bin2hex(random_bytes(6));
        mkdir($base . '/vorlagen/probe', 0775, true);
        $this->base = (string) realpath($base);

        $process = $this->runCli(
            ['template', 'dev', 'root', '--', 'vorlagen/probe'],
            $this->base
        );

        self::assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput()
        );
        self::assertSame(
            $this->base . "/vorlagen/probe\n",
            $process->getOutput()
        );
        self::assertSame(['vorlagen'], array_values(array_diff(
            scandir($this->base) ?: [],
            ['.', '..']
        )));
    }

    public function testCliTreatsEmptyProjectRootAsUnset(): void
    {
        $process = $this->runCli(
            ['template', 'dev', 'root', '--', 'vorlagen/karriere'],
            ''
        );

        self::assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput()
        );
        self::assertSame(
            dirname(__DIR__, 2) . "/vorlagen/karriere\n",
            $process->getOutput()
        );
        self::assertSame('', $process->getErrorOutput());
    }

    /** @param list<string> $args */
    private function runCli(array $args, string $projectRoot): Process
    {
        $process = new Process(
            array_merge(
                [PHP_BINARY, dirname(__DIR__, 2) . '/bin/cli'],
                $args
            ),
            sys_get_temp_dir(),
            ['APP_PROJECT_ROOT' => $projectRoot]
        );
        $process->run();
        return $process;
    }
}
