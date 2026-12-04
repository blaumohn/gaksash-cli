<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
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

    /** @return iterable<string, array{string}> */
    public static function pageLangs(): iterable
    {
        yield 'de' => ['de'];
        yield 'es' => ['es'];
    }

    #[DataProvider('pageLangs')]
    public function testServerErrorPageCarriesRequestLanguage(
        string $lang
    ): void {
        $app = $this->app();
        $app->get('/boom', static function (): never {
            throw new RuntimeException('Boom 84523');
        });

        $response = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', "/boom?lang={$lang}")
        );

        self::assertSame(500, $response->getStatusCode());
        $html = $this->single($this->xpath($response), '/html');
        self::assertSame($lang, $html->getAttribute('lang'));
    }

    public function testLangSelectHasNoLangAndMarksEachParagraph(): void
    {
        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/')
        );

        self::assertSame(300, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $html = $this->single($xpath, '/html');
        self::assertFalse($html->hasAttribute('lang'));
        $h1 = $this->single($xpath, '//main//h1');
        self::assertFalse($h1->hasAttribute('lang'));
        $langs = [];
        foreach ($xpath->query('//main//p') ?: [] as $p) {
            self::assertInstanceOf(DOMElement::class, $p);
            self::assertTrue($p->hasAttribute('lang'), $p->textContent);
            $langs[] = $p->getAttribute('lang');
        }
        self::assertSame(['de', 'es'], $langs);
    }

    private function single(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        return $node;
    }

    private function xpath(ResponseInterface $response): DOMXPath
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8">' . (string) $response->getBody()
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($doc);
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
