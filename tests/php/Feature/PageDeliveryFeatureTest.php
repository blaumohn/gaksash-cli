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

    public function testSiteDefinitionControlsRouteAndPrivateArtifact(): void
    {
        $path = $this->root . '/vorlagen/karriere/build/site.yaml';
        file_put_contents($path, <<<'YAML'
            pages:
              - path: /profil
                artifact: profil-{lang}.html
                private_artifact: profil-{profile}-{lang}.html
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

    public function testDeliversPrivatePageAfterBuild(): void
    {
        $this->buildDemoSite();
        $token = $this->buildTokenService()->add('demo', null);
        $app = $this->app();

        foreach (['', '&profile=demo'] as $profile) {
            $url = '/cv?lang=de&token=' . urlencode($token) . $profile;
            $response = $this->get($app, $url);
            self::assertSame(200, $response->getStatusCode(), $url);
            $this->assertArtifactBody('cv-private-demo.de.html', $response);
        }
        $public = $this->get($app, '/cv?lang=de');
        self::assertSame(200, $public->getStatusCode());
        $this->assertArtifactBody('cv-public.de.html', $public);
    }

    public function testAcceptsTokenRecordInPreviousFormat(): void
    {
        copy(
            __DIR__ . '/fixtures/tokens/demo.json',
            $this->root . '/var/state/tokens/demo.json'
        );
        $file = 'cv-private-demo.de.html';
        file_put_contents($this->root . self::CACHE . $file, '<h1>P</h1>');
        $token = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

        $response = $this->get(
            $this->app(),
            '/cv?lang=de&token=' . $token
        );

        self::assertSame(200, $response->getStatusCode());
        $this->assertArtifactBody($file, $response);
    }

    public function testTemplatePageWithOwnPrivateArtifact(): void
    {
        $path = $this->root . '/vorlagen/karriere/build/site.yaml';
        file_put_contents($path, <<<'YAML'
            pages:
              - path: /angebot
                artifact: angebot/{lang}.html
                private_artifact: angebot/privat/{profile}.{lang}.html
            YAML);
        $dir = $this->root . self::CACHE . 'angebot/privat';
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/kunde.de.html', '<h1>Angebot</h1>');
        $token = $this->buildTokenService()->add('kunde', null);

        $response = $this->get(
            $this->app(),
            '/angebot?lang=de&token=' . urlencode($token)
        );

        self::assertSame(200, $response->getStatusCode());
        $this->assertArtifactBody('angebot/privat/kunde.de.html', $response);
        foreach (['src', 'scripts', 'bin'] as $top) {
            $this->assertNotNamedIn(
                $this->projectRoot() . '/' . $top,
                'angebot/privat'
            );
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function invalidProfileUrls(): iterable
    {
        yield 'Leerzeichen im Profil der Anfrage' => [
            '&profile=a%20b',
            ['a b'],
        ];
        yield 'Pfad im Profil der Anfrage' => [
            '&profile=../tokens/demo',
            ['demo'],
        ];
        yield 'Profil aus der Token-Ablage' => ['', ['a b']];
    }

    /** @param list<string> $records Profile mit Token-Datensatz */
    #[DataProvider('invalidProfileUrls')]
    public function testRejectsProfileOutsideNameRule(
        string $profile,
        array $records
    ): void {
        foreach ($records as $record) {
            copy(
                __DIR__ . '/fixtures/tokens/demo.json',
                $this->root . "/var/state/tokens/{$record}.json"
            );
            file_put_contents(
                $this->root . self::CACHE . "cv-private-{$record}.de.html",
                '<h1>Privat</h1>'
            );
        }

        $response = $this->get(
            $this->app(),
            '/cv?lang=de&token=a1b2c3d4e5f60718293a4b5c6d7e8f90' . $profile
        );

        self::assertSame(403, $response->getStatusCode());
        $this->assertArtifactBody('error-token-invalid.de.html', $response);
    }

    public function testProfileWithDotKeepsPrivatePage(): void
    {
        $token = $this->buildTokenService()->add('a.b', null);
        $file = 'cv-private-a.b.de.html';
        file_put_contents($this->root . self::CACHE . $file, '<h1>P</h1>');
        $app = $this->app();

        foreach (['', '&profile=a.b'] as $profile) {
            $url = '/cv?lang=de&token=' . urlencode($token) . $profile;
            $response = $this->get($app, $url);
            self::assertSame(200, $response->getStatusCode(), $url);
            $this->assertArtifactBody($file, $response);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function dottedProfiles(): iterable
    {
        yield 'zwei Punkte' => ['a..b'];
        yield 'Punkt am Ende' => ['max.'];
    }

    #[DataProvider('dottedProfiles')]
    public function testDottedProfileKeepsPrivatePage(string $name): void
    {
        $token = $this->buildTokenService()->add($name, null);
        $file = "cv-private-{$name}.de.html";
        file_put_contents($this->root . self::CACHE . $file, '<h1>P</h1>');
        $app = $this->app();

        foreach (['', '&profile=' . urlencode($name)] as $profile) {
            $url = '/cv?lang=de&token=' . urlencode($token) . $profile;
            $response = $this->get($app, $url);
            self::assertSame(200, $response->getStatusCode(), $url);
            $this->assertArtifactBody($file, $response);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function rejectedSiteFiles(): iterable
    {
        yield 'token_view' => [
            "    artifact: cv-public.{lang}.html\n    token_view: true\n",
            ['pages[0]', 'token_view', 'private_artifact'],
        ];
        yield 'ohne {profile}' => [
            "    artifact: cv-public.{lang}.html\n"
                . "    private_artifact: cv-privat.{lang}.html\n",
            ['pages[0]', 'private_artifact', '{profile}'],
        ];
        yield 'ohne {lang}' => [
            "    artifact: cv-public.{lang}.html\n"
                . "    private_artifact: cv-privat-{profile}.html\n",
            ['pages[0]', 'private_artifact', '{lang}'],
        ];
    }

    /** @param list<string> $parts */
    #[DataProvider('rejectedSiteFiles')]
    public function testInvalidTokenPageStopsStartAndBuild(
        string $entry,
        array $parts
    ): void {
        file_put_contents(
            $this->root . '/vorlagen/karriere/build/site.yaml',
            "pages:\n  - path: /cv\n" . $entry
        );
        try {
            $this->app();
            self::fail('Start ohne Abbruch');
        } catch (RuntimeException $e) {
            foreach ($parts as $part) {
                self::assertStringContainsString($part, $e->getMessage());
            }
        }

        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        self::assertNotSame(0, $exitCode);
        foreach ($parts as $part) {
            self::assertStringContainsString($part, $tester->getDisplay());
        }
    }

    private function assertNotNamedIn(string $dir, string $name): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $dir,
                FilesystemIterator::SKIP_DOTS
            )
        );
        foreach ($files as $file) {
            self::assertStringNotContainsString(
                $name,
                (string) file_get_contents($file->getPathname()),
                $file->getPathname()
            );
        }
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
