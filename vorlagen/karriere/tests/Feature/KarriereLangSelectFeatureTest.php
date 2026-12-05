<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Sprachauswahl der Karriere-Vorlage: Die Meldung aus ihrem
 * LangSelectRenderer hat eine Überschrift ohne lang und je Sprache
 * einen Absatz mit lang.
 */
final class KarriereLangSelectFeatureTest extends FeatureTestCase
{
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
}
