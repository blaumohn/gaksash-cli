<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\ConfigValues;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;
use Vorlage\Karriere\Site\ContactContentRenderer;

/** Kontakt-Wege aus dem Eintrag modules der Site-Definition. */
final class ContactRouteFeatureTest extends FeatureTestCase
{
    private const SITE_FILE = '/vorlagen/karriere/build/site.yaml';
    private const CONTACT_DIR = '/vorlagen/karriere/contact';

    protected function setUp(): void
    {
        parent::setUp();
        $this->copyDir(
            $this->projectRoot() . self::CONTACT_DIR,
            $this->root . self::CONTACT_DIR
        );
        $config = new ConfigValues([
            'CONTENT_LANGS' => 'de,es',
            'CONTENT_PATH' => 'vorlagen/karriere/fixtures',
            'APP_BASE_PATH' => '/',
        ]);
        (new ContactContentRenderer(
            $config,
            $this->root,
            $this->templateRoot()
        ))->render(new NullOutput());
    }

    public function testWithoutModulesThereIsNoContactRoute(): void
    {
        $this->writeModules(null);
        $app = $this->app();

        foreach (['GET', 'POST'] as $method) {
            $response = $this->request(
                $app,
                $method,
                '/contact?lang=de'
            );
            self::assertSame(404, $response->getStatusCode(), $method);
        }
    }

    public function testDeclaredPathServesContactForm(): void
    {
        $this->writeModules([
            ['module' => 'contact', 'path' => '/kontakt'],
        ]);
        $app = $this->app();

        $this->assertContactForm(
            $this->request($app, 'GET', '/kontakt?lang=de')
        );
        $old = $this->request($app, 'GET', '/contact?lang=de');
        self::assertSame(404, $old->getStatusCode());

        $parser = $app->getRouteCollector()->getRouteParser();
        self::assertSame('/kontakt', $parser->urlFor('contact.form'));
        self::assertSame('/kontakt', $parser->urlFor('contact.submit'));
    }

    public function testRouteNamesKeepKarrierePath(): void
    {
        $parser = $this->app()->getRouteCollector()->getRouteParser();

        self::assertSame('/contact', $parser->urlFor('contact.form'));
        self::assertSame('/contact', $parser->urlFor('contact.submit'));
    }

    public function testContactPathBelowSlugPage(): void
    {
        $this->buildDemoSite();
        $this->writeModules([
            ['module' => 'contact', 'path' => '/blog/kontakt'],
        ]);
        $app = $this->app();

        $this->assertContactForm(
            $this->request($app, 'GET', '/blog/kontakt?lang=de')
        );
        $post = $this->request(
            $app,
            'GET',
            '/blog/beispiel-beitrag-eins?lang=de'
        );
        self::assertSame(200, $post->getStatusCode());
        self::assertSame(
            file_get_contents(
                $this->root . '/var/cache/html/blog/de/'
                    . 'beispiel-beitrag-eins.html'
            ),
            (string) $post->getBody()
        );
    }

    /** @param list<array{module: string, path: string}>|null $modules */
    private function writeModules(?array $modules): void
    {
        $path = $this->root . self::SITE_FILE;
        $site = Yaml::parseFile($path);
        unset($site['modules']);
        if ($modules !== null) {
            $site['modules'] = $modules;
        }
        file_put_contents($path, Yaml::dump($site, 4));
    }

    private function buildDemoSite(): void
    {
        foreach (['blog', 'home', 'lebenslauf'] as $dir) {
            $path = '/vorlagen/karriere/fixtures/' . $dir;
            $this->copyDir(
                $this->projectRoot() . $path,
                $this->root . $path
            );
        }
        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        self::assertSame(0, $exitCode, $tester->getDisplay());
    }

    private function assertContactForm(
        ResponseInterface $response
    ): void {
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(
            '/captcha.png?id=',
            (string) $response->getBody()
        );
    }

    private function request(
        App $app,
        string $method,
        string $url
    ): ResponseInterface {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $url);
        return $app->handle($request);
    }
}
