<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use App\Http\Contact\ContactForm;
use App\Http\Contact\ContactHtmlMarkers;
use App\Http\SiteDefinition;
use App\Http\TemplateRoot;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

final class SiteBuildService
{
    /** @param ContentRendererInterface[] $renderers */
    public function __construct(
        private readonly array $renderers,
        private readonly ?StaticAssetCopier $staticAssets = null,
        private readonly ?ContactHtmlCheck $contactHtml = null
    ) {
    }

    public static function create(ConfigValues $config, string $rootPath): self
    {
        $templateRoot = TemplateRoot::resolve(
            $rootPath,
            $config->get(TemplateRoot::KEY)
        );
        return new self(
            BuildPlan::load($rootPath, $templateRoot)->renderers($config),
            new StaticAssetCopier($rootPath, $templateRoot),
            self::contactHtmlCheck($config, $rootPath, $templateRoot)
        );
    }

    /**
     * Prüfung des Kontakt-HTML, wenn die Site-Definition das Modul mit
     * view html erklärt; ohne site.yaml oder im Twig-Modus keine.
     */
    private static function contactHtmlCheck(
        ConfigValues $config,
        string $rootPath,
        string $templateRoot
    ): ?ContactHtmlCheck {
        if (!is_file(Path::join($templateRoot, 'build', 'site.yaml'))) {
            return null;
        }
        $site = SiteDefinition::load($templateRoot, $rootPath);
        $html = $site->moduleHtml('contact');
        if ($html === null) {
            return null;
        }
        return new ContactHtmlCheck(
            new ContactHtmlMarkers(
                ContactForm::load($templateRoot, $rootPath)
            ),
            $html['form'],
            $html['sent'],
            $config,
            $rootPath
        );
    }

    public function build(OutputInterface $output): void
    {
        $this->staticAssets?->copy($output);
        foreach ($this->renderers as $renderer) {
            $renderer->render($output);
        }
        $this->contactHtml?->check($output);
    }

    public function contentSections(): array
    {
        $keys = [];
        foreach ($this->renderers as $renderer) {
            $key = $renderer->sectionKey();
            if ($key !== null) {
                $keys[] = $key;
            }
        }
        return $keys;
    }
}
