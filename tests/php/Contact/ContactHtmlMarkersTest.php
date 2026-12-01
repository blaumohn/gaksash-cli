<?php

declare(strict_types=1);

use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactHtmlMarkers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Markierungen im fertigen Kontakt-HTML mit dem echten Formularschema
 * der Karriere-Vorlage und dem Formular-HTML der Testdaten.
 */
final class ContactHtmlMarkersTest extends TestCase
{
    private const FIXTURES =
        '/tests/php/Feature/fixtures/contact-html/';

    public function testFixtureFormHasNoProblems(): void
    {
        self::assertSame(
            [],
            $this->markers()->formProblems(self::fixture('form.html'))
        );
    }

    public function testFixtureSentHasNoProblems(): void
    {
        self::assertSame(
            [],
            $this->markers()->sentProblems(self::fixture('sent.html'))
        );
    }

    #[DataProvider('brokenForms')]
    public function testReportsMissingOrDuplicateMarker(
        string $search,
        string $replace,
        string $line
    ): void {
        $html = self::fixture('form.html');
        self::assertStringContainsString($search, $html);
        $broken = str_replace($search, $replace, $html);

        self::assertContains(
            $line,
            $this->markers()->formProblems($broken)
        );
    }

    public static function brokenForms(): iterable
    {
        yield 'ohne message-textarea' => [
            '<textarea name="message" rows="6" required></textarea>',
            '',
            'Feld message (textarea) fehlt',
        ];
        yield 'ohne data-contact-error' => [
            ' data-contact-error hidden',
            '',
            'data-contact-error fehlt',
        ];
        yield 'ohne data-contact-captcha' => [
            '<img data-contact-captcha',
            '<img',
            'data-contact-captcha fehlt',
        ];
        yield 'ohne captcha_id' => [
            '<input type="hidden" name="captcha_id" value="">',
            '',
            'captcha_id fehlt',
        ];
        yield 'zwei data-contact-form' => [
            '</main>',
            '<form data-contact-form></form></main>',
            'data-contact-form doppelt',
        ];
    }

    public function testSentReportsUnknownField(): void
    {
        $html = str_replace(
            '</dl>',
            '<dd data-contact-sent="phone"></dd></dl>',
            self::fixture('sent.html')
        );

        self::assertSame(
            ['data-contact-sent nennt unbekanntes Feld phone'],
            $this->markers()->sentProblems($html)
        );
    }

    public function testFillFormSetsValuesActionCaptchaAndError(): void
    {
        $html = $this->markers()->fillForm(
            self::fixture('form.html'),
            [
                'name' => 'Max <b>"x"&y</b>',
                'email' => 'max@example.com',
                'message' => "Zeile 1\n<script>&</script>",
            ],
            '/basis/kontakt',
            'abc_123',
            '/captcha.png?id=abc_123',
            'Bitte prüfen'
        );

        $xpath = self::xpath($html);
        self::assertSame(
            '/basis/kontakt',
            self::attr($xpath, '//form[@data-contact-form]', 'action')
        );
        self::assertSame(
            'Max <b>"x"&y</b>',
            self::inputValue($xpath, 'name')
        );
        self::assertSame(
            'max@example.com',
            self::inputValue($xpath, 'email')
        );
        self::assertSame(
            "Zeile 1\n<script>&</script>",
            self::text($xpath, '//textarea[@name="message"]')
        );
        self::assertSame(
            'abc_123',
            self::inputValue($xpath, 'captcha_id')
        );
        self::assertSame(
            '',
            self::inputValue($xpath, 'captcha_answer')
        );
        self::assertSame(
            '/captcha.png?id=abc_123',
            self::attr($xpath, '//img[@data-contact-captcha]', 'src')
        );
        $error = self::element($xpath, '//*[@data-contact-error]');
        self::assertSame('Bitte prüfen', $error->textContent);
        self::assertFalse($error->hasAttribute('hidden'));
        self::assertStringNotContainsString('<script>', $html);
    }

    public function testFillFormSetsSchemaFieldNamesInOrder(): void
    {
        $html = $this->markers()->fillForm(
            self::fixture('form.html'),
            [],
            '/kontakt',
            'id',
            '/captcha.png?id=id',
            null
        );

        self::assertSame(
            'name email message',
            self::attr(
                self::xpath($html),
                '//form[@data-contact-form]',
                'data-contact-fields'
            )
        );
    }

    public function testFillFormHidesEmptyErrorPlace(): void
    {
        $html = $this->markers()->fillForm(
            self::fixture('form.html'),
            [],
            '/kontakt',
            'id',
            '/captcha.png?id=id',
            null
        );

        $error = self::element(
            self::xpath($html),
            '//*[@data-contact-error]'
        );
        self::assertSame('', $error->textContent);
        self::assertTrue($error->hasAttribute('hidden'));
    }

    public function testFillFormKeepsStructureAndUmlaut(): void
    {
        $html = $this->markers()->fillForm(
            self::fixture('form.html'),
            [],
            '/kontakt',
            'id',
            '/captcha.png?id=id',
            null
        );

        self::assertStringNotContainsString('<?xml', $html);
        self::assertStringStartsWith('<!DOCTYPE html>', $html);
        $xpath = self::xpath($html);
        $main = $xpath->query('//main[@id="inhalt"]');
        self::assertSame(1, $main->length);
        self::assertSame(1, $xpath->query('//main//svg/path')->length);
        self::assertStringContainsString(
            'Grüße aus Köln',
            self::text($xpath, '//p[@class="intro"]')
        );
    }

    public function testFillSentSetsValuesAtMarkers(): void
    {
        $html = $this->markers()->fillSent(
            self::fixture('sent.html'),
            [
                'name' => 'Erika & <Co>',
                'email' => 'erika@example.com',
                'message' => 'Grüße',
            ]
        );

        $xpath = self::xpath($html);
        self::assertSame(
            'Erika & <Co>',
            self::text($xpath, '//*[@data-contact-sent="name"]')
        );
        self::assertSame(
            'erika@example.com',
            self::text($xpath, '//*[@data-contact-sent="email"]')
        );
        self::assertSame(
            'Grüße',
            self::text($xpath, '//*[@data-contact-sent="message"]')
        );
    }

    public function testFillFormRejectsHtmlWithoutMarkers(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('data-contact-form fehlt');

        $this->markers()->fillForm(
            '<html><body><p>leer</p></body></html>',
            [],
            '/kontakt',
            'id',
            '/captcha.png?id=id',
            null
        );
    }

    public function testFillSentRejectsUnknownField(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unbekanntes Feld phone');

        $this->markers()->fillSent(
            '<p data-contact-sent="phone"></p>',
            []
        );
    }

    public function testEmptyHtmlReportsAllMarkers(): void
    {
        $problems = $this->markers()->formProblems('');

        self::assertSame(
            [
                'data-contact-form fehlt',
                'data-contact-captcha fehlt',
                'data-contact-error fehlt',
            ],
            $problems
        );
    }

    private function markers(): ContactHtmlMarkers
    {
        return new ContactHtmlMarkers(ContactForm::load(
            self::projectRoot() . '/vorlagen/karriere',
            self::projectRoot()
        ));
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(
            self::projectRoot() . self::FIXTURES . $name
        );
    }

    private static function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($doc);
    }

    private static function element(
        DOMXPath $xpath,
        string $query
    ): DOMElement {
        $nodes = $xpath->query($query);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        return $node;
    }

    private static function attr(
        DOMXPath $xpath,
        string $query,
        string $name
    ): string {
        return self::element($xpath, $query)->getAttribute($name);
    }

    private static function text(DOMXPath $xpath, string $query): string
    {
        return self::element($xpath, $query)->textContent;
    }

    private static function inputValue(
        DOMXPath $xpath,
        string $name
    ): string {
        $query = "//input[@name=\"{$name}\"]";
        return self::attr($xpath, $query, 'value');
    }

    private static function projectRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
