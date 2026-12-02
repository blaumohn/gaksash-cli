<?php

declare(strict_types=1);

use App\Cli\Site\BuildPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Schlüssel watch eines command-Eintrags im Build-Plan und
 * php bin/cli template <PIPELINE> watch mit echtem bin/cli im
 * temporären App-Root. bin/cli wird kopiert und lädt den Autoloader
 * des Projekts über einen absoluten Pfad; kein Symlink auf vendor,
 * denn das Aufräumen des Test-Roots folgt Symlinks.
 */
final class BuildPlanWatchFeatureTest extends FeatureTestCase
{
    private const OTHER = 'vorlagen/andere';

    /** Renderer-Eintrag vor dem Befehl: der Befehl ist Eintrag 2. */
    private const PLAN_HEAD = "builders:\n"
        . "  - renderer: Vorlage\\Karriere\\Site\\SiteHeaderRenderer\n"
        . "  - command:\n"
        . "      argv: [node, build.mjs]\n"
        . "      outputs: [\"home/{lang}/index.html\"]\n";

    protected function setUp(): void
    {
        parent::setUp();
        $autoload = "__DIR__ . '/../vendor/autoload.php'";
        $cli = (string) file_get_contents(
            $this->projectRoot() . '/bin/cli'
        );
        self::assertStringContainsString($autoload, $cli);
        mkdir($this->root . '/bin');
        file_put_contents(
            $this->root . '/bin/cli',
            str_replace(
                $autoload,
                var_export(
                    $this->projectRoot() . '/vendor/autoload.php',
                    true
                ),
                $cli
            )
        );
    }

    public function testWatchPathsAreAcceptedInDeclaredOrder(): void
    {
        $this->writeWatchPlan(
            $this->templateRoot(),
            ['src/', 'build/', 'build.mjs']
        );

        $plan = BuildPlan::load(
            $this->root,
            $this->root,
            $this->templateRoot()
        );

        self::assertSame(
            [
                ['number' => 2, 'path' => 'src/'],
                ['number' => 2, 'path' => 'build/'],
                ['number' => 2, 'path' => 'build.mjs'],
            ],
            $plan->watchPaths()
        );
    }

    public function testRealHandwerkPlanDeclaresWatchPaths(): void
    {
        $root = $this->projectRoot() . '/vorlagen/handwerk';
        $plan = BuildPlan::load(
            $this->projectRoot(),
            $this->projectRoot(),
            $root
        );

        self::assertSame(
            ['src/', 'build/', 'build.mjs', 'astro.config.mjs'],
            array_column($plan->watchPaths(), 'path')
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidWatchPaths(): iterable
    {
        yield 'absolut' => ['/abs/x', 'absolut'];
        yield 'laufwerk' => ['C:/x', 'absolut'];
        yield 'schema' => ['file://x', 'absolut'];
        yield 'leeres segment' => ['a//b', 'leeres Segment'];
        yield 'punkt' => ['./src/', 'Segment .'];
        yield 'punkt innen' => ['src/./a', 'Segment .'];
        yield 'punktpunkt' => ['../x', 'Segment ..'];
        yield 'punktpunkt innen' => ['src/../build/', 'Segment ..'];
    }

    #[DataProvider('invalidWatchPaths')]
    public function testInvalidWatchPathStopsLoading(
        string $path,
        string $reason
    ): void {
        $this->writeWatchPlan($this->templateRoot(), [$path]);

        try {
            BuildPlan::load(
                $this->root,
                $this->root,
                $this->templateRoot()
            );
            self::fail("watch-Pfad angenommen: {$path}");
        } catch (\RuntimeException $e) {
            self::assertStringContainsString(
                "Build-Plan, Eintrag 2: watch-Pfad {$path} "
                    . "ungültig ({$reason})",
                $e->getMessage()
            );
        }
    }

    public function testTemplateWatchPrintsAbsolutePaths(): void
    {
        $template = $this->templateRoot();
        $this->writeWatchPlan(
            $template,
            ['src/', 'build/', 'build.mjs']
        );
        mkdir($template . '/src');
        touch($template . '/build.mjs');

        $process = $this->cli('template', 'dev', 'watch');

        self::assertExit(0, $process);
        $real = realpath($template);
        self::assertSame(
            "{$real}/src\n{$real}/build\n{$real}/build.mjs\n",
            $process->getOutput()
        );
    }

    public function testTemplateWatchWithoutWatchPrintsNothing(): void
    {
        $process = $this->cli('template', 'dev', 'watch');

        self::assertExit(0, $process);
        self::assertSame('', $process->getOutput());
    }

    public function testTemplateWatchFailsForMissingPath(): void
    {
        $template = $this->templateRoot();
        $this->writeWatchPlan($template, ['build/', 'fehlt.mjs']);

        $process = $this->cli('template', 'dev', 'watch');

        self::assertExit(1, $process);
        self::assertSame('', $process->getOutput());
        self::assertStringContainsString(
            'Build-Plan, Eintrag 2: watch-Pfad fehlt.mjs fehlt',
            $process->getErrorOutput()
        );
    }

    public function testTemplateWatchFailsForInvalidPlan(): void
    {
        $this->writeWatchPlan($this->templateRoot(), ['../x']);

        $process = $this->cli('template', 'dev', 'watch');

        self::assertExit(1, $process);
        self::assertStringContainsString(
            'Build-Plan, Eintrag 2: watch-Pfad ../x ungültig',
            $process->getErrorOutput()
        );
    }

    public function testOverridesSelectTheTemplate(): void
    {
        $other = $this->root . '/' . self::OTHER;
        $this->copyDir($this->templateRoot(), $other);
        $this->writeWatchPlan($other, ['build/']);

        $process = $this->cli(
            'template',
            'dev',
            'watch',
            '--overrides',
            json_encode(['TEMPLATE_PATH' => self::OTHER])
        );

        self::assertExit(0, $process);
        self::assertSame(
            realpath($other) . "/build\n",
            $process->getOutput()
        );
    }

    /** @param list<string> $watch */
    private function writeWatchPlan(
        string $template,
        array $watch
    ): void {
        file_put_contents(
            $template . '/build/build-plan.yaml',
            self::PLAN_HEAD . '      watch: '
                . json_encode($watch, JSON_UNESCAPED_SLASHES) . "\n"
        );
    }

    private function cli(string ...$args): Process
    {
        $process = new Process(
            [PHP_BINARY, 'bin/cli', ...$args],
            $this->root,
            ['TEMPLATE_PATH' => false]
        );
        $process->setTimeout(120);
        $process->run();
        return $process;
    }

    private static function assertExit(
        int $code,
        Process $process
    ): void {
        self::assertSame(
            $code,
            $process->getExitCode(),
            $process->getOutput() . $process->getErrorOutput()
        );
    }
}
