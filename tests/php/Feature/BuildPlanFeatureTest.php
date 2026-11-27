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

    public function testRealPlanFileListsRenderersInBuildOrder(): void
    {
        $plan = BuildPlan::load(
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
