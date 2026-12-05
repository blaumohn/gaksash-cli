<?php

namespace App\Http;

use App\Http\Actions\PageAction;
use App\Http\Actions\TaskAction;
use App\Http\Middleware\LangMiddleware;
use App\Http\Middleware\TokenViewMiddleware;
use App\Http\Module\ModuleRegistry;
use Slim\App;
use Slim\Interfaces\RouteCollectorProxyInterface;

final class Routes
{
    /**
     * Erklärte Module, dann Seiten, dann /tasks/dispatch (Kern, der
     * Deploy braucht den Aufgabenkanal immer). Ein Modul der Vorlage
     * (Klassenname) meldet seine Wege relativ in einer Routengruppe am
     * erklärten Pfad an; ein Gerüst-Modul meldet sie selbst an.
     */
    public static function register(App $app, AppContext $context): void
    {
        $site = $context->site;
        $modules = new ModuleRegistry(templateRoot: $context->templateRoot);
        foreach ($site->modules() as $index => $entry) {
            $name = (string) $entry['module'];
            $module = $modules->module($name, $index);
            if (!ModuleRegistry::isClassName($name)) {
                $module->register($app, $context, $entry);
                continue;
            }
            $app->group(
                (string) $entry['path'],
                static function (
                    RouteCollectorProxyInterface $group
                ) use ($module, $context, $entry): void {
                    $module->register($group, $context, $entry);
                }
            );
        }

        $lang = new LangMiddleware($context);
        foreach ($site->pages() as $page) {
            $path = str_replace('{slug}', '{slug:[A-Za-z0-9_-]+}', $page['path']);
            $route = $app->get($path, new PageAction($context, $page['artifact']));
            if ($page['private_artifact'] !== null) {
                $route->add(new TokenViewMiddleware(
                    $context,
                    $page['private_artifact']
                ));
            }
            $route->add($lang);
        }

        $app->get('/tasks/dispatch', new TaskAction($context))
            ->setName('task.dispatch');
    }
}
