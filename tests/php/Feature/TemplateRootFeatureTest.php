<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\Command\SetupCommand;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Die echte Karriere-Vorlage liegt ausschließlich unter einer
 * abweichenden, per TEMPLATE_PATH gewählten Wurzel. Die Demo-Instanz
 * wird separat über CONTENT_PATH gewählt.
 */
final class TemplateRootFeatureTest extends FeatureTestCase
{
    private const OTHER = 'vorlagen/andere-wurzel';
    private const MARKER = 'MARKER-ABWEICHENDE-WURZEL';
    private const TEST_ROUTE = '/pruef-route';

    protected function setUp(): void
    {
        parent::setUp();
        rename($this->templateRoot(), $this->otherRoot());
        $this->copyDemoContent();
    }

    public function testBuildAndHttpUseTheSelectedTemplateRoot(): void
    {
        self::assertDirectoryDoesNotExist($this->templateRoot());
        $this->addTestRoute();
        $this->addLangSelectMarker();

        $tester = $this->buildSite($this->overrides());

        $display = $tester->getDisplay();
        self::assertSame(0, $tester->getStatusCode(), $display);
        $html = $this->root . '/var/cache/html';
        self::assertFileExists($html . '/cv-public.de.html');
        self::assertFileEquals(
            $this->otherRoot() . '/build/assets/js/cv/tag-breite.js',
            $this->root . '/public/js/cv/tag-breite.js'
        );
        self::assertFileEquals(
            $this->projectRoot()
                . '/src/resources/assets/js/contact-keep.js',
            $this->root . '/public/js/contact-keep.js'
        );

        $config = $this->root . '/var/config/config.json';
        $compiled = json_decode(
            (string) file_get_contents($config),
            true
        );
        self::assertSame(
            self::OTHER,
            $compiled['values']['TEMPLATE_PATH']
        );

        $route = $this->get(self::TEST_ROUTE . '?lang=de');
        self::assertSame(200, $route->getStatusCode());
        self::assertSame(
            file_get_contents($html . '/home/de/index.html'),
            (string) $route->getBody()
        );

        // Ohne auflösbare Sprache rendert LangMiddleware die Sprachwahl
        // zur Laufzeit mit Twig aus templates/ der gewählten Wurzel.
        $select = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/')
                ->withHeader('Accept-Language', 'fr-FR,fr;q=0.9')
        );
        self::assertSame(300, $select->getStatusCode());
        self::assertStringContainsString(
            self::MARKER,
            (string) $select->getBody()
        );
        $fragment = $html . '/lang-select-message.html';
        self::assertStringNotContainsString(
            self::MARKER,
            (string) file_get_contents($fragment)
        );
    }

    public function testSetupCopiesDemoFromSelectedTemplateRoot(): void
    {
        $tester = new CommandTester(
            new SetupCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'action' => 'sample-content',
            '--overrides' => json_encode(
                ['TEMPLATE_PATH' => self::OTHER]
            ),
        ]);

        self::assertSame(0, $exitCode, $tester->getDisplay());
        self::assertFileEquals(
            $this->otherRoot() . '/fixtures/lebenslauf/daten-demo.yaml',
            $this->root . '/.local/content/lebenslauf/daten-demo.yaml'
        );
    }

    public function testSiteBuildFailsForMissingTemplateRoot(): void
    {
        $overrides = $this->overrides();
        $overrides['TEMPLATE_PATH'] = 'vorlagen/fehlt';

        $tester = $this->buildSite($overrides);

        self::assertSame(1, $tester->getStatusCode());
        $display = $tester->getDisplay();
        self::assertStringContainsString('TEMPLATE_PATH', $display);
        self::assertStringContainsString(
            $this->root . '/vorlagen/fehlt',
            $display
        );
    }

    public function testSiteBuildFailsForMissingStaticFile(): void
    {
        $source = $this->otherRoot()
            . '/build/assets/js/cv/tag-breite.js';
        unlink($source);

        $tester = $this->buildSite($this->overrides());

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            'Statische Datei fehlt: ' . $source,
            $tester->getDisplay()
        );
    }

    /** @param array<string, string> $overrides */
    private function buildSite(array $overrides): CommandTester
    {
        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
            '--overrides' => json_encode($overrides),
        ]);
        return $tester;
    }

    /** @return array<string, string> */
    private function overrides(): array
    {
        return [
            'TEMPLATE_PATH' => self::OTHER,
            'CONTENT_PATH' => self::OTHER . '/fixtures',
        ];
    }

    private function get(string $uri): ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', $uri);
        return $this->app()->handle($request);
    }

    private function otherRoot(): string
    {
        return $this->root . '/' . self::OTHER;
    }

    private function copyDemoContent(): void
    {
        foreach (['blog', 'home', 'lebenslauf'] as $dir) {
            $this->copyDir(
                $this->projectTemplateRoot() . '/fixtures/' . $dir,
                $this->otherRoot() . '/fixtures/' . $dir
            );
        }
        $this->copyDir(
            $this->projectTemplateRoot() . '/contact',
            $this->otherRoot() . '/contact'
        );
    }

    private function addTestRoute(): void
    {
        $path = $this->otherRoot() . '/build/site.yaml';
        file_put_contents(
            $path,
            (string) file_get_contents($path)
                . '  - path: ' . self::TEST_ROUTE . "\n"
                . "    artifact: home/{lang}/index.html\n"
        );
    }

    private function addLangSelectMarker(): void
    {
        $path = $this->otherRoot()
            . '/templates/lang-select.html.twig';
        $twig = (string) file_get_contents($path);
        file_put_contents(
            $path,
            str_replace(
                '{% block content %}',
                '{% block content %}<!-- ' . self::MARKER . ' -->',
                $twig
            )
        );
    }
}
