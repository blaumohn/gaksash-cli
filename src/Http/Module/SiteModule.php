<?php

namespace App\Http\Module;

use App\Http\AppContext;
use App\Http\Task\TaskHandler;
use Psr\Container\ContainerInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;

/**
 * Laufzeit-Modul, das eine Vorlage in modules ihrer Site-Definition
 * erklärt. Routes meldet jedes erklärte Modul an, der TaskRunner nimmt
 * seine Task-Handler auf.
 */
interface SiteModule
{
    /**
     * @param RouteCollectorProxyInterface<ContainerInterface|null> $routes
     * @param array<string, mixed> $entry Eintrag aus modules in site.yaml
     */
    public function register(
        RouteCollectorProxyInterface $routes,
        AppContext $context,
        array $entry
    ): void;

    /**
     * @param array<string, mixed> $entry Eintrag aus modules in site.yaml
     * @return list<TaskHandler>
     */
    public function taskHandlers(AppContext $context, array $entry): array;
}
