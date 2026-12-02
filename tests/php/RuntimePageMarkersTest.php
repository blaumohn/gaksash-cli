<?php

declare(strict_types=1);

use App\Http\View\RuntimePageMarkers;
use PHPUnit\Framework\TestCase;

/**
 * Marker-Klasse der Laufzeitseiten gegen die echten Dateien aus
 * tests/php/Feature/fixtures/runtime-html/; Rücklesen per DOMXPath.
 */
final class RuntimePageMarkersTest extends TestCase
{
    private const LANGS = ['de', 'es'];

    public function testFixturesHaveNoProblems(): void
    {
        self::assertSame([], RuntimePageMarkers::langSelectProblems(
            $this->fixture('lang-select'),
            self::LANGS
        ));
        self::assertSame([], RuntimePageMarkers::errorProblems(
            $this->fixture('error')
        ));
    }

    public function testFillLangSelectSetsHrefs(): void
    {
        $hrefs = [
            'de' => '?q=%3C%22%26&x=a+b&lang=de',
            'es' => '?q=%3C%22%26&x=a+b&lang=es',
        ];

        $xpath = $this->xpath(RuntimePageMarkers::fillLangSelect(
            $this->fixture('lang-select'),
            $hrefs
        ));

        foreach ($hrefs as $lang => $href) {
            $links = $xpath->query("//a[@data-lang-select='{$lang}']");
            self::assertSame(1, $links->length);
            $link = $links->item(0);
            self::assertInstanceOf(DOMElement::class, $link);
            self::assertSame($href, $link->getAttribute('href'));
            self::assertNotSame('', trim($link->textContent));
        }
    }

    public function testFillErrorSetsTextNotHtml(): void
    {
        $title = 'Titel <b>&"';
        $message = 'Meldung <script>x</script> & "y" – ü';

        $xpath = $this->xpath(RuntimePageMarkers::fillError(
            $this->fixture('error'),
            $title,
            $message
        ));

        self::assertSame(
            $title,
            $xpath->evaluate('string(//*[@data-error-title])')
        );
        self::assertSame(
            $message,
            $xpath->evaluate('string(//*[@data-error-message])')
        );
        self::assertSame(0, $xpath->query('//script')->length);
    }

    public function testReportsMissingDuplicateAndUnknownLinks(): void
    {
        $html = str_replace(
            '<a data-lang-select="es" href="#">Español</a>',
            '<a data-lang-select="de" href="#">Deutsch</a>'
                . '<a data-lang-select="pt" href="#">Português</a>',
            $this->fixture('lang-select')
        );

        self::assertSame(
            [
                'data-lang-select nennt unbekannte Sprache pt',
                'a[data-lang-select="de"] doppelt',
                'a[data-lang-select="es"] fehlt',
            ],
            RuntimePageMarkers::langSelectProblems($html, self::LANGS)
        );
    }

    public function testReportsMissingAndDuplicateErrorMarkers(): void
    {
        $html = str_replace(
            ' data-error-message',
            ' data-error-title',
            $this->fixture('error')
        );

        self::assertSame(
            ['data-error-title doppelt', 'data-error-message fehlt'],
            RuntimePageMarkers::errorProblems($html)
        );
    }

    public function testFillThrowsWithProblemList(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('a[data-lang-select="pt"] fehlt');

        RuntimePageMarkers::fillLangSelect(
            $this->fixture('lang-select'),
            ['pt' => '?lang=pt']
        );
    }

    private function fixture(string $name): string
    {
        $path = __DIR__ . "/Feature/fixtures/runtime-html/{$name}.html";
        return (string) file_get_contents($path);
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($doc);
    }
}
