<?php

declare(strict_types=1);

use Slim\Psr7\Factory\ServerRequestFactory;

final class LangResolutionFeatureTest extends FeatureTestCase
{
    public function testLangSelectWhenHeaderExplicitlyUnsupported(): void
    {
        $app = $this->app();

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withHeader('Accept-Language', 'fr-FR,fr;q=0.9');
        $response = $app->handle($request);

        $this->assertSame(300, $response->getStatusCode());
    }

    public function testQueryLangWinsOverUnsupportedHeader(): void
    {
        $app = $this->app();
        $htmlPath = $this->root . '/var/cache/html/start/de/index.html';
        file_put_contents($htmlPath, '<h1>Startseite</h1>');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/?lang=de')
            ->withHeader('Accept-Language', 'fr-FR,fr;q=0.9');
        $response = $app->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Startseite', (string) $response->getBody());
    }

    public function testUnsupportedQueryLangFallsBackToSupportedHeader(): void
    {
        $app = $this->app();
        $htmlPath = $this->root . '/var/cache/html/start/en/index.html';
        file_put_contents($htmlPath, '<h1>Home</h1>');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/?lang=fr')
            ->withHeader('Accept-Language', 'en-GB,en;q=0.9');
        $response = $app->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(
            'Home',
            (string) $response->getBody()
        );
    }

    public function testLangSelectLinksReencodeQueryValuesConsistentlyWithPhpParsing(): void
    {
        $app = $this->app();

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/?q=hallo+welt')
            ->withHeader('Accept-Language', 'fr-FR,fr;q=0.9');
        $response = $app->handle($request);
        $body = (string) $response->getBody();

        $this->assertSame(300, $response->getStatusCode());
        preg_match('/href="([^"]*lang=de[^"]*)"/', $body, $matches);
        $this->assertNotEmpty($matches, 'Sprachauswahl-Link mit lang=de nicht gefunden: ' . $body);
        $href = html_entity_decode($matches[1]);

        $this->assertStringContainsString('q=hallo%20welt', $href);
        $this->assertStringNotContainsString('q=hallo%2Bwelt', $href);
    }
}
