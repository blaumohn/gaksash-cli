<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Yaml\Yaml;

/**
 * Laufzeit-Module aus modules der Site-Definition: Routes meldet nur
 * erklärte Module an; ein unbekannter Name bricht den Start ab.
 */
final class SiteModuleFeatureTest extends FeatureTestCase
{
    private const SITE_FILE = '/vorlagen/karriere/build/site.yaml';

    public function testCaptchaPngIsNotFoundWithoutContactModule(): void
    {
        $this->writeModules(null);
        $app = $this->app();

        $challenge = $this->buildCaptchaService()
            ->createChallenge($this->ipHashFor('127.0.0.1'));
        $response = $this->request(
            $app,
            '/captcha.png?id=' . $challenge['captcha_id']
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse(
            $this->hasRouteName($app, 'captcha.png'),
            'captcha.png ohne Kontakt-Modul angemeldet'
        );
    }

    public function testContactModuleRegistersCaptchaPng(): void
    {
        $this->writeModules([
            ['module' => 'contact', 'path' => '/kontakt'],
        ]);
        $app = $this->app();

        $challenge = $this->buildCaptchaService()
            ->createChallenge($this->ipHashFor('127.0.0.1'));
        $response = $this->request(
            $app,
            '/captcha.png?id=' . $challenge['captcha_id']
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->hasRouteName($app, 'captcha.png'));
    }

    public function testUnknownModuleAbortsStart(): void
    {
        $this->writeModules([
            ['module' => 'newsletter', 'path' => '/n'],
        ]);

        try {
            $this->app();
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            self::assertSame(
                'Site-Definition: unbekanntes Modul newsletter in '
                    . 'modules[0] (' . $this->root . self::SITE_FILE . ')',
                $e->getMessage()
            );
        }
    }

    /** @param list<array{module: string, path: string}>|null $modules */
    private function writeModules(?array $modules): void
    {
        $path = $this->root . self::SITE_FILE;
        $site = Yaml::parseFile($path);
        unset($site['modules']);
        if ($modules !== null) {
            $site['modules'] = $modules;
        }
        file_put_contents($path, Yaml::dump($site, 4));
    }

    /** @param App<ContainerInterface|null> $app */
    private function hasRouteName(App $app, string $name): bool
    {
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            if ($route->getName() === $name) {
                return true;
            }
        }
        return false;
    }

    /** @param App<ContainerInterface|null> $app */
    private function request(App $app, string $url): ResponseInterface
    {
        return $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', $url)
        );
    }
}
