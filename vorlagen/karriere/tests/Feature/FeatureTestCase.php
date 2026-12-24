<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use App\Testing\FeatureTestCase as PackageFeatureTestCase;
use Symfony\Component\Console\Output\NullOutput;
use Vorlage\Karriere\Site\ErrorRenderer;
use Vorlage\Karriere\Site\LangSelectRenderer;
use Vorlage\Karriere\Site\SiteFooterRenderer;
use Vorlage\Karriere\Site\SiteHeaderRenderer;

/**
 * Feature-Tests der Karriere-Vorlage: Kopie aus VORLAGE_ROOT unter
 * TEMPLATE_PATH im Test-Root, dazu Sprachauswahl, Kopf, Fuß und
 * Fehlerseite der Vorlage.
 */
abstract class FeatureTestCase extends PackageFeatureTestCase
{
    /** Vorlagenwahl der versionierten Pipeline-Dateien. */
    protected const TEMPLATE_PATH = 'vorlagen/karriere';

    protected function templatePath(): string
    {
        return self::TEMPLATE_PATH;
    }

    protected function templateSource(): string
    {
        return VORLAGE_ROOT;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->pinTemplateValues();
    }

    /**
     * Die Pipeline-Dateien des Gerüsts tragen Werte der Testvorlage;
     * die Tests dieser Vorlage setzen ihre eigenen im Test-Root.
     */
    private function pinTemplateValues(): void
    {
        $values = [
            'TEMPLATE_PATH' => self::TEMPLATE_PATH,
            'CONTENT_PATH' => self::TEMPLATE_PATH . '/fixtures',
            'CONTENT_LANGS' => '"de,es"',
            'SITE_NAME' => '"Alex B."',
        ];
        foreach (['dev', 'preview'] as $pipeline) {
            $file = $this->pipelineFile($pipeline);
            $yaml = (string) file_get_contents($file);
            foreach ($values as $key => $value) {
                $yaml = (string) preg_replace(
                    '/^(\s*' . $key . ':\s*).*$/m',
                    '${1}' . $value,
                    $yaml,
                    1,
                    $count
                );
                self::assertSame(1, $count, $pipeline . ' ' . $key);
            }
            file_put_contents($file, $yaml);
        }
        $this->pipelineConfig()->compile('dev', 'runtime');
    }

    protected function prepareTemplate(): void
    {
        $config = new ConfigValues([
            'CONTENT_LANGS' => 'de,es',
            'APP_BASE_PATH' => '/',
            'CONTENT_PATH' => self::TEMPLATE_PATH . '/fixtures',
            'TEMPLATE_PATH' => self::TEMPLATE_PATH,
            'SITE_NAME' => 'Alex B.',
        ]);
        $output = new NullOutput();
        $template = $this->templateRoot();
        (new LangSelectRenderer($config, $this->root, $template))
            ->render($output);
        (new SiteHeaderRenderer($config, $this->root, $template))
            ->render($output);
        (new SiteFooterRenderer($config, $this->root, $template))
            ->render($output);
        (new ErrorRenderer($config, $this->root, $template))
            ->render($output);
    }

    /** Grundgerüst der Vorlage: site-shell mit main und Stylesheet. */
    protected function assertTemplateShell(
        \DOMXPath $xpath,
        bool $template,
        int $blocks
    ): void {
        $shell = '//div[@class="site-shell"]/main[@class="site-main"]';
        $css = '//head/link[@rel="stylesheet"]'
            . '[substring(@href, string-length(@href) - 11)'
            . ' = "css/site.css"]';
        $expected = $template ? 1 : 0;
        self::assertSame(
            $expected,
            $xpath->query($shell)->length,
            'Grundgerüst der Vorlage'
        );
        self::assertSame($expected, $xpath->query($css)->length);
        self::assertSame(
            $expected * $blocks,
            $xpath->query($shell . '//section[@lang]')->length
        );
    }
}
