<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Yaml\Yaml;

final class ErrorHandlerFeatureTest extends FeatureTestCase
{
    public function testUnknownRouteReturnsLocalizedNotFoundWithNavigation(): void
    {
        $app = $this->app();

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/cd?lang=es');
        $response = $app->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('No encontrado', $body);
        $this->assertStringNotContainsString('Serverfehler', $body);
    }

    public function testUnknownRouteResolvesLangFromAcceptHeaderHeader(): void
    {
        $app = $this->app();

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/cd')
            ->withHeader('Accept-Language', 'es-ES,es;q=0.9');
        $response = $app->handle($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('No encontrado', (string) $response->getBody());
    }

    #[DataProvider('langOrders')]
    public function testUnknownRouteWithoutLangUsesFirstContentLang(
        string $languages,
        string $title,
        string $otherTitle
    ): void {
        $this->setContentLangs($languages);

        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/cd')
        );

        self::assertSame(404, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString($title, $body);
        self::assertStringNotContainsString($otherTitle, $body);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function langOrders(): iterable
    {
        $de = 'Nicht gefunden';
        $es = 'No encontrado';
        yield 'de zuerst' => ['de,es', $de, $es];
        yield 'es zuerst' => ['es,de', $es, $de];
    }

    public function testLangAttributeSelectsErrorPageLanguage(): void
    {
        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/cd')
                ->withAttribute('lang', 'es')
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString(
            'No encontrado',
            (string) $response->getBody()
        );
    }

    #[DataProvider('emptyContentLangs')]
    public function testAppDoesNotStartWithoutLanguage(
        string $languages,
        bool $withContact
    ): void {
        $this->setContentLangs($languages);
        if (!$withContact) {
            $this->removeContactModule();
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Konfiguration ungültig: CONTENT_LANGS'
        );

        $this->app();
    }

    /** @return iterable<string, array{string, bool}> */
    public static function emptyContentLangs(): iterable
    {
        yield 'leer, mit Kontakt' => ['', true];
        yield 'leer, ohne Kontakt' => ['', false];
        yield 'nur Trenner, mit Kontakt' => [' , ,', true];
        yield 'nur Trenner, ohne Kontakt' => [' , ,', false];
    }

    #[DataProvider('langsWithoutTexts')]
    public function testAppDoesNotStartWithLanguageWithoutTexts(
        string $languages
    ): void {
        $this->setContentLangs($languages);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Fehlertexte: Sprache fr fehlt in '
                . 'App\Http\Lang\ErrorTexts.'
        );

        $this->app();
    }

    /** @return iterable<string, array{string}> */
    public static function langsWithoutTexts(): iterable
    {
        yield 'nur fr' => ['fr'];
        yield 'fr nach de' => ['de,fr'];
    }

    public function testAppStartsWithAllLanguagesOfTheTable(): void
    {
        $this->setContentLangs('de,en,es,pt');

        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/cd?lang=es')
        );

        self::assertSame(404, $response->getStatusCode());
    }

    private function setContentLangs(string $languages): void
    {
        $path = $this->root . '/var/config/config.json';
        $config = json_decode(
            (string) file_get_contents($path),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $config['values']['CONTENT_LANGS'] = $languages;
        file_put_contents(
            $path,
            json_encode($config, JSON_THROW_ON_ERROR)
        );
    }

    private function removeContactModule(): void
    {
        $path = $this->templateRoot() . '/build/site.yaml';
        $site = Yaml::parseFile($path);
        self::assertArrayHasKey('modules', $site);
        unset($site['modules']);
        file_put_contents($path, Yaml::dump($site, 4));
    }
}
