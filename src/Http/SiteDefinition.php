<?php

namespace App\Http;

use App\Http\Module\ModuleRegistry;
use RuntimeException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class SiteDefinition
{
    /**
     * Module des Gerüsts, die eine Vorlage mit Pfad erklären kann;
     * daneben nennt ein Eintrag eine Modulklasse der Vorlage mit
     * Namensraum, die erst der Start auflöst (ModuleRegistry).
     */
    public const KNOWN_MODULES = ModuleRegistry::NAMES;

    /** Feste Wege des Gerüsts; kein Seiten- oder Modulpfad belegt sie. */
    public const RESERVED_PATHS = ['/captcha.png', '/tasks/dispatch'];

    /**
     * @param list<array{
     *     path: string, artifact: string, private_artifact: ?string
     * }> $pages
     * @param array<string, string> $modules Modulname => Pfad
     * @param list<array<string, mixed>> $moduleEntries Einträge aus
     *     modules in Dateireihenfolge
     * @param array<
     *     string, array{form: string, sent: string}
     * > $moduleHtml Modulname => Artefaktpfade bei view html
     * @param array{
     *     lang_select: string,
     *     error: string,
     *     error_all_langs: ?string
     * }|null $views
     *     Artefaktpfade der Laufzeitseiten; null ohne Block views
     */
    private function __construct(
        private readonly array $pages,
        private readonly array $modules,
        private readonly array $moduleEntries,
        private readonly array $moduleHtml,
        private readonly ?array $views
    ) {
    }

    /**
     * @param string $templateRoot aufgelöste Vorlagenwurzel (site.yaml)
     * @param string $packageRoot Paketwurzel (Schema des Gerüsts)
     */
    public static function load(
        string $templateRoot,
        string $packageRoot
    ): self {
        $sitePath = Path::join($templateRoot, 'build', 'site.yaml');
        $schemaPath = Path::join(
            $packageRoot,
            'src/resources/schemas/site.schema.json'
        );
        if (!is_file($sitePath)) {
            throw new RuntimeException(
                "Site-Definition fehlt: {$sitePath}"
            );
        }

        try {
            $data = Yaml::parseFile(
                $sitePath,
                Yaml::PARSE_OBJECT_FOR_MAP
            );
        } catch (ParseException $e) {
            throw new RuntimeException(
                "Site-Definition: YAML-Fehler ({$sitePath}): "
                    . $e->getMessage(),
                0,
                $e
            );
        }

        self::assertPrivateArtifacts($data, $sitePath);
        self::assertRuntimePhpForModuleClass($data, $sitePath);
        $errors = (new SchemaValidator($schemaPath))->validate($data);
        if ($errors !== []) {
            throw new RuntimeException(
                "Site-Definition ungültig ({$sitePath}): "
                    . implode('; ', $errors)
            );
        }

        $pages = [];
        foreach ($data->pages as $index => $page) {
            $path = $page->path;
            $artifact = $page->artifact;
            $entry = "pages[{$index}]";
            if (isset($pages[$path])) {
                throw self::duplicatePath($path, $entry, $sitePath);
            }
            self::assertNotReserved($path, $entry, $sitePath);
            if (
                str_contains($artifact, '{slug}')
                && !str_contains($path, '{slug}')
            ) {
                throw new RuntimeException(
                    "Site-Definition: {slug} fehlt im Pfad {$path} "
                        . "({$sitePath})"
                );
            }
            $pages[$path] = [
                'path' => $path,
                'artifact' => $artifact,
                'private_artifact' => $page->private_artifact ?? null,
            ];
        }

        $modules = self::loadModules($data, $pages, $sitePath);

        return new self(
            array_values($pages),
            $modules,
            self::loadModuleEntries($data),
            self::loadModuleHtml($data),
            self::loadViews($data)
        );
    }

    /**
     * @param object $data geprüfte Site-Definition
     * @param array<string, mixed> $pages Seiten nach Pfad
     * @return array<string, string> Modulname => Pfad
     */
    private static function loadModules(
        object $data,
        array $pages,
        string $sitePath
    ): array {
        $modules = [];
        foreach ($data->modules ?? [] as $index => $module) {
            $name = $module->module;
            $path = $module->path;
            $entry = "modules[{$index}]";
            $known = ModuleRegistry::isClassName($name)
                || in_array($name, self::KNOWN_MODULES, true);
            if (!$known) {
                throw new RuntimeException(
                    "Site-Definition: unbekanntes Modul {$name} "
                        . "in {$entry} ({$sitePath})"
                );
            }
            if (isset($modules[$name])) {
                throw new RuntimeException(
                    "Site-Definition: doppeltes Modul {$name} "
                        . "in {$entry} ({$sitePath})"
                );
            }
            $taken = isset($pages[$path])
                || in_array($path, $modules, true);
            if ($taken) {
                throw self::duplicatePath($path, $entry, $sitePath);
            }
            self::assertNotReserved($path, $entry, $sitePath);
            $modules[$name] = $path;
        }
        return $modules;
    }

    /**
     * Einträge aus modules als Arrays; loadModules hat Namen, Pfade und
     * Eindeutigkeit schon geprüft.
     *
     * @param object $data geprüfte Site-Definition
     * @return list<array<string, mixed>>
     */
    private static function loadModuleEntries(object $data): array
    {
        $entries = [];
        foreach ($data->modules ?? [] as $module) {
            $entries[] = get_object_vars($module);
        }
        return $entries;
    }

    /**
     * Artefaktpfade der Module mit view html; Schema und loadModules
     * haben Pflicht und Eindeutigkeit schon geprüft.
     *
     * @param object $data geprüfte Site-Definition
     * @return array<string, array{form: string, sent: string}>
     */
    private static function loadModuleHtml(object $data): array
    {
        $html = [];
        foreach ($data->modules ?? [] as $module) {
            if (($module->view ?? 'twig') !== 'html') {
                continue;
            }
            $html[$module->module] = [
                'form' => $module->form,
                'sent' => $module->sent,
            ];
        }
        return $html;
    }

    /**
     * Artefaktpfade der Laufzeitseiten; das Schema hat Pflicht und Form
     * schon geprüft.
     *
     * @param object $data geprüfte Site-Definition
     * @return array{
     *     lang_select: string,
     *     error: string,
     *     error_all_langs: ?string
     * }|null
     */
    private static function loadViews(object $data): ?array
    {
        if (!isset($data->views)) {
            return null;
        }
        return [
            'lang_select' => $data->views->lang_select,
            'error' => $data->views->error,
            'error_all_langs' => $data->views->error_all_langs ?? null,
        ];
    }

    /**
     * Vor dem Schema: token_view ist entfallen (Ersatz private_artifact);
     * private_artifact braucht {profile} und {lang}. Die Meldung nennt
     * den Eintrag.
     */
    private static function assertPrivateArtifacts(
        mixed $data,
        string $sitePath
    ): void {
        $pages = is_object($data) ? ($data->pages ?? null) : null;
        if (!is_array($pages)) {
            return;
        }
        foreach ($pages as $index => $page) {
            if (!is_object($page)) {
                continue;
            }
            $entry = "pages[{$index}]";
            if (property_exists($page, 'token_view')) {
                throw new RuntimeException(
                    "Site-Definition: token_view in {$entry} entfällt; "
                        . 'die Seite erklärt ihr privates Artefakt mit '
                        . "private_artifact ({$sitePath})"
                );
            }
            $private = $page->private_artifact ?? null;
            if (!is_string($private)) {
                continue;
            }
            foreach (['{profile}', '{lang}'] as $placeholder) {
                if (!str_contains($private, $placeholder)) {
                    throw new RuntimeException(
                        "Site-Definition: private_artifact in {$entry} "
                            . "ohne {$placeholder}: {$private} "
                            . "({$sitePath})"
                    );
                }
            }
        }
    }

    /**
     * Vor dem Schema: Nennt ein Eintrag in modules eine Modulklasse der
     * Vorlage, ist runtime_php Pflicht; sonst fehlte dem Deploy-Bündel
     * ihr PHP. Die Meldung nennt Eintrag und Klasse.
     */
    private static function assertRuntimePhpForModuleClass(
        mixed $data,
        string $sitePath
    ): void {
        if (!is_object($data) || isset($data->runtime_php)) {
            return;
        }
        $modules = $data->modules ?? null;
        if (!is_array($modules)) {
            return;
        }
        foreach ($modules as $index => $module) {
            $name = is_object($module) ? ($module->module ?? null) : null;
            if (!is_string($name) || !ModuleRegistry::isClassName($name)) {
                continue;
            }
            throw new RuntimeException(
                "Site-Definition: modules[{$index}] nennt die Klasse "
                    . "{$name}, runtime_php fehlt ({$sitePath})"
            );
        }
    }

    private static function duplicatePath(
        string $path,
        string $entry,
        string $sitePath
    ): RuntimeException {
        return new RuntimeException(
            "Site-Definition: doppelter Pfad {$path} "
                . "in {$entry} ({$sitePath})"
        );
    }

    /**
     * Ein Pfad belegt einen festen Weg bei gleicher Segmentzahl, wenn
     * jedes Segment gleich oder {slug} ist.
     */
    private static function assertNotReserved(
        string $path,
        string $entry,
        string $sitePath
    ): void {
        foreach (self::RESERVED_PATHS as $reserved) {
            if (self::covers($path, $reserved)) {
                throw new RuntimeException(
                    "Site-Definition: Pfad {$path} in {$entry} belegt "
                        . "{$reserved}, fester Gerüst-Weg ({$sitePath})"
                );
            }
        }
    }

    private static function covers(string $path, string $reserved): bool
    {
        $segments = explode('/', ltrim($path, '/'));
        $fixed = explode('/', ltrim($reserved, '/'));
        if (count($fixed) !== count($segments)) {
            return false;
        }
        foreach ($segments as $i => $segment) {
            if ($segment !== '{slug}' && $segment !== $fixed[$i]) {
                return false;
            }
        }
        return true;
    }

    /**
     * Erklärte Module in Dateireihenfolge, je Eintrag mit module, path
     * und den übrigen Feldern aus site.yaml (view, form, sent).
     *
     * @return list<array<string, mixed>>
     */
    public function modules(): array
    {
        return $this->moduleEntries;
    }

    /**
     * Deklarierter Pfad des Moduls oder null, wenn die Vorlage das
     * Modul nicht erklärt.
     */
    public function modulePath(string $module): ?string
    {
        return $this->modules[$module] ?? null;
    }

    /**
     * Artefaktpfade für Formular und Bestätigung, wenn das Modul mit
     * view html erklärt ist; sonst null (Darstellung per Twig).
     *
     * @return array{form: string, sent: string}|null
     */
    public function moduleHtml(string $module): ?array
    {
        return $this->moduleHtml[$module] ?? null;
    }

    /**
     * Artefaktpfade der Laufzeitseiten unter var/cache/html, wenn die
     * Vorlage den Block views erklärt: Sprachauswahl ohne Platzhalter,
     * Fehlerseite mit {lang}, Fehlerseite ohne Sprache
     * (error_all_langs, optional, ohne Platzhalter; sonst null). Ohne
     * Block null (Darstellung per Twig).
     *
     * @return array{
     *     lang_select: string,
     *     error: string,
     *     error_all_langs: ?string
     * }|null
     */
    public function views(): ?array
    {
        return $this->views;
    }

    /**
     * Seiten in Dateireihenfolge; private_artifact ist das Muster des
     * privaten Artefakts ({profile}, {lang}) oder null.
     *
     * @return list<array{
     *     path: string, artifact: string, private_artifact: ?string
     * }>
     */
    public function pages(): array
    {
        return $this->pages;
    }

    /**
     * Token-Seiten: Seiten mit private_artifact.
     *
     * @return list<array{
     *     path: string, artifact: string, private_artifact: string
     * }>
     */
    public function tokenPages(): array
    {
        $pages = [];
        foreach ($this->pages as $page) {
            $private = $page['private_artifact'];
            if ($private !== null) {
                $pages[] = ['private_artifact' => $private] + $page;
            }
        }
        return $pages;
    }
}
