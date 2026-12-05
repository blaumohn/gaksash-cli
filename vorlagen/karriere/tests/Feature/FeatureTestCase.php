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
