<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\Command\SetupCommand;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Die Testvorlage liegt ausschließlich unter einer abweichenden, per
 * TEMPLATE_PATH gewählten Wurzel. Die Inhalte der Testinstanz wählt
 * CONTENT_PATH getrennt davon.
 */
final class TemplateRootFeatureTest extends FeatureTestCase
{
    private const OTHER = 'vorlagen/andere-wurzel';
    /** Inhalt getrennt von der Vorlagenwurzel. */
    private const CONTENT = 'inhalt';
    private const MARKER = 'MARKER-ABWEICHENDE-WURZEL';
    private const TEST_ROUTE = '/pruef-route';

    protected function setUp(): void
    {
        parent::setUp();
        rename(
            $this->root . '/' . self::CONTENT_PATH,
            $this->root . '/' . self::CONTENT
        );
        mkdir(dirname($this->otherRoot()), 0775, true);
        rename($this->templateRoot(), $this->otherRoot());
    }

    public function testBuildAndHttpUseTheSelectedTemplateRoot(): void
    {
        self::assertDirectoryDoesNotExist($this->templateRoot());
        $this->addTestRoute();
        $this->addLangSelectMarker();

        $html = $this->root . '/var/cache/html';
        unlink($html . '/start/de/index.html');

        $tester = $this->buildSite($this->overrides());

        $display = $tester->getDisplay();
        self::assertSame(0, $tester->getStatusCode(), $display);
        self::assertFileExists($html . '/start/de/index.html');
        self::assertFileEquals(
            $this->otherRoot() . '/build/assets/static/robots.txt',
            $this->root . '/public/robots.txt'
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
            file_get_contents($html . '/start/de/index.html'),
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
        // Beispielinhalt unter fixtures/ der gewählten Wurzel.
        $demo = $this->otherRoot() . '/fixtures/start.yaml';
        mkdir(dirname($demo), 0775, true);
        copy(
            $this->root . '/' . self::CONTENT . '/start.yaml',
            $demo
        );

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
            $demo,
            $this->root . '/.local/content/start.yaml'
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
            . '/build/assets/static/robots.txt';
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
            'CONTENT_PATH' => self::CONTENT,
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

    private function addTestRoute(): void
    {
        $path = $this->otherRoot() . '/build/site.yaml';
        file_put_contents(
            $path,
            (string) file_get_contents($path)
                . '  - path: ' . self::TEST_ROUTE . "\n"
                . "    artifact: start/{lang}/index.html\n"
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
