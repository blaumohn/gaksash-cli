<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use App\Cli\Site\SiteValidateService;
use Symfony\Component\Console\Output\BufferedOutput;

/** Kontaktmodul der Karriere-Vorlage besteht die Prüfung im Build. */
final class KarriereContactBuildFeatureTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['blog', 'home', 'lebenslauf'] as $dir) {
            $path = '/fixtures/' . $dir;
            $this->copyDir(
                $this->projectTemplateRoot() . $path,
                $this->templateRoot() . $path
            );
        }
    }

    public function testKarriereTemplateIsValid(): void
    {
        [$valid, $display] = $this->validate();

        self::assertTrue($valid, $display);
        self::assertStringContainsString('Kontakt: OK', $display);
    }

    /** @return array{bool, string} */
    private function validate(): array
    {
        $output = new BufferedOutput();
        $service = SiteValidateService::create(
            new ConfigValues([
                'CONTENT_LANGS' => 'de,es',
                'APP_BASE_PATH' => '/',
                'CONTENT_PATH' => self::TEMPLATE_PATH . '/fixtures',
                'TEMPLATE_PATH' => self::TEMPLATE_PATH,
                'SITE_NAME' => 'Alex B.',
            ]),
            $this->root,
            $this->root
        );
        $valid = $service->validate($output);
        return [$valid, $output->fetch()];
    }
}
