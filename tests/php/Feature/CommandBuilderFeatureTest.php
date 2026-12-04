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
use App\Http\TemplateRoot;
use PHPUnit\Framework\Attributes\DataProvider;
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
    private const PUBLIC_FIXTURE = 'tests/php/Feature/fixtures/'
        . 'command-builder/write-public.php';
    private const ARGV_FIXTURE = 'tests/php/Feature/fixtures/'
        . 'command-builder/write-argv.php';
    private const ARGV_OUTPUT = 'argv-fixture/argv.json';
    /** Vorlagenordner mit anderem Namen als im Monorepo. */
    private const OTHER_TEMPLATE = 'eigene/werkstatt';
    private const PUBLIC_ENTRIES = ['assets/', 'favicon.svg'];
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
        foreach ([self::FIXTURE, self::PUBLIC_FIXTURE] as $fixture) {
            $target = $this->root . '/' . $fixture;
            $dir = dirname($target);
            is_dir($dir) || mkdir($dir, 0775, true);
            copy($this->projectRoot() . '/' . $fixture, $target);
        }
    }

    public function testPublicOutputsArriveByteIdentical(): void
    {
        $this->writePublicPlan('ok', self::PUBLIC_ENTRIES);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        $files = [
            'assets/app.css',
            'assets/img/werk/a.svg',
            'favicon.svg',
        ];
        foreach ($files as $file) {
            self::assertFileExists($this->publicFile($file));
            self::assertSame(
                file_get_contents($this->stagedFile($file)),
                file_get_contents($this->publicFile($file)),
                $file
            );
        }
        self::assertSame(
            ['app.css', 'img'],
            $this->listDir($this->publicFile('assets'))
        );
        self::assertStringContainsString(
            'Befehl ' . PHP_BINARY . ': 1 Ausgaben erzeugt, '
                . '3 public-Dateien kopiert',
            $display
        );
    }

    public function testUndeclaredStagedFileStaysOutOfPublic(): void
    {
        $this->writePublicPlan('ok', self::PUBLIC_ENTRIES);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        self::assertFileExists($this->stagedFile('nicht-erklaert.txt'));
        self::assertFileDoesNotExist(
            $this->publicFile('nicht-erklaert.txt')
        );
    }

    public function testPublicDirIsSetWithoutPublicKey(): void
    {
        $this->writePublicPlan('ok', null);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        self::assertSame(
            'BUILD_PUBLIC_DIR=' . $this->root . '/var/cache/public'
                . "\n",
            file_get_contents($this->outFile('public-fixture/env.txt'))
        );
        self::assertFileDoesNotExist($this->publicFile('favicon.svg'));
        self::assertDirectoryDoesNotExist($this->publicFile('assets'));
    }

    public function testStaleFileUnderDeclaredTargetIsRemoved(): void
    {
        $stale = $this->publicFile('assets/index.alt123.css');
        mkdir(dirname($stale), 0775, true);
        file_put_contents($stale, "alter Lauf\n");
        $this->writePublicPlan('ok', self::PUBLIC_ENTRIES);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        self::assertFileDoesNotExist($stale);
        self::assertFileExists($this->publicFile('assets/app.css'));
    }

    public function testBuildSiteFailsForMissingPublicFile(): void
    {
        $this->writePublicPlan('skip-file', self::PUBLIC_ENTRIES);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertMissingPublic(
            $exitCode,
            $display,
            $this->stagedFile('favicon.svg')
        );
        self::assertFileDoesNotExist(
            $this->publicFile('assets/app.css')
        );
    }

    /** @return iterable<string, array{string}> */
    public static function missingDirModes(): iterable
    {
        yield 'Ordner fehlt' => ['skip-dir'];
        yield 'Ordner ohne Datei' => ['empty-dir'];
    }

    #[DataProvider('missingDirModes')]
    public function testBuildSiteFailsForMissingPublicDir(
        string $mode
    ): void {
        $this->writePublicPlan($mode, self::PUBLIC_ENTRIES);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertMissingPublic(
            $exitCode,
            $display,
            $this->stagedFile('assets') . '/'
        );
        self::assertDirectoryDoesNotExist($this->publicFile('assets'));
    }

    public function testStagedLeftoverDoesNotHideMissingFile(): void
    {
        $leftover = $this->stagedFile('favicon.svg');
        mkdir(dirname($leftover), 0775, true);
        file_put_contents($leftover, "aus frueherem Lauf\n");
        $this->writePublicPlan('skip-file', self::PUBLIC_ENTRIES);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertMissingPublic($exitCode, $display, $leftover);
        self::assertFileDoesNotExist($leftover);
        self::assertFileDoesNotExist($this->publicFile('favicon.svg'));
    }

    private function assertMissingPublic(
        int $exitCode,
        string $display,
        string $path
    ): void {
        self::assertSame(Command::FAILURE, $exitCode, $display);
        $flat = $this->flatten($display);
        self::assertStringContainsString(
            'Build-Plan, Eintrag ' . self::COMMAND_NUMBER . ': Befehl '
                . PHP_BINARY . ' hat erklärte public-Ausgabe nicht '
                . 'erzeugt: ' . $path,
            $flat
        );
        $this->assertNoStackTrace($display);
    }

    /** @param list<string>|null $public ohne Schlüssel bei null */
    private function writePublicPlan(string $mode, ?array $public): void
    {
        $command = [
            'argv' => [PHP_BINARY, self::PUBLIC_FIXTURE, $mode],
            'outputs' => ['public-fixture/env.txt'],
        ];
        if ($public !== null) {
            $command['public'] = $public;
        }
        $this->copyDemoContent();
        $toEntry = static fn (string $class): array =>
            ['renderer' => $class];
        $this->writePlan(array_merge(
            array_map($toEntry, self::RENDERERS_BEFORE),
            [['command' => $command]],
            array_map($toEntry, self::RENDERERS_AFTER)
        ));
    }

    private function publicFile(string $relative): string
    {
        return $this->root . '/public/' . $relative;
    }

    private function stagedFile(string $relative): string
    {
        return $this->root . '/var/cache/public/' . $relative;
    }

    /** @return list<string> */
    private function listDir(string $dir): array
    {
        $items = array_values(
            array_diff(scandir($dir) ?: [], ['.', '..'])
        );
        sort($items);
        return $items;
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
            [],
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
            [],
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

    public function testTemplatePlaceholderIsTemplateRootInArgv(): void
    {
        $template = $this->moveTemplate();
        copy(
            $this->projectRoot() . '/' . self::ARGV_FIXTURE,
            $template . '/write-argv.php'
        );

        $result = $this->renderArgvPlan([
            PHP_BINARY,
            '{template}/write-argv.php',
            'fest',
            '--pfade={template}/a:{template}/b',
        ]);

        self::assertSame(
            [
                'cwd' => realpath($this->root),
                'argv' => [
                    $template . '/write-argv.php',
                    'fest',
                    "--pfade={$template}/a:{$template}/b",
                ],
            ],
            $result
        );
    }

    public function testArgvWithoutPlaceholderIsUnchanged(): void
    {
        $template = $this->moveTemplate();
        copy(
            $this->projectRoot() . '/' . self::ARGV_FIXTURE,
            $template . '/write-argv.php'
        );
        $script = self::OTHER_TEMPLATE . '/write-argv.php';
        $arguments = ['template', '{lang}', '{ template }', '$HOME'];

        $result = $this->renderArgvPlan(
            [PHP_BINARY, $script, ...$arguments]
        );

        self::assertSame(
            [
                'cwd' => realpath($this->root),
                'argv' => [$script, ...$arguments],
            ],
            $result
        );
    }

    /** Verschiebt die Vorlage im Test-Root; gibt ihre Wurzel zurück. */
    private function moveTemplate(): string
    {
        $target = $this->root . '/' . self::OTHER_TEMPLATE;
        mkdir(dirname($target), 0775, true);
        rename($this->templateRoot(), $target);
        return TemplateRoot::resolve($this->root, self::OTHER_TEMPLATE);
    }

    /**
     * Führt einen Plan mit einem Befehl in OTHER_TEMPLATE aus.
     *
     * @param list<string> $argv
     * @return array{cwd: string, argv: list<string>}
     */
    private function renderArgvPlan(array $argv): array
    {
        $template = TemplateRoot::resolve(
            $this->root,
            self::OTHER_TEMPLATE
        );
        $command = ['argv' => $argv, 'outputs' => [self::ARGV_OUTPUT]];
        file_put_contents(
            $template . '/build/build-plan.yaml',
            Yaml::dump(['builders' => [['command' => $command]]], 4)
        );
        $plan = BuildPlan::load($this->root, $this->root, $template);
        $config = $this->config([
            'TEMPLATE_PATH' => self::OTHER_TEMPLATE,
        ]);
        foreach ($plan->renderers($config) as $renderer) {
            $renderer->render(new BufferedOutput());
        }
        return json_decode(
            (string) file_get_contents(
                $this->outFile(self::ARGV_OUTPUT)
            ),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }

    public function testRenderersKeepFileOrderAndStartNothing(): void
    {
        $this->writePlan([
            ['renderer' => SiteHeaderRenderer::class],
            $this->commandEntry('ok'),
            ['renderer' => SiteFooterRenderer::class],
        ]);

        $plan = BuildPlan::load(
            $this->root,
            $this->root,
            $this->templateRoot()
        );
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
            $this->root,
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
