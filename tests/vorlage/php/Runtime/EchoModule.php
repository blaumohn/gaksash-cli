<?php

namespace Testvorlage\Runtime;

use Gaksash\Runtime\Module\SiteModule;
use Gaksash\Runtime\Runtime;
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
        Runtime $runtime,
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
        })->add($runtime->lang());
    }

    /** @param array<string, mixed> $entry Eintrag aus modules in site.yaml */
    public function taskHandlers(Runtime $runtime, array $entry): array
    {
        return [new EchoTaskHandler()];
    }
}
