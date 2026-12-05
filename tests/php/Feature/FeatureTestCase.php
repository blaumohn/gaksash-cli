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
 * Gerüst-Tests mit der Karriere-Vorlage als Beispiel; Teil b
 * (app-844.5.35.2) stellt sie auf die Testvorlage um.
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
}
