<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\Command\PublishCommand;
use App\Cli\Command\TemplateCommand;
use App\Cli\ConfigValues;
use Vorlage\Karriere\Site\BlogIndexRenderer;
use Vorlage\Karriere\Site\BlogPostRenderer;
use App\Cli\Site\BuildPlan;
use Vorlage\Karriere\Site\ContactContentRenderer;
use Vorlage\Karriere\Site\CvContentRenderer;
use Vorlage\Karriere\Site\ErrorRenderer;
use Vorlage\Karriere\Site\HomeContentRenderer;
use App\Cli\Site\LabelsValidator;
use Vorlage\Karriere\Site\LangSelectRenderer;
use App\Cli\Site\SiteBuildService;
use Vorlage\Karriere\Site\SiteFooterRenderer;
use Vorlage\Karriere\Site\SiteHeaderRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BuildPlanFeatureTest extends FeatureTestCase
{
    private const EXPECTED_RENDERERS = [
        SiteHeaderRenderer::class,
        SiteFooterRenderer::class,
        LangSelectRenderer::class,
        ErrorRenderer::class,
        CvContentRenderer::class,
        BlogIndexRenderer::class,
        BlogPostRenderer::class,
        HomeContentRenderer::class,
        ContactContentRenderer::class,
    ];

    private const PUBLIC_FIXTURE = 'tests/php/Feature/fixtures/'
        . 'command-builder/write-public.php';
    private const CONTENT_DIRS = [
        'vorlagen/karriere/fixtures/blog',
        'vorlagen/karriere/fixtures/home',
        'vorlagen/karriere/fixtures/lebenslauf',
        'vorlagen/karriere/contact',
    ];
    private const APP_ENTRY = ['public/index.php', 'public/.htaccess'];

    /**
     * Ausgabe eines Renderers, die setUp nicht erzeugt: fehlt sie nach
     * einer Ablehnung, lief kein Builder.
     */
    private const RENDERER_OUTPUT = 'var/cache/html/home/de/index.html';

    /** Eintragsnummer des ersten Befehls nach den Renderern. */
    private const FIRST_COMMAND = 10;

    /** @return iterable<string, array{string, string}> */
    public static function invalidPublicForms(): iterable
    {
        $cases = [
            'absolut' => '/favicon.svg',
            'absolut Ordner' => '/assets/',
            'nur /' => '/',
            'doppelt /' => '//',
            'Laufwerk' => 'C:/assets/',
            'Laufwerk relativ' => 'C:assets',
            'Schema' => 'file://assets/',
            'Rückstrich absolut' => '\\assets',
            'Segment ..' => '../assets/',
            'Segment .. innen' => 'assets/../x.css',
            'Segment ..\\' => 'assets\\..\\x.css',
            'Punkt' => '.',
            'Punkt Ordner' => './',
            'Punkt innen' => 'a/./b',
            'leeres Segment' => 'a//b',
            'zwei abschließende /' => 'assets//',
        ];
        foreach ($cases as $name => $path) {
            yield $name => [$path, 'public-Ausgabe ungültig'];
        }
        yield 'leer' => ['', 'Build-Plan ungültig'];
    }

    #[DataProvider('invalidPublicForms')]
    public function testBuildSiteFailsForInvalidPublicForm(
        string $path,
        string $message
    ): void {
        $this->assertPublicRejected(
            [[$path]],
            $message,
            [$path]
        );
    }

    /** @return iterable<string, array{string}> */
    public static function reservedPublicPaths(): iterable
    {
        $paths = [
            'index.php', '.htaccess', 'INDEX.PHP', 'Index.php',
            '.HTACCESS', 'index.php/', 'index.php/x', 'captcha.png',
            'Captcha.PNG', 'captcha.png/', 'tasks', 'Tasks/',
            'tasks/dispatch',
        ];
        foreach ($paths as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('reservedPublicPaths')]
    public function testBuildSiteFailsForReservedPublicPath(
        string $path
    ): void {
        $this->assertPublicRejected(
            [[$path]],
            'Build-Plan, Eintrag ' . self::FIRST_COMMAND
                . ': public-Ausgabe reserviert: ' . $path,
            []
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function sitePublicPaths(): iterable
    {
        yield 'contact' => ['contact', '/contact'];
        yield 'Contact/' => ['Contact/', '/contact'];
        yield 'cv' => ['cv', '/cv'];
        yield 'blog' => ['blog', '/blog'];
        yield 'blog/' => ['blog/', '/blog'];
        yield 'blog/x' => ['blog/x', '/blog/{slug}'];
    }

    #[DataProvider('sitePublicPaths')]
    public function testBuildSiteFailsForPublicPathOverSiteRoute(
        string $path,
        string $route
    ): void {
        $this->assertPublicRejected(
            [['assets/', $path]],
            'Build-Plan, Eintrag ' . self::FIRST_COMMAND
                . ': public-Ausgabe verdeckt Weg der Site-Definition: '
                . $path . ' verdeckt ' . $route . ' ('
                . $this->templateRoot() . '/build/site.yaml)',
            []
        );
    }

    public function testPublicPathBesideSiteRouteBuilds(): void
    {
        $this->writePublicPlan([['blog-media/']]);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        self::assertFileExists(
            $this->root . '/public/blog-media/bild.svg'
        );
        self::assertFileExists(
            $this->root . '/' . self::RENDERER_OUTPUT
        );
    }

    /** @return iterable<string, array{list<list<string>>, list<int>}> */
    public static function overlappingPublicPaths(): iterable
    {
        $first = self::FIRST_COMMAND;
        yield 'gleich, zwei Befehle' => [
            [['assets/'], ['assets/']], [$first, $first + 1],
        ];
        yield 'ineinander, zwei Befehle' => [
            [['assets/'], ['assets/app.css']], [$first, $first + 1],
        ];
        yield 'ineinander, ein Befehl' => [
            [['assets/img/', 'assets/']], [$first, $first],
        ];
        yield 'Groß/klein gleich' => [
            [['favicon.svg'], ['FAVICON.SVG']], [$first, $first + 1],
        ];
        yield 'Groß/klein ineinander' => [
            [['Assets/'], ['assets/app.css']], [$first, $first + 1],
        ];
    }

    /**
     * @param list<list<string>> $commands
     * @param list<int> $numbers
     */
    #[DataProvider('overlappingPublicPaths')]
    public function testBuildSiteFailsForOverlappingPublicPaths(
        array $commands,
        array $numbers
    ): void {
        $flat = $this->assertPublicRejected(
            $commands,
            'überschneidet sich mit Eintrag ' . $numbers[1],
            array_merge(...$commands)
        );
        self::assertStringContainsString(
            'Build-Plan, Eintrag ' . $numbers[0] . ': public-Ausgabe',
            $flat
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherWriterPaths(): iterable
    {
        yield 'static.json darunter' => [
            'js/',
            'static.json, Eintrag 1: public/js/cv/tag-breite.js',
        ];
        yield 'static.json gleich' => [
            'JS/contact-keep.js',
            'static.json, Eintrag 2: public/js/contact-keep.js',
        ];
        yield 'static.json darüber' => [
            'js/cv/tag-breite.js/x.js',
            'static.json, Eintrag 1: public/js/cv/tag-breite.js',
        ];
        yield 'entries.json darunter' => [
            'css/',
            'entries.json, Eintrag 1: public/css/cv.css',
        ];
        yield 'entries.json gleich' => [
            'css/site.css',
            'entries.json, Eintrag 2: public/css/site.css',
        ];
    }

    #[DataProvider('otherWriterPaths')]
    public function testBuildSiteFailsForPublicPathOverOtherWriter(
        string $path,
        string $message
    ): void {
        $this->assertPublicRejected(
            [['assets/', $path]],
            'Build-Plan, Eintrag ' . self::FIRST_COMMAND
                . ': public-Ausgabe ' . $path
                . ' überschneidet sich mit ' . $message,
            []
        );
    }

    public function testBuildSiteFailsForInvalidCssEntries(): void
    {
        $list = $this->templateRoot()
            . '/build/assets/css/entries.json';
        file_put_contents($list, '{"entries": [{"input": "a.css"}]}');

        $flat = $this->assertPublicRejected(
            [['assets/']],
            'CSS-Eingangsliste, Eintrag 1: output erforderlich',
            []
        );
        self::assertStringContainsString($list, $flat);
    }

    public function testRealPlanFileListsRenderersInBuildOrder(): void
    {
        $plan = BuildPlan::load(
            $this->projectRoot(),
            $this->projectRoot(),
            $this->projectTemplateRoot()
        );
        $renderers = $plan->renderers($this->config());

        self::assertSame(
            self::EXPECTED_RENDERERS,
            array_map(
                static fn (object $r): string => $r::class,
                $renderers
            )
        );
    }

    public function testContentSectionsStayUnchanged(): void
    {
        $service = SiteBuildService::create(
            $this->config(),
            $this->root,
            $this->root
        );

        self::assertSame(
            ['lebenslauf', 'blog', 'home', 'contact'],
            $service->contentSections()
        );
    }

    public function testBuildSiteFailsForUnknownRendererClass(): void
    {
        $class = 'App\\Cli\\Site\\GibtEsNichtRenderer';
        $this->writePlan($this->planWithEntry(3, $class));

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        self::assertStringContainsString('Eintrag 3', $display);
        self::assertStringContainsString(
            'Renderer-Klasse unbekannt',
            $display
        );
        self::assertStringContainsString(
            'App\\Cli\\Site\\GibtEsNichtRenderer',
            $display
        );
        $this->assertNoStackTrace($display);
    }

    public function testRejectsClassWithoutRendererInterface(): void
    {
        $plan = $this->planWithEntry(1, LabelsValidator::class);
        $this->writePlan($plan);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        self::assertStringContainsString('Eintrag 1', $display);
        self::assertStringContainsString(
            LabelsValidator::class,
            $display
        );
        self::assertStringContainsString(
            'ContentRendererInterface',
            $display
        );
        $this->assertNoStackTrace($display);
    }

    public function testBuildSiteFailsForUnknownEntryKey(): void
    {
        $this->writePlan(
            "builders:\n  - renderer: " . SiteHeaderRenderer::class
                . "\n    extra: x\n"
        );

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $this->assertSchemaError($display);
    }

    public function testBuildSiteFailsWithoutBuilders(): void
    {
        $this->writePlan("other: []\n");

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $this->assertSchemaError($display);
    }

    public function testBuildSiteFailsForMissingPlanFile(): void
    {
        unlink($this->planPath());

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        self::assertStringContainsString(
            'Build-Plan fehlt: ' . $this->planPath(),
            $this->flatten($display)
        );
        $this->assertNoStackTrace($display);
    }

    public function testTemplateValidateFailsForMissingPlanFile(): void
    {
        unlink($this->planPath());

        [$exitCode, $display] = $this->runCommand(
            new TemplateCommand(new CliContext($this->root)),
            'validate'
        );

        self::assertSame(Command::FAILURE, $exitCode, $display);
        self::assertStringContainsString(
            'Build-Plan fehlt: ' . $this->planPath(),
            $this->flatten($display)
        );
        $this->assertNoStackTrace($display);
    }

    public function testTemplateValidateFailsForSchemaViolation(): void
    {
        $this->writePlan("other: []\n");

        [$exitCode, $display] = $this->runCommand(
            new TemplateCommand(new CliContext($this->root)),
            'validate'
        );

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $this->assertSchemaError($display);
    }

    public function testPublishFailsForMissingPlanFile(): void
    {
        unlink($this->planPath());

        [$exitCode, $display] = $this->runCommand(
            new PublishCommand(new CliContext($this->root)),
            null
        );

        self::assertSame(Command::FAILURE, $exitCode, $display);
        self::assertStringContainsString(
            'Build-Plan fehlt: ' . $this->planPath(),
            $this->flatten($display)
        );
        $this->assertNoStackTrace($display);
    }

    public function testPublishFailsForSchemaViolation(): void
    {
        $this->writePlan("other: []\n");

        [$exitCode, $display] = $this->runCommand(
            new PublishCommand(new CliContext($this->root)),
            null
        );

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $this->assertSchemaError($display);
    }

    /**
     * Baut einen Plan mit den Befehlen, startet build site und prüft:
     * Abbruch mit Meldung vor dem ersten Builder (keine Renderer-
     * Ausgabe), kein Programmstart, Einstieg byte-gleich.
     *
     * @param list<list<string>> $commands public-Listen je Befehl
     * @param list<string> $paths weitere erwartete Teile der Meldung
     */
    private function assertPublicRejected(
        array $commands,
        string $message,
        array $paths
    ): string {
        $this->writePublicPlan($commands);
        $before = $this->appEntryBytes();
        self::assertFileDoesNotExist(
            $this->root . '/' . self::RENDERER_OUTPUT
        );

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $flat = $this->flatten($display);
        self::assertStringContainsString($message, $flat);
        foreach ($paths as $path) {
            self::assertStringContainsString($path, $flat);
        }
        self::assertFileDoesNotExist(
            $this->root . '/var/cache/html/public-fixture/env.txt'
        );
        self::assertFileDoesNotExist(
            $this->root . '/' . self::RENDERER_OUTPUT
        );
        self::assertSame($before, $this->appEntryBytes());
        $this->assertNoStackTrace($display);
        return $flat;
    }

    /** @param list<list<string>> $commands public-Listen je Befehl */
    private function writePublicPlan(array $commands): void
    {
        $fixture = $this->root . '/' . self::PUBLIC_FIXTURE;
        $this->copyFile(
            $this->projectRoot() . '/' . self::PUBLIC_FIXTURE,
            $fixture
        );
        foreach (self::APP_ENTRY as $file) {
            $this->copyFile(
                $this->projectRoot() . '/' . $file,
                $this->root . '/' . $file
            );
        }
        foreach (self::CONTENT_DIRS as $dir) {
            $this->copyDir(
                $this->projectRoot() . '/' . $dir,
                $this->root . '/' . $dir
            );
        }
        $lines = array_map(
            static fn (string $class): string =>
                '  - renderer: ' . $class,
            self::EXPECTED_RENDERERS
        );
        foreach ($commands as $public) {
            $lines[] = '  - command:';
            $lines[] = '      argv: ' . json_encode(
                [PHP_BINARY, self::PUBLIC_FIXTURE, 'ok']
            );
            $lines[] = '      outputs: ["public-fixture/env.txt"]';
            $lines[] = '      public: ' . json_encode(
                $public,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        }
        $this->writePlan("builders:\n" . implode("\n", $lines) . "\n");
    }

    /** @return array<string, string> */
    private function appEntryBytes(): array
    {
        $bytes = [];
        foreach (self::APP_ENTRY as $file) {
            $bytes[$file] = (string) file_get_contents(
                $this->root . '/' . $file
            );
        }
        self::assertNotSame('', $bytes['public/index.php']);
        return $bytes;
    }

    private function config(): ConfigValues
    {
        return new ConfigValues([
            'CONTENT_LANGS' => 'de,es',
            'APP_BASE_PATH' => '/',
            'CONTENT_PATH' => 'vorlagen/karriere/fixtures',
            'TEMPLATE_PATH' => self::TEMPLATE_PATH,
            'SITE_NAME' => 'Alex B.',
        ]);
    }

    private function planPath(): string
    {
        return $this->root . '/vorlagen/karriere/build/build-plan.yaml';
    }

    private function writePlan(string $yaml): void
    {
        file_put_contents($this->planPath(), $yaml);
    }

    private function planWithEntry(int $number, string $class): string
    {
        $classes = self::EXPECTED_RENDERERS;
        $classes[$number - 1] = $class;
        $lines = array_map(
            static fn (string $class): string =>
                '  - renderer: ' . $class,
            $classes
        );
        return "builders:\n" . implode("\n", $lines) . "\n";
    }

    /** @return array{int, string} */
    private function runBuildSite(): array
    {
        return $this->runCommand(
            new BuildCommand(new CliContext($this->root)),
            'site'
        );
    }

    /** @return array{int, string} */
    private function runCommand(Command $command, ?string $task): array
    {
        $tester = new CommandTester($command);
        $input = ['pipeline' => 'dev'];
        if ($task !== null) {
            $input['task'] = $task;
        }
        $exitCode = $tester->execute($input);
        return [$exitCode, $tester->getDisplay()];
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
