<?php

namespace Testvorlage\Runtime;

use App\Http\AppContext;
use App\Http\Middleware\LangMiddleware;
use App\Http\Module\SiteModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;

/**
 * Laufzeit-Modul der Testvorlage: GET am erklärten Pfad antwortet mit
 * der erkannten Sprache der Anfrage (Sprachdienst des Gerüsts), der
 * Task-Handler echo schreibt sein Argument ins Ergebnis.
 */
final class EchoModule implements SiteModule
{
    /**
     * @param RouteCollectorProxyInterface<ContainerInterface|null> $routes
     *     Routengruppe am erklärten Pfad
     * @param array<string, mixed> $entry Eintrag aus modules in site.yaml
     */
    public function register(
        RouteCollectorProxyInterface $routes,
        AppContext $context,
        array $entry
    ): void {
        $routes->get('', static function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ): ResponseInterface {
            $response->getBody()->write(
                (string) $request->getAttribute('lang')
            );
            return $response->withHeader('Content-Type', 'text/plain');
        })->add(new LangMiddleware($context));
    }

    /** @param array<string, mixed> $entry Eintrag aus modules in site.yaml */
    public function taskHandlers(AppContext $context, array $entry): array
    {
        return [new EchoTaskHandler()];
    }
}
