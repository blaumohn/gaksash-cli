<?php

declare(strict_types=1);

use App\Http\AppContext;
use App\Http\ConfigCompiled;
use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactMessages;
use App\Http\ErrorHandler;
use App\Http\Lang\ErrorTexts;
use App\Http\Storage\StorageException;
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

    /** @param list<string> $langs */
    #[DataProvider('langOrders')]
    public function testUnknownRouteWithoutLangShowsAllLangs(
        string $languages,
        array $langs
    ): void {
        $this->setContentLangs($languages);

        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/cd')
        );

        $this->assertAllLangsErrorPage(
            $response,
            404,
            $langs,
            'not_found_title',
            'not_found',
            true
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function langOrders(): iterable
    {
        yield 'de zuerst' => ['de,es', ['de', 'es']];
        yield 'es zuerst' => ['es,de', ['es', 'de']];
    }

    #[DataProvider('unsupportedLangRequests')]
    public function testUnsupportedLangGetsPageWithoutLang(
        string $uri,
        string $acceptLanguage
    ): void {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', $uri);
        if ($acceptLanguage !== '') {
            $request = $request->withHeader(
                'Accept-Language',
                $acceptLanguage
            );
        }

        $this->assertAllLangsErrorPage(
            $this->app()->handle($request),
            404,
            ['de', 'es'],
            'not_found_title',
            'not_found',
            true
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsupportedLangRequests(): iterable
    {
        yield 'lang=fr' => ['/cd?lang=fr', ''];
        yield 'Accept-Language fr' => ['/cd', 'fr-FR,fr;q=0.9'];
    }

    public function testNotFoundWithoutLangNeedsNoErrorFragments(): void
    {
        $files = glob(
            $this->root . '/var/cache/html/error-not-found.*.html'
        ) ?: [];
        self::assertCount(2, $files);
        foreach ($files as $file) {
            unlink($file);
        }

        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/cd')
        );

        $this->assertAllLangsErrorPage(
            $response,
            404,
            ['de', 'es'],
            'not_found_title',
            'not_found',
            true
        );
    }

    public function testMissingAllLangsTemplateUsesMinimalPage(): void
    {
        unlink(
            $this->templateRoot()
                . '/templates/error-all-langs.html.twig'
        );

        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/cd')
        );

        $this->assertAllLangsErrorPage(
            $response,
            404,
            ['de', 'es'],
            'not_found_title',
            'not_found',
            false
        );
    }

    /** @param class-string<Throwable> $class */
    #[DataProvider('serverErrors')]
    public function testServerErrorWithoutLangShowsAllLangs(
        string $class,
        string $messageKey
    ): void {
        $response = $this->handleError(
            new $class('Boom <b>84522</b>'),
            false
        );

        $this->assertAllLangsErrorPage(
            $response,
            500,
            ['de', 'es'],
            'title',
            $messageKey,
            true
        );
        self::assertStringNotContainsString(
            '84522',
            (string) $response->getBody()
        );
    }

    /** @return iterable<string, array{class-string<Throwable>, string}> */
    public static function serverErrors(): iterable
    {
        yield 'allgemein' => [RuntimeException::class, 'generic'];
        yield 'Speicher' => [StorageException::class, 'storage'];
    }

    public function testServerErrorWithoutLangShowsDetailOnce(): void
    {
        $response = $this->handleError(
            new RuntimeException('Boom <b>84522</b>'),
            true
        );

        $xpath = $this->assertAllLangsErrorPage(
            $response,
            500,
            ['de', 'es'],
            'title',
            'generic',
            true
        );
        $detail = $this->single($xpath, '//p[@data-error-detail]');
        self::assertSame(
            'Boom <b>84522</b>',
            trim($detail->textContent)
        );
        $body = (string) $response->getBody();
        self::assertSame(1, substr_count($body, '84522'));
        self::assertStringNotContainsString('<b>', $body);
    }

    public function testMissingLangSelectAnswersPageWithoutLang(): void
    {
        unlink(
            $this->root . '/var/cache/html/lang-select-message.html'
        );

        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/')
        );

        $this->assertAllLangsErrorPage(
            $response,
            500,
            ['de', 'es'],
            'title',
            'generic',
            true
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function recognizedLangs(): iterable
    {
        yield 'lang=es' => ['es', 'query'];
        yield 'Accept-Language es' => ['es', 'header'];
        yield 'Attribut es' => ['es', 'attribute'];
        yield 'lang=de' => ['de', 'query'];
        yield 'Accept-Language de' => ['de', 'header'];
        yield 'Attribut de' => ['de', 'attribute'];
    }

    #[DataProvider('recognizedLangs')]
    public function testNotFoundWithLangShowsTemplatePage(
        string $lang,
        string $source
    ): void {
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            $source === 'query' ? "/cd?lang={$lang}" : '/cd'
        );
        if ($source === 'header') {
            $request = $request->withHeader('Accept-Language', $lang);
        }
        if ($source === 'attribute') {
            $request = $request->withAttribute('lang', $lang);
        }

        $response = $this->app()->handle($request);

        self::assertSame(404, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->root
                . "/var/cache/html/error-not-found.{$lang}.html",
            (string) $response->getBody()
        );
        $other = $lang === 'de' ? 'es' : 'de';
        self::assertStringNotContainsString(
            ErrorTexts::text('not_found_title', $other),
            (string) $response->getBody()
        );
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
        $xpath = $this->xpath($response);
        $html = $this->single($xpath, '/html');
        self::assertSame($lang, $html->getAttribute('lang'));
        self::assertSame(
            ErrorTexts::text('title', $lang),
            trim($this->single($xpath, '//main//h1')->textContent)
        );
        self::assertStringStartsWith(
            ErrorTexts::text('generic', $lang),
            trim($this->single($xpath, '//main//p')->textContent)
        );
        $other = $lang === 'de' ? 'es' : 'de';
        self::assertStringNotContainsString(
            ErrorTexts::text('generic', $other),
            (string) $response->getBody()
        );
    }

    #[DataProvider('pageLangs')]
    public function testRateLimitPageShowsMessage(string $lang): void
    {
        $app = $this->app();
        $server = ['REMOTE_ADDR' => '203.0.113.70'];
        for ($i = 1; $i <= 21; $i++) {
            $response = $app->handle(
                (new ServerRequestFactory())->createServerRequest(
                    'GET',
                    "/contact?lang={$lang}",
                    $server
                )
            );
        }

        self::assertSame(429, $response->getStatusCode());
        $form = ContactForm::load($this->templateRoot(), $this->root);
        $messages = ContactMessages::load(
            $this->templateRoot(),
            $this->root,
            $form,
            ['de', 'es']
        );
        $xpath = $this->xpath($response);
        self::assertSame(
            $messages->text('rate_limited_title', $lang),
            trim($this->single($xpath, '//main//h1')->textContent)
        );
        self::assertSame(
            $messages->text('rate_limited_text', $lang),
            trim($this->single($xpath, '//main//p')->textContent)
        );
    }

    /**
     * Ohne erkannte Sprache (en-US bei de,es) trägt html lang="mul",
     * nie die erste Sprache aus CONTENT_LANGS.
     */
    #[DataProvider('neutralPages')]
    public function testWithoutRecognizedLangHtmlIsMul(
        string $uri,
        int $status
    ): void {
        $this->setContentLangs('de,es');

        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', $uri)
                ->withHeader('Accept-Language', 'en-US,en;q=0.9')
        );

        self::assertSame($status, $response->getStatusCode());
        $html = $this->single($this->xpath($response), '/html');
        self::assertSame('mul', $html->getAttribute('lang'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function neutralPages(): iterable
    {
        yield 'Sprachauswahl' => ['/', 300];
        yield 'unbekannter Weg' => ['/cd', 404];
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
        self::assertSame('mul', $html->getAttribute('lang'));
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

    private function handleError(
        Throwable $exception,
        bool $details
    ): ResponseInterface {
        $context = AppContext::fromConfig(
            new ConfigCompiled($this->root),
            $this->root,
            dirname($this->root),
            ''
        );
        return (new ErrorHandler($context))(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/'),
            $exception,
            $details,
            false,
            false
        );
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
