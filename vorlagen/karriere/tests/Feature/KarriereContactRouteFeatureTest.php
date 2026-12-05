<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use Symfony\Component\Console\Output\NullOutput;
use Vorlage\Karriere\Site\ContactContentRenderer;

/** Kontaktroute der Karriere-Vorlage unter ihrem Pfad /contact. */
final class KarriereContactRouteFeatureTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $config = new ConfigValues([
            'CONTENT_LANGS' => 'de,es',
            'CONTENT_PATH' => self::TEMPLATE_PATH . '/fixtures',
            'APP_BASE_PATH' => '/',
        ]);
        (new ContactContentRenderer(
            $config,
            $this->root,
            $this->templateRoot()
        ))->render(new NullOutput());
    }

    public function testRouteNamesKeepKarrierePath(): void
    {
        $parser = $this->app()->getRouteCollector()->getRouteParser();

        self::assertSame('/contact', $parser->urlFor('contact.form'));
        self::assertSame('/contact', $parser->urlFor('contact.submit'));
    }
}
