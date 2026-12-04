<?php

declare(strict_types=1);

namespace Tests\Http\Lang;

use App\Http\Lang\ErrorTexts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ErrorTextsTest extends TestCase
{
    private const LANGS = ['de', 'en', 'es', 'pt'];
    private const KEYS = [
        'title',
        'generic',
        'storage',
        'not_found_title',
        'not_found',
    ];

    public function testTableNamesSupportedLanguages(): void
    {
        self::assertSame(self::LANGS, array_keys(ErrorTexts::TABLE));
    }

    #[DataProvider('langsAndKeys')]
    public function testEveryLanguageHasEveryText(
        string $lang,
        string $key
    ): void {
        self::assertNotSame('', trim(ErrorTexts::text($key, $lang)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function langsAndKeys(): iterable
    {
        foreach (self::LANGS as $lang) {
            foreach (self::KEYS as $key) {
                yield "{$lang} {$key}" => [$lang, $key];
            }
        }
    }

    public function testUnknownLanguageThrows(): void
    {
        $this->assertTextThrows('title', 'fr');
    }

    public function testUnknownKeyThrows(): void
    {
        $this->assertTextThrows('unbekannt', 'de');
    }

    public function testAssertLanguagesRejectsFirstMissing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Fehlertexte: Sprache fr fehlt in '
                . 'App\Http\Lang\ErrorTexts.'
        );

        ErrorTexts::assertLanguages(['de', 'fr', 'it']);
    }

    public function testAssertLanguagesAcceptsTheTable(): void
    {
        $this->expectNotToPerformAssertions();

        ErrorTexts::assertLanguages(self::LANGS);
    }

    private function assertTextThrows(string $key, string $lang): void
    {
        try {
            ErrorTexts::text($key, $lang);
        } catch (RuntimeException $e) {
            self::assertStringContainsString($key, $e->getMessage());
            self::assertStringContainsString($lang, $e->getMessage());
            return;
        }
        self::fail('ErrorTexts::text ohne Ausnahme');
    }
}
