<?php

declare(strict_types=1);

use Gaksash\Runtime\Lang\I18nResourceInterface;
use PHPUnit\Framework\TestCase;
use Vorlage\Karriere\Contact\ContactContent;
use Vorlage\Karriere\Cv\CvContent;

/** Inhalte der Karriere-Vorlage als Sprachressourcen. */
final class KarriereI18nResourceTest extends TestCase
{
    public function testCvContentProjectsForLanguage(): void
    {
        $resource = new CvContent([
            'titel' => ['de' => 'Entwickler', 'es' => 'Desarrollador'],
        ], ['de', 'es']);

        self::assertInstanceOf(I18nResourceInterface::class, $resource);
        self::assertSame('Desarrollador', $resource->forLanguage('es')['titel']);
    }

    public function testContactContentProjectsForLanguage(): void
    {
        $resource = new ContactContent([
            'intro' => ['de' => 'Schreiben Sie mir.', 'es' => 'Escríbame.'],
        ], ['de', 'es']);

        self::assertInstanceOf(I18nResourceInterface::class, $resource);
        self::assertSame('Escríbame.', $resource->forLanguage('es')['intro']);
    }
}
