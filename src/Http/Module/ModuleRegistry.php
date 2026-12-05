<?php

namespace App\Http\Module;

use App\Http\AppContext;
use App\Http\Task\TaskHandler;
use RuntimeException;

/** Gerüst-Module nach Name, wie sie modules in site.yaml nennt. */
final class ModuleRegistry
{
    /** Namen der Gerüst-Module; SiteDefinition::KNOWN_MODULES. */
    public const NAMES = ['contact'];

    /** @var array<string, class-string<SiteModule>> */
    public const MODULES = ['contact' => ContactModule::class];

    /** @param array<string, class-string<SiteModule>> $modules */
    public function __construct(
        private readonly array $modules = self::MODULES
    ) {
    }

    public function module(string $name): SiteModule
    {
        $class = $this->modules[$name] ?? null;
        if ($class === null) {
            throw new RuntimeException("Unbekanntes Modul {$name}");
        }
        return new $class();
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
        foreach ($entries as $entry) {
            $module = $this->module((string) $entry['module']);
            foreach ($module->taskHandlers($context, $entry) as $handler) {
                $handlers[] = $handler;
            }
        }
        return $handlers;
    }
}
