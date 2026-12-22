<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use App\Cli\RuntimePackage;
use Gaksash\Runtime\Contact\ContactForm;
use Gaksash\Runtime\Contact\ContactHtmlMarkers;
use Gaksash\Runtime\SiteDefinition;
use Gaksash\Runtime\TemplateRoot;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

final class SiteBuildService
{
    /** @param ContentRendererInterface[] $renderers */
    public function __construct(
        private readonly array $renderers,
        private readonly ?StaticAssetCopier $staticAssets = null,
        private readonly ?ContactHtmlCheck $contactHtml = null,
        private readonly ?RuntimeViewsCheck $runtimeViews = null
    ) {
    }

    /**
     * Lädt den Build-Plan und prüft vor dem ersten Builder die
     * public-Ziele gegen die Wege der Site-Definition, static.json und
     * entries.json. Diese Prüfungen laufen nur, wenn mindestens ein
     * Befehl public-Einträge erklärt; ohne public-Einträge ist z. B. eine
     * ungültige entries.json hier kein Fehler.
     *
     * Schemas der Site und des Kontaktformulars kommen aus dem
     * Laufzeit-Paket (RuntimePackage).
     *
     * @param string $packageRoot Paketwurzel (Build-Plan-Schema,
     *     Gerüst-Assets)
     * @param string $projectRoot Projektwurzel (TEMPLATE_PATH, Ausgabe)
     */
    public static function create(
        ConfigValues $config,
        string $packageRoot,
        string $projectRoot
    ): self {
        $templateRoot = TemplateRoot::resolve(
            $projectRoot,
            $config->get(TemplateRoot::KEY)
        );
        $runtimeRoot = RuntimePackage::root();
        $plan = BuildPlan::load($packageRoot, $projectRoot, $templateRoot);
        $staticAssets = new StaticAssetCopier(
            $packageRoot,
            $projectRoot,
            $templateRoot
        );
        $public = $plan->publicOutputs();
        if ($public !== []) {
            self::checkSiteRoutes($public, $runtimeRoot, $templateRoot);
            self::checkOtherWriters(
                $public,
                $staticAssets->targets(),
                Path::join($templateRoot, StaticAssetCopier::LIST_FILE),
                'static.json'
            );
            $css = new CssEntryTargets($templateRoot);
            self::checkOtherWriters(
                $public,
                $css->targets(),
                $css->listPath(),
                'entries.json'
            );
        }
        return new self(
            $plan->renderers($config),
            $staticAssets,
            self::contactHtmlCheck(
                $config,
                $runtimeRoot,
                $projectRoot,
                $templateRoot
            ),
            self::runtimeViewsCheck(
                $config,
                $runtimeRoot,
                $projectRoot,
                $templateRoot
            )
        );
    }

    /**
     * Kein public-Ziel verdeckt einen Weg der Site-Definition (Seiten
     * und Module); ohne site.yaml keine Prüfung.
     *
     * @param list<PublicOutput> $public
     */
    private static function checkSiteRoutes(
        array $public,
        string $runtimeRoot,
        string $templateRoot
    ): void {
        $sitePath = Path::join($templateRoot, 'build', 'site.yaml');
        if (!is_file($sitePath)) {
            return;
        }
        $site = SiteDefinition::load($templateRoot, $runtimeRoot);
        $routes = array_map(
            static fn (array $page): string => $page['path'],
            $site->pages()
        );
        foreach (SiteDefinition::KNOWN_MODULES as $module) {
            $path = $site->modulePath($module);
            if ($path !== null) {
                $routes[] = $path;
            }
        }
        foreach ($public as $output) {
            $covered = array_values(array_filter(
                $routes,
                static fn (string $route): bool =>
                    $output->coversRoute($route)
            ));
            if ($covered !== []) {
                throw new \RuntimeException(
                    "Build-Plan, Eintrag {$output->number}: "
                        . 'public-Ausgabe verdeckt Weg der '
                        . "Site-Definition: {$output->path} "
                        . "verdeckt {$covered[0]} ({$sitePath})"
                );
            }
        }
    }

    /**
     * Kein Ziel aus static.json oder entries.json liegt gleich mit, in
     * oder über einem public-Ziel eines Befehls.
     *
     * @param list<PublicOutput> $public
     * @param list<array{number: int, output: string}> $targets
     */
    private static function checkOtherWriters(
        array $public,
        array $targets,
        string $listPath,
        string $listName
    ): void {
        foreach ($targets as $target) {
            $segments = self::publicSegments($target['output']);
            $hits = $segments === null ? [] : array_values(array_filter(
                $public,
                static fn (PublicOutput $output): bool =>
                    $output->overlapsSegments($segments)
            ));
            if ($hits !== []) {
                throw new \RuntimeException(
                    "Build-Plan, Eintrag {$hits[0]->number}: "
                        . "public-Ausgabe {$hits[0]->path} "
                        . "überschneidet sich mit {$listName}, "
                        . "Eintrag {$target['number']}: "
                        . "{$target['output']} ({$listPath})"
                );
            }
        }
    }

    /**
     * Segmente eines Ziels unter public/ (ohne Präfix); null für Ziele
     * außerhalb von public/.
     *
     * @return list<string>|null
     */
    private static function publicSegments(string $output): ?array
    {
        if (!str_starts_with($output, 'public/')) {
            return null;
        }
        $rest = substr($output, strlen('public/'));
        return array_values(array_filter(
            preg_split('#[/\\\\]#', $rest) ?: [],
            static fn (string $part): bool => $part !== ''
        ));
    }

    /**
     * Prüfung des Kontakt-HTML, wenn die Site-Definition das Modul mit
     * view html erklärt; ohne site.yaml oder im Twig-Modus keine.
     */
    private static function contactHtmlCheck(
        ConfigValues $config,
        string $runtimeRoot,
        string $projectRoot,
        string $templateRoot
    ): ?ContactHtmlCheck {
        if (!is_file(Path::join($templateRoot, 'build', 'site.yaml'))) {
            return null;
        }
        $site = SiteDefinition::load($templateRoot, $runtimeRoot);
        $html = $site->moduleHtml('contact');
        if ($html === null) {
            return null;
        }
        return new ContactHtmlCheck(
            new ContactHtmlMarkers(
                ContactForm::load($templateRoot, $runtimeRoot)
            ),
            $html['form'],
            $html['sent'],
            $config,
            $projectRoot
        );
    }

    /**
     * Prüfung der Laufzeitseiten, wenn die Site-Definition views
     * erklärt; ohne site.yaml oder ohne views keine.
     */
    private static function runtimeViewsCheck(
        ConfigValues $config,
        string $runtimeRoot,
        string $projectRoot,
        string $templateRoot
    ): ?RuntimeViewsCheck {
        if (!is_file(Path::join($templateRoot, 'build', 'site.yaml'))) {
            return null;
        }
        $site = SiteDefinition::load($templateRoot, $runtimeRoot);
        $views = $site->views();
        if ($views === null) {
            return null;
        }
        return new RuntimeViewsCheck(
            $views['lang_select'],
            $views['error'],
            $config,
            $projectRoot,
            $views['error_all_langs']
        );
    }

    public function build(OutputInterface $output): void
    {
        $this->staticAssets?->copy($output);
        foreach ($this->renderers as $renderer) {
            $renderer->render($output);
        }
        $this->contactHtml?->check($output);
        $this->runtimeViews?->check($output);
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
