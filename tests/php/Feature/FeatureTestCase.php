<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use App\Testing\FeatureTestCase as PackageFeatureTestCase;
use Symfony\Component\Console\Output\NullOutput;
use Vorlage\Karriere\Site\ErrorRenderer;
use Vorlage\Karriere\Site\LangSelectRenderer;
use Vorlage\Karriere\Site\SiteFooterRenderer;
use Vorlage\Karriere\Site\SiteHeaderRenderer;

// Namensraum der Karriere-Vorlage, solange die Gerüst-Tests sie als
// Beispiel nutzen; ohne vorlagen/ laden die Tests trotzdem.
$karriereAutoload = dirname(__DIR__, 3)
    . '/vorlagen/karriere/autoload.php';
if (is_file($karriereAutoload)) {
    require_once $karriereAutoload;
}

/**
 * Gerüst-Tests mit der Karriere-Vorlage als Beispiel; Teil d
 * (app-844.5.35.4) stellt sie auf die Testvorlage um.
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
        return $this->projectRoot() . '/' . self::TEMPLATE_PATH;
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
