<?php

declare(strict_types=1);

use App\Testing\TemplateDeps;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;

/**
 * Helfer für Node-Abhängigkeiten einer Vorlage: Skip mit Grund, mit
 * CI_REQUIRE_TEMPLATE_DEPS=1 Fehlschlag mit dem Ordner in der Meldung.
 */
final class TemplateDepsTest extends TestCase
{
    private const MISSING = '/gibt-es-nicht/vorlage/node_modules';

    private string|false $previous;

    protected function setUp(): void
    {
        $this->previous = getenv(TemplateDeps::ENV);
    }

    protected function tearDown(): void
    {
        putenv(
            $this->previous === false
                ? TemplateDeps::ENV
                : TemplateDeps::ENV . '=' . $this->previous
        );
    }

    public function testFehltOrdnerMitPflichtSchlaegtFehl(): void
    {
        putenv(TemplateDeps::ENV . '=1');

        try {
            TemplateDeps::require(
                self::MISSING,
                'vorlage/node_modules',
                'Hinweis'
            );
        } catch (AssertionFailedError $error) {
            self::assertStringContainsString(
                'vorlage/node_modules',
                $error->getMessage()
            );
            return;
        }
        self::fail('Fehlschlag erwartet');
    }

    public function testFehltOrdnerOhnePflichtUeberspringt(): void
    {
        putenv(TemplateDeps::ENV);

        try {
            TemplateDeps::require(
                self::MISSING,
                'vorlage/node_modules',
                'Hinweis'
            );
        } catch (SkippedTest $skip) {
            self::assertStringContainsString(
                'Hinweis',
                $skip->getMessage()
            );
            return;
        }
        self::fail('Überspringen erwartet');
    }

    public function testVorhandenerOrdnerLaesstTestLaufen(): void
    {
        putenv(TemplateDeps::ENV . '=1');

        TemplateDeps::require(__DIR__, 'tests/php', 'Hinweis');

        self::assertDirectoryExists(__DIR__);
    }
}
