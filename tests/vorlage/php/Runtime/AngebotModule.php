<?php

namespace Testvorlage\Runtime;

use Gaksash\Runtime\Contact\ContactForm;
use Gaksash\Runtime\Module\SiteModule;
use Gaksash\Runtime\Runtime;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;

/**
 * Laufzeit-Modul der Testvorlage nach Fall H3 („Angebot annehmen“):
 * eigene Routen, geschützt über die Fassade Runtime (tokenGate,
 * captchaGuard, rateLimit), ohne interne Klassen.
 *
 * - GET am erklärten Pfad: Angebot ansehen, nur mit gültigem Token.
 * - POST /annehmen: Angebot annehmen, mit CAPTCHA-Antwort und höchstens
 *   zwei Anfragen je Absender und Minute; die Felder liefert das eigene
 *   Formular angebot (build/angebot-form.yaml), neben dem Kontakt.
 * - Task-Handler angebot schreibt sein Argument ins Ergebnis.
 */
final class AngebotModule implements SiteModule
{
    private const FORM = 'angebot';
    private const ANNEHMEN_MAX = 2;
    private const ANNEHMEN_WINDOW = 60;

    /**
     * @param RouteCollectorProxyInterface<ContainerInterface|null>
     *     $routes Routengruppe am erklärten Pfad
     * @param array<string, mixed> $entry Eintrag aus modules in
     *     site.yaml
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
                'Angebot ansehen: ' . $request->getAttribute('lang')
            );
            return $response->withHeader('Content-Type', 'text/plain');
        })
            ->add($runtime->tokenGate())
            ->add($runtime->lang());

        // Slim führt die zuletzt hinzugefügte Middleware zuerst aus:
        // erst Sprache, dann Ratengrenze, dann CAPTCHA.
        $form = ContactForm::load(
            $runtime->templateRoot(),
            $runtime->packageRoot(),
            self::FORM
        );
        $routes->post('/annehmen', self::annehmen($form))
            ->add($runtime->captchaGuard())
            ->add($runtime->rateLimit(
                'annehmen',
                self::ANNEHMEN_MAX,
                self::ANNEHMEN_WINDOW
            ))
            ->add($runtime->lang());
    }

    /** @param array<string, mixed> $entry Eintrag aus site.yaml */
    public function taskHandlers(
        Runtime $runtime,
        array $entry
    ): array {
        return [new AngebotTaskHandler()];
    }

    private static function annehmen(ContactForm $form): \Closure
    {
        return static function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($form): ResponseInterface {
            $values = $form->extract((array) $request->getParsedBody());
            $valid = $form->isValid($values);
            $response->getBody()->write((string) json_encode([
                'felder' => array_column($form->fields(), 'name'),
                'gueltig' => $valid,
                'werte' => $values,
            ]));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus($valid ? 200 : 422);
        };
    }
}
