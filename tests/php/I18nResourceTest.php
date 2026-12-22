<?php

declare(strict_types=1);

use App\Cli\Site\LabelCatalog;
use Gaksash\Runtime\Lang\I18nResourceInterface;
use PHPUnit\Framework\TestCase;

final class I18nResourceTest extends TestCase
{
    public function testLabelCatalogProjectsForLanguage(): void
    {
        $resource = new LabelCatalog([
            'cv' => ['value' => ['de' => 'Lebenslauf', 'es' => 'Currículum']],
        ]);

        self::assertInstanceOf(I18nResourceInterface::class, $resource);
        self::assertSame('Currículum', $resource->forLanguage('es')['cv']['value']);
    }
}
