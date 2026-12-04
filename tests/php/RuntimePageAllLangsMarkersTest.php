<?php

declare(strict_types=1);

use App\Http\View\RuntimePageMarkers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Markierungen der Fehlerseite ohne erkannte Sprache: Problemliste je
 * Fall und Füllen (Text statt HTML, Reihenfolge, lang, Detail, Blöcke
 * fremder Sprachen); Rücklesen per DOMXPath.
 */
final class RuntimePageAllLangsMarkersTest extends TestCase
{
    private const LANGS = ['de', 'es'];

    public function testCompletePageHasNoProblems(): void
    {
        self::assertSame([], RuntimePageMarkers::allLangsErrorProblems(
            $this->page(['de', 'es']),
            self::LANGS
        ));
    }

    /** @param list<string> $expected */
    #[DataProvider('brokenPages')]
    public function testReportsProblem(
        string $html,
        array $expected
    ): void {
        self::assertSame(
            $expected,
            RuntimePageMarkers::allLangsErrorProblems(
                $html,
                self::LANGS
            )
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function brokenPages(): iterable
    {
        yield 'Sprache fehlt' => [
            self::page(['de']),
            ['[data-error-lang="es"] fehlt'],
        ];
        yield 'Sprache doppelt' => [
            self::page(['de', 'es', 'es']),
            ['[data-error-lang="es"] doppelt'],
        ];
        yield 'Sprache unbekannt' => [
            self::page(['de', 'es', 'fr']),
            ['data-error-lang nennt unbekannte Sprache fr'],
        ];
        yield 'Titel fehlt' => [
            str_replace(
                '<h1 data-error-title>de-t</h1>',
                '',
                self::page(['de', 'es'])
            ),
            ['[data-error-lang="de"]: data-error-title fehlt'],
        ];
        yield 'Meldung doppelt' => [
            str_replace(
                '<p data-error-message>es-m</p>',
                '<p data-error-message>a</p>'
                    . '<p data-error-message>b</p>',
                self::page(['de', 'es'])
            ),
            ['[data-error-lang="es"]: data-error-message doppelt'],
        ];
        yield 'Detail fehlt' => [
            self::page(['de', 'es'], ''),
            ['data-error-detail fehlt'],
        ];
        yield 'Detail doppelt' => [
            self::page(
                ['de', 'es'],
                '<p data-error-detail></p><p data-error-detail></p>'
            ),
            ['data-error-detail doppelt'],
        ];
        yield 'html mit lang' => [
            str_replace(
                '<html lang="mul">',
                '<html lang="de">',
                self::page(['de', 'es'])
            ),
            ['html trägt nicht lang="mul"'],
        ];
        yield 'html ohne lang' => [
            str_replace(
                '<html lang="mul">',
                '<html>',
                self::page(['de', 'es'])
            ),
            ['html trägt nicht lang="mul"'],
        ];
    }

    public function testFillSetsTextLangOrderAndDropsStrangers(): void
    {
        $html = RuntimePageMarkers::fillAllLangsError(
            self::page(['es', 'fr', 'de']),
            [
                self::block('de', '<b>T</b>', 'M de'),
                self::block('es', 'T es', 'M es'),
            ],
            ''
        );
        $xpath = $this->xpath($html);

        self::assertSame(
            'mul',
            $this->element($xpath, '//html')->getAttribute('lang')
        );
        $blocks = $xpath->query('//*[@data-error-lang]');
        $langs = [];
        foreach ($blocks ?: [] as $block) {
            self::assertInstanceOf(DOMElement::class, $block);
            $langs[] = $block->getAttribute('lang');
        }
        self::assertSame(['de', 'es'], $langs);
        $title = $this->element(
            $xpath,
            '//*[@data-error-lang="de"]//*[@data-error-title]'
        );
        self::assertSame('<b>T</b>', $title->textContent);
        self::assertSame(0, $xpath->query('//b')->length);
        self::assertSame('M es', $this->element(
            $xpath,
            '//*[@data-error-lang="es"]//*[@data-error-message]'
        )->textContent);
        self::assertStringNotContainsString('fr-t', $html);
        $detail = $xpath->query('//*[@data-error-detail]');
        self::assertSame(0, $detail->length);
    }

    public function testFillSetsDetailAsText(): void
    {
        $html = RuntimePageMarkers::fillAllLangsError(
            self::page(['de', 'es']),
            [
                ['lang' => 'de', 'title' => 'T', 'message' => 'M'],
                ['lang' => 'es', 'title' => 'T', 'message' => 'M'],
            ],
            'kaputt <b>x</b>'
        );
        $xpath = $this->xpath($html);

        self::assertSame(
            'kaputt <b>x</b>',
            $this->element($xpath, '//*[@data-error-detail]')
                ->textContent
        );
        self::assertSame(0, $xpath->query('//b')->length);
    }

    public function testFillThrowsOnMissingLanguage(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('[data-error-lang="es"] fehlt');

        RuntimePageMarkers::fillAllLangsError(
            self::page(['de']),
            [
                ['lang' => 'de', 'title' => 'T', 'message' => 'M'],
                ['lang' => 'es', 'title' => 'T', 'message' => 'M'],
            ],
            ''
        );
    }

    /** @param list<string> $langs */
    private static function page(
        array $langs,
        string $detail = '<p data-error-detail>x</p>'
    ): string {
        $body = '';
        foreach ($langs as $lang) {
            $body .= "<section lang=\"{$lang}\" "
                . "data-error-lang=\"{$lang}\">"
                . "<h1 data-error-title>{$lang}-t</h1>"
                . "<p data-error-message>{$lang}-m</p></section>";
        }
        return "<!DOCTYPE html>\n<html lang=\"mul\"><head><meta charset=\"utf-8\">"
            . "<title>F</title></head><body><main>{$body}{$detail}"
            . '</main></body></html>';
    }

    /** @return array{lang: string, title: string, message: string} */
    private static function block(
        string $lang,
        string $title,
        string $message
    ): array {
        return [
            'lang' => $lang,
            'title' => $title,
            'message' => $message,
        ];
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

    private function element(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        return $node;
    }
}
