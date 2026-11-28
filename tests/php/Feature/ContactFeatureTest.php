<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use Vorlage\Karriere\Site\ContactContentRenderer;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Output\NullOutput;

final class ContactFeatureTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->copyContactResource();
        $this->generateContactTemplate();
    }

    private function copyContactResource(): void
    {
        $src = $this->projectRoot() . '/vorlagen/karriere/contact/contact.yaml';
        $dest = $this->root . '/vorlagen/karriere/contact/contact.yaml';
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0775, true);
        }
        copy($src, $dest);
    }

    private function generateContactTemplate(): void
    {
        $config = new ConfigValues([
            'CONTENT_LANGS' => 'de,es',
            'CONTENT_PATH' => 'vorlagen/karriere/fixtures',
            'APP_BASE_PATH' => '/',
        ]);
        $renderer = new ContactContentRenderer(
            $config,
            $this->root,
            $this->templateRoot()
        );
        $renderer->render(new NullOutput());
    }

    public function testContactRendererRejectsEmptyContentLangs(): void
    {
        $config = new ConfigValues([
            'CONTENT_LANGS' => ' , ',
            'CONTENT_PATH' => 'vorlagen/karriere/fixtures',
            'APP_BASE_PATH' => '/',
        ]);
        $renderer = new ContactContentRenderer(
            $config,
            $this->root,
            $this->templateRoot()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Konfiguration ungültig: CONTENT_LANGS');

        $renderer->render(new NullOutput());
    }

    public function testContactFormRenders(): void
    {
        $app = $this->app();

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/contact?lang=de');
        $response = $app->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('/captcha.png?id=', $body);
        $captchaId = $this->extractCaptchaId($body);
        $statePath = $this->captchaStatePath($captchaId);

        $this->assertFileExists($statePath);
        $this->assertStringContainsString(
            'solution_text',
            (string) file_get_contents($statePath)
        );
    }

    public function testContactFormKeepsValuesOnError(): void
    {
        $app = $this->app();

        $service = $this->buildCaptchaService();
        $ip = '203.0.113.10';
        $ipHash = $this->ipHashFor($ip);
        $challenge = $service->createChallenge($ipHash);

        $server = ['REMOTE_ADDR' => $ip];
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/contact?lang=de', $server)
            ->withParsedBody([
                'name' => 'Max Mustermann',
                'email' => 'max@example.com',
                'message' => 'Test Nachricht',
                'captcha_id' => $challenge['captcha_id'],
                'captcha_answer' => 'wrong',
            ]);

        $response = $app->handle($request);

        $this->assertSame(400, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString(
            'value="Max Mustermann"',
            $body
        );
        $this->assertStringContainsString(
            'value="max@example.com"',
            $body
        );
        $this->assertStringContainsString('Test Nachricht', $body);
    }

    public function testDeployHintWhenContactSessionIsGone(): void
    {
        $app = $this->app();
        $ip = '203.0.113.12';

        $captchaId = bin2hex(random_bytes(16)) . '_' . time();

        $server = ['REMOTE_ADDR' => $ip];
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/contact?lang=de', $server)
            ->withParsedBody([
                'name' => 'Max Mustermann',
                'email' => 'max@example.com',
                'message' => 'Test Nachricht',
                'captcha_id' => $captchaId,
                'captcha_answer' => 'ABCDEF',
            ]);

        $response = $app->handle($request);

        $this->assertSame(400, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('aktualisiert', $body);
    }

    public function testContactSubmitSuccess(): void
    {
        $app = $this->app();

        $service = $this->buildCaptchaService();
        $ip = '203.0.113.11';
        $ipHash = $this->ipHashFor($ip);
        $challenge = $service->createChallenge($ipHash);

        $server = ['REMOTE_ADDR' => $ip];
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/contact?lang=de', $server)
            ->withParsedBody([
                'name' => 'Max Mustermann',
                'email' => 'max@example.com',
                'message' => 'Test Nachricht',
                'captcha_id' => $challenge['captcha_id'],
                'captcha_answer' => $challenge['solution_text'],
            ]);

        $response = $app->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString('Danke', $body);
    }

    public function testInvalidSubmitShowsSpanishMessage(): void
    {
        $app = $this->app();
        $service = $this->buildCaptchaService();
        $ip = '203.0.113.20';
        $challenge = $service->createChallenge($this->ipHashFor($ip));

        $response = $app->handle($this->post($ip, 'es', [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'message' => 'Hola',
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => 'wrong',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString(
            'Por favor, rellene todos los campos correctamente.',
            $body
        );
        $this->assertStringContainsString(
            '<title>Contacto</title>',
            $body
        );
    }

    public function testContactFormTitleFollowsLanguage(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/contact?lang=es');
        $response = $this->app()->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(
            '<title>Contacto</title>',
            (string) $response->getBody()
        );
    }

    public function testConfirmationShowsSentValuesByFieldName(): void
    {
        $app = $this->app();
        $service = $this->buildCaptchaService();
        $ip = '203.0.113.21';
        $challenge = $service->createChallenge($this->ipHashFor($ip));

        $response = $app->handle($this->post($ip, 'de', [
            'name' => 'Erika Muster',
            'email' => 'erika@example.com',
            'message' => 'Guten Tag',
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => $challenge['solution_text'],
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString(
            '<title>Kontakt</title>',
            $body
        );
        foreach (
            [
                '<dt>Name</dt><dd>Erika Muster</dd>',
                '<dt>E-Mail</dt><dd>erika@example.com</dd>',
                '<dt>Nachricht</dt><dd>Guten Tag</dd>',
            ] as $row
        ) {
            $this->assertStringContainsString($row, $body);
        }
    }

    public function testRateLimitTitlesFollowLanguage(): void
    {
        $app = $this->app();
        $ip = '203.0.113.22';
        $title = '<title>Demasiadas solicitudes</title>';

        for ($i = 1; $i <= 6; $i++) {
            $response = $app->handle($this->post($ip, 'es', []));
        }
        $this->assertSame(429, $response->getStatusCode());
        $this->assertStringContainsString(
            $title,
            (string) $response->getBody()
        );

        $server = ['REMOTE_ADDR' => $ip];
        for ($i = 1; $i <= 21; $i++) {
            $response = $app->handle(
                (new ServerRequestFactory())->createServerRequest(
                    'GET',
                    '/contact?lang=es',
                    $server
                )
            );
        }
        $this->assertSame(429, $response->getStatusCode());
        $this->assertStringContainsString(
            $title,
            (string) $response->getBody()
        );
    }

    /** @param array<string, string> $body */
    private function post(
        string $ip,
        string $lang,
        array $body
    ): \Psr\Http\Message\ServerRequestInterface {
        return (new ServerRequestFactory())
            ->createServerRequest(
                'POST',
                "/contact?lang={$lang}",
                ['REMOTE_ADDR' => $ip]
            )
            ->withParsedBody($body);
    }

    private function extractCaptchaId(string $body): string
    {
        $matches = [];
        $pattern = '/name="captcha_id" value="([^"]+)"/';
        $this->assertSame(1, preg_match($pattern, $body, $matches));
        return $matches[1];
    }

    private function captchaStatePath(string $captchaId): string
    {
        return $this->root
            . '/var/tmp/captcha/'
            . $captchaId
            . '.json';
    }
}
