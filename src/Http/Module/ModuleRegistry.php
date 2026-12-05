<?php

namespace App\Http\Module;

use App\Http\AppContext;
use App\Http\Task\TaskHandler;
use RuntimeException;

/**
 * Module, wie sie modules in site.yaml nennt: Gerüst-Module nach Name,
 * Module der Vorlage nach Klassenname mit Namensraum. Eine Modulklasse
 * der Vorlage lädt der Einstieg autoload.php der Vorlagenwurzel, wie im
 * Build.
 */
final class ModuleRegistry
{
    /** Namen der Gerüst-Module; SiteDefinition::KNOWN_MODULES. */
    public const NAMES = ['contact'];

    /** @var array<string, class-string<SiteModule>> */
    public const MODULES = ['contact' => ContactModule::class];

    /** Einstieg der Vorlage für ihr PHP; auch BuildPlan lädt ihn. */
    public const AUTOLOAD_FILE = 'autoload.php';

    /**
     * @param array<string, class-string<SiteModule>> $modules
     * @param ?string $templateRoot aufgelöste Vorlagenwurzel; ohne Wert
     *     löst die Registry keine Modulklasse der Vorlage auf
     */
    public function __construct(
        private readonly array $modules = self::MODULES,
        private readonly ?string $templateRoot = null
    ) {
    }

    /** Ein Klassenname mit Namensraum statt eines Gerüst-Namens. */
    public static function isClassName(string $name): bool
    {
        return str_contains($name, '\\');
    }

    /**
     * @param int $index Stelle des Eintrags in modules, für Meldungen
     * @throws RuntimeException wenn das Modul unbekannt ist oder die
     *     Modulklasse der Vorlage fehlt oder SiteModule nicht erfüllt
     */
    public function module(string $name, int $index): SiteModule
    {
        $class = $this->modules[$name] ?? null;
        if ($class !== null) {
            return new $class();
        }
        if (!self::isClassName($name)) {
            throw new RuntimeException("Unbekanntes Modul {$name}");
        }
        return $this->templateModule($name, "modules[{$index}]");
    }

    /**
     * Task-Handler aller erklärten Module in Reihenfolge der Einträge.
     *
     * @param list<array<string, mixed>> $entries Einträge aus modules
     * @return list<TaskHandler>
     */
    public function taskHandlers(AppContext $context, array $entries): array
    {
        $handlers = [];
        foreach ($entries as $index => $entry) {
            $module = $this->module((string) $entry['module'], $index);
            foreach ($module->taskHandlers($context, $entry) as $handler) {
                $handlers[] = $handler;
            }
        }
        return $handlers;
    }

    private function templateModule(string $class, string $entry): SiteModule
    {
        $this->loadTemplateAutoload($class, $entry);
        if (!class_exists($class)) {
            throw new RuntimeException(
                "Laufzeit-Modul {$entry}: Klasse {$class} fehlt "
                    . "({$this->autoloadPath()})"
            );
        }
        if (!is_subclass_of($class, SiteModule::class)) {
            throw new RuntimeException(
                "Laufzeit-Modul {$entry}: Klasse {$class} erfüllt "
                    . SiteModule::class . ' nicht'
            );
        }
        return new $class();
    }

    private function loadTemplateAutoload(string $class, string $entry): void
    {
        $autoload = $this->autoloadPath();
        if ($this->templateRoot === null || !is_file($autoload)) {
            throw new RuntimeException(
                "Laufzeit-Modul {$entry}: Klasse {$class} braucht "
                    . "{$autoload}, die Datei fehlt"
            );
        }
        require_once $autoload;
    }

    private function autoloadPath(): string
    {
        return ($this->templateRoot ?? '<Vorlagenwurzel>') . '/'
            . self::AUTOLOAD_FILE;
    }
}
