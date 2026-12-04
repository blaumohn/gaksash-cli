<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Tester\CommandTester;

final class PageDeliveryFeatureTest extends FeatureTestCase
{
    private const CACHE = '/var/cache/html/';

    public function testDeliversBuiltPagesByteForByte(): void
    {
        $this->buildDemoSite();
        $app = $this->app();
        $pages = [
            '/' => 'home/de/index.html',
            '/cv' => 'cv-public.de.html',
            '/blog' => 'blog/de/index.html',
            '/blog/beispiel-beitrag-eins' =>
                'blog/de/beispiel-beitrag-eins.html',
        ];

        foreach ($pages as $path => $artifact) {
            $response = $this->get($app, $path . '?lang=de');
            self::assertSame(200, $response->getStatusCode(), $path);
            $this->assertArtifactBody($artifact, $response);
        }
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
        $contact = '/vorlagen/karriere/contact';
        $this->copyDir(
            $this->projectRoot() . $contact,
            $this->root . $contact
        );

        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        self::assertSame(0, $exitCode, $tester->getDisplay());
    }

    #[DataProvider('missingPageUrls')]
    public function testMissingPagesReturnNotFound(string $url): void
    {
        $response = $this->get($this->app(), $url);

        self::assertSame(404, $response->getStatusCode());
        $this->assertArtifactBody('error-not-found.de.html', $response);
    }

    public static function missingPageUrls(): iterable
    {
        yield 'unbekannter Pfad' => ['/gibt-es-nicht?lang=de'];
        yield 'fehlendes Artefakt' => ['/blog/fehlt?lang=de'];
        yield 'Punkt im Slug' => ['/blog/a.b?lang=de'];
    }

    public function testInvalidSlugWithoutLangShowsAllLangs(): void
    {
        $response = $this->get($this->app(), '/blog/a.b');

        $this->assertAllLangsErrorPage(
            $response,
            404,
            ['de', 'es'],
            'not_found_title',
            'not_found',
            true
        );
    }

    public function testRejectsSlugWithExclamationMark(): void
    {
        $blog = $this->root . self::CACHE . 'blog/de';
        mkdir($blog, 0775, true);
        file_put_contents(
            $blog . '/beispiel-beitrag-eins.html',
            '<h1>Blogbeitrag</h1>'
        );
        $response = $this->get(
            $this->app(),
            '/blog/beispiel-beitrag-eins!?lang=de'
        );

        self::assertSame(404, $response->getStatusCode());
        $this->assertArtifactBody('error-not-found.de.html', $response);
    }

    public function testRejectsInvalidAndExpiredTokens(): void
    {
        $expired = $this->buildTokenService()->add('entw', time() - 10);
        $app = $this->app();

        foreach (['falsch', $expired] as $token) {
            $url = '/cv?lang=de&token=' . urlencode($token);
            $response = $this->get($app, $url);
            self::assertSame(403, $response->getStatusCode());
            $this->assertArtifactBody(
                'error-token-invalid.de.html',
                $response
            );
        }
    }

    public function testMissingPrivatePageWithValidToken(): void
    {
        $token = $this->buildTokenService()->add('entw', null);
        $url = '/cv?lang=de&profile=entw&token=' . urlencode($token);
        $response = $this->get($this->app(), $url);

        self::assertSame(404, $response->getStatusCode());
        $this->assertArtifactBody('error-not-found.de.html', $response);
    }

    public function testSiteDefinitionControlsRouteAndTokenView(): void
    {
        $path = $this->root . '/vorlagen/karriere/build/site.yaml';
        file_put_contents($path, <<<'YAML'
            pages:
              - path: /profil
                artifact: profil-{lang}.html
                token_view: true
              - path: /oeffentlich
                artifact: profil-{lang}.html
            YAML);
        $file = 'profil-de.html';
        file_put_contents(
            $this->root . self::CACHE . $file,
            '<h1>Profil</h1>'
        );
        $app = $this->app();

        $public = $this->get($app, '/oeffentlich?lang=de&token=falsch');
        self::assertSame(200, $public->getStatusCode());
        $this->assertArtifactBody($file, $public);

        $profile = $this->get($app, '/profil?lang=de&token=');
        self::assertSame(200, $profile->getStatusCode());
        $this->assertArtifactBody($file, $profile);

        $denied = $this->get($app, '/profil?lang=de&token=falsch');
        self::assertSame(403, $denied->getStatusCode());
        $this->assertArtifactBody(
            'error-token-invalid.de.html',
            $denied
        );
        $oldPage = $this->get($app, '/cv?lang=de');
        self::assertSame(404, $oldPage->getStatusCode());
    }

    private function get(App $app, string $url): ResponseInterface
    {
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest('GET', $url);
        return $app->handle($request);
    }

    private function assertArtifactBody(
        string $artifact,
        ResponseInterface $response
    ): void {
        $path = $this->root . self::CACHE . $artifact;
        self::assertFileExists($path);
        self::assertSame(
            file_get_contents($path),
            (string) $response->getBody(),
            $artifact
        );
    }
}
