<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\ConfigValues;
use Vorlage\Karriere\Site\BlogIndexRenderer;
use Vorlage\Karriere\Site\BlogPostRenderer;
use App\Cli\Site\BuildPlan;
use App\Cli\Site\CommandBuilder;
use Vorlage\Karriere\Site\ContactContentRenderer;
use Vorlage\Karriere\Site\CvContentRenderer;
use Vorlage\Karriere\Site\ErrorRenderer;
use Vorlage\Karriere\Site\HomeContentRenderer;
use Vorlage\Karriere\Site\LangSelectRenderer;
use Vorlage\Karriere\Site\SiteFooterRenderer;
use Vorlage\Karriere\Site\SiteHeaderRenderer;
use App\Cli\Site\SiteValidateService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Builder-Art „Befehl“ im Build-Plan: CommandBuilder startet ein
 * externes Programm und prüft die erklärten Ausgaben.
 */
final class CommandBuilderFeatureTest extends FeatureTestCase
{
    private const FIXTURE = 'tests/php/Feature/fixtures/'
        . 'command-builder/write-outputs.php';
    private const OUTPUTS = [
        'command-fixture/{lang}.txt',
        'command-fixture/all.txt',
    ];
    private const CONTENT_DIRS = [
        'vorlagen/karriere/fixtures/blog',
        'vorlagen/karriere/fixtures/home',
        'vorlagen/karriere/fixtures/lebenslauf',
        'vorlagen/karriere/contact',
    ];
    private const RENDERERS_BEFORE = [
        SiteHeaderRenderer::class,
        SiteFooterRenderer::class,
        LangSelectRenderer::class,
        ErrorRenderer::class,
        CvContentRenderer::class,
    ];
    private const RENDERERS_AFTER = [
        BlogIndexRenderer::class,
        BlogPostRenderer::class,
        HomeContentRenderer::class,
        ContactContentRenderer::class,
    ];
    /** SITE_NAME der dev-Pipeline-Datei, die build site liest. */
    private const RUN_SITE_NAME = 'Alex B.';
    /** Nummer des Befehlseintrags im vollständigen Plan. */
    private const COMMAND_NUMBER = 6;

    protected function setUp(): void
    {
        parent::setUp();
        $target = $this->root . '/' . self::FIXTURE;
        mkdir(dirname($target), 0775, true);
        copy($this->projectRoot() . '/' . self::FIXTURE, $target);
    }

    public function testCommandWritesOutputsBetweenRenderers(): void
    {
        $this->copyDemoContent();
        $this->writeFullPlan('ok');

        $cwd = dirname($this->root);
        [$exitCode, $display] = $this->runBuildSiteFrom($cwd);

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        foreach (['de', 'es', 'all'] as $name) {
            $path = $this->outFile("command-fixture/{$name}.txt");
            self::assertFileExists($path);
        }
        $contentPath = $this->root . '/vorlagen/karriere/fixtures';
        $outputPath = $this->outFile('command-fixture/de.txt');
        self::assertSame(
            [
                'BUILD_CONTENT_PATH=' . $contentPath,
                'BUILD_LANGS=de,es',
                'BUILD_BASE_PATH=/',
                'BUILD_OUT_DIR=' . $this->root . '/var/cache/html',
                'BUILD_SITE_NAME=' . self::RUN_SITE_NAME,
            ],
            file($outputPath, FILE_IGNORE_NEW_LINES)
        );
        self::assertFileExists($this->outFile('cv-public.de.html'));
        self::assertFileExists($this->outFile('blog/de/index.html'));
        self::assertStringContainsString(
            'Befehl ' . PHP_BINARY . ': 3 Ausgaben erzeugt',
            $display
        );
    }

    public function testSiteNameArrivesByteIdentical(): void
    {
        $siteName = 'Schuh-Studio Müller & Söhne "Probe"';
        $config = $this->config(['SITE_NAME' => $siteName]);
        $builder = new CommandBuilder(
            1,
            [PHP_BINARY, self::FIXTURE, 'ok'],
            self::OUTPUTS,
            $config,
            $this->root
        );

        $builder->render(new BufferedOutput());

        $body = (string) file_get_contents(
            $this->outFile('command-fixture/all.txt')
        );
        self::assertSame(
            'BUILD_CONTENT_PATH=' . $this->root
                . '/vorlagen/karriere/fixtures' . "\n"
                . "BUILD_LANGS=de,es\n"
                . "BUILD_BASE_PATH=/\n"
                . 'BUILD_OUT_DIR=' . $this->root . '/var/cache/html'
                . "\n"
                . 'BUILD_SITE_NAME=' . $siteName . "\n",
            $body
        );
    }

    public function testMissingSiteNameStopsBeforeProgramStarts(): void
    {
        $values = $this->configValues();
        unset($values['SITE_NAME']);
        $builder = new CommandBuilder(
            1,
            [PHP_BINARY, self::FIXTURE, 'ok'],
            self::OUTPUTS,
            new ConfigValues($values),
            $this->root
        );

        try {
            $builder->render(new BufferedOutput());
            self::fail('RuntimeException erwartet');
        } catch (\RuntimeException $e) {
            self::assertSame(
                'Config-Schlüssel fehlt: SITE_NAME',
                $e->getMessage()
            );
        }
        self::assertDirectoryDoesNotExist(
            $this->outFile('command-fixture')
        );
    }

    public function testRenderersKeepFileOrderAndStartNothing(): void
    {
        $this->writePlan([
            ['renderer' => SiteHeaderRenderer::class],
            $this->commandEntry('ok'),
            ['renderer' => SiteFooterRenderer::class],
        ]);

        $plan = BuildPlan::load($this->root, $this->templateRoot());
        $renderers = $plan->renderers($this->config());

        self::assertSame(
            [
                SiteHeaderRenderer::class,
                CommandBuilder::class,
                SiteFooterRenderer::class,
            ],
            array_map(
                static fn (object $r): string => $r::class,
                $renderers
            )
        );
        self::assertDirectoryDoesNotExist(
            $this->outFile('command-fixture')
        );
    }

    public function testValidateAcceptsCommandWithoutRunningIt(): void
    {
        $this->copyDemoContent();
        $this->writeFullPlan('ok');
        $output = new BufferedOutput();

        $service = SiteValidateService::create(
            $this->config(),
            $this->root
        );
        $valid = $service->validate($output);

        self::assertTrue($valid, $output->fetch());
        self::assertDirectoryDoesNotExist(
            $this->outFile('command-fixture')
        );
    }

    public function testBuildSiteFailsForNonZeroExitCode(): void
    {
        $this->copyDemoContent();
        $this->writeFullPlan('fail');

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $flat = $this->flatten($display);
        self::assertStringContainsString(
            'Eintrag ' . self::COMMAND_NUMBER,
            $flat
        );
        self::assertStringContainsString(PHP_BINARY, $flat);
        self::assertStringContainsString('Exit-Code 3', $flat);
        self::assertStringContainsString(
            'Fixture-Fehler: absichtlich',
            $flat
        );
        $this->assertNoStackTrace($display);
    }

    public function testBuildSiteFailsForMissingOutput(): void
    {
        $this->copyDemoContent();
        $this->writeFullPlan('skip-last');

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $flat = $this->flatten($display);
        self::assertStringContainsString(
            'Eintrag ' . self::COMMAND_NUMBER,
            $flat
        );
        self::assertStringContainsString(
            $this->outFile('command-fixture/es.txt'),
            $flat
        );
        $this->assertNoStackTrace($display);
    }

    public function testBuildFailsOnMissingOutputDespiteLeftover(): void
    {
        $this->copyDemoContent();
        $this->writeFullPlan('skip-last');
        $leftover = $this->outFile('command-fixture/es.txt');
        mkdir(dirname($leftover), 0775, true);
        file_put_contents($leftover, "aus frueherem Lauf\n");

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        self::assertStringContainsString(
            $leftover,
            $this->flatten($display)
        );
        self::assertFileDoesNotExist($leftover);
        $this->assertNoStackTrace($display);
    }

    public function testBuildSiteFailsForEntryWithBothKeys(): void
    {
        $entry = $this->commandEntry('ok');
        $entry['renderer'] = SiteHeaderRenderer::class;
        $this->writePlan([$entry]);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $this->assertSchemaError($display);
    }

    public function testBuildSiteFailsForEmptyArgv(): void
    {
        $entry = $this->commandEntry('ok');
        $entry['command']['argv'] = [];
        $this->writePlan([$entry]);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $this->assertSchemaError($display);
    }

    public function testBuildSiteFailsForOutputWithParentSegment(): void
    {
        $this->assertInvalidOutput('command-fixture/../../escape.txt');
    }

    public function testBuildSiteFailsForAbsoluteOutput(): void
    {
        $this->assertInvalidOutput('/tmp/command-fixture.txt');
    }

    private function assertInvalidOutput(string $value): void
    {
        $entry = $this->commandEntry('ok');
        $entry['command']['outputs'] = [
            'command-fixture/{lang}.txt',
            $value,
        ];
        $this->writePlan([
            ['renderer' => SiteHeaderRenderer::class],
            $entry,
        ]);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $flat = $this->flatten($display);
        self::assertStringContainsString(
            'Build-Plan, Eintrag 2: Ausgabe ungültig',
            $flat
        );
        self::assertStringContainsString($value, $flat);
        $this->assertNoStackTrace($display);
    }

    /**
     * @return array{command: array{
     *     argv: list<string>,
     *     outputs: list<string>
     * }}
     */
    private function commandEntry(string $mode): array
    {
        return [
            'command' => [
                'argv' => [PHP_BINARY, self::FIXTURE, $mode],
                'outputs' => self::OUTPUTS,
            ],
        ];
    }

    private function writeFullPlan(string $mode): void
    {
        $toEntry = static fn (string $class): array =>
            ['renderer' => $class];
        $this->writePlan(array_merge(
            array_map($toEntry, self::RENDERERS_BEFORE),
            [$this->commandEntry($mode)],
            array_map($toEntry, self::RENDERERS_AFTER)
        ));
    }

    /** @param list<array<string, mixed>> $builders */
    private function writePlan(array $builders): void
    {
        file_put_contents(
            $this->root . '/vorlagen/karriere/build/build-plan.yaml',
            Yaml::dump(['builders' => $builders], 4)
        );
    }

    private function planPath(): string
    {
        return $this->root . '/vorlagen/karriere/build/build-plan.yaml';
    }

    private function outFile(string $relative): string
    {
        return $this->root . '/var/cache/html/' . $relative;
    }

    /** @param array<string, string> $overrides */
    private function config(array $overrides = []): ConfigValues
    {
        return new ConfigValues(
            array_merge($this->configValues(), $overrides)
        );
    }

    /** @return array<string, string> */
    private function configValues(): array
    {
        return [
            'CONTENT_LANGS' => 'de,es',
            'APP_BASE_PATH' => '/',
            'CONTENT_PATH' => 'vorlagen/karriere/fixtures',
            'TEMPLATE_PATH' => self::TEMPLATE_PATH,
            'SITE_NAME' => 'Alex B.',
        ];
    }

    private function copyDemoContent(): void
    {
        foreach (self::CONTENT_DIRS as $dir) {
            $this->copyTree(
                $this->projectRoot() . '/' . $dir,
                $this->root . '/' . $dir
            );
        }
    }

    private function copyTree(string $source, string $dest): void
    {
        if (!is_dir($dest)) {
            mkdir($dest, 0775, true);
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $source,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $offset = strlen($source) + 1;
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), $offset);
            $target = $dest . '/' . $relative;
            if ($item->isDir()) {
                is_dir($target) || mkdir($target, 0775, true);
                continue;
            }
            copy($item->getPathname(), $target);
        }
    }

    /** @return array{int, string} */
    private function runBuildSite(): array
    {
        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        return [$exitCode, $tester->getDisplay()];
    }

    /**
     * Startet build site aus einem fremden Arbeitsordner, damit der
     * relative Skriptpfad nur über den App-Root als Arbeitsordner gilt.
     *
     * @return array{int, string}
     */
    private function runBuildSiteFrom(string $cwd): array
    {
        $previous = (string) getcwd();
        chdir($cwd);
        try {
            return $this->runBuildSite();
        } finally {
            chdir($previous);
        }
    }

    private function assertSchemaError(string $display): void
    {
        $flat = $this->flatten($display);
        self::assertStringContainsString(
            'Build-Plan ungültig (' . $this->planPath() . '):',
            $flat
        );
        self::assertMatchesRegularExpression(
            '/Build-Plan ungültig \([^)]+\): \S/',
            $flat
        );
        $this->assertNoStackTrace($display);
    }

    private function assertNoStackTrace(string $display): void
    {
        self::assertStringNotContainsString('#0 ', $display);
        self::assertStringNotContainsString('Stack trace', $display);
        self::assertStringNotContainsString(
            'RuntimeException',
            $display
        );
    }

    private function flatten(string $display): string
    {
        return (string) preg_replace('/\s*\n\s*/', '', $display);
    }
}
