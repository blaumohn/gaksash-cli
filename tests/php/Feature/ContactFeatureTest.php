<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PipelineConfigSpec\PipelineConfig;
use Psr\Http\Message\ResponseInterface;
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

    /** @return iterable<string, array{string, string}> */
    public static function reloadHintLanguages(): iterable
    {
        yield 'de' => [
            'de',
            'Ohne JavaScript gehen Ihre Eingaben beim Neuladen der '
                . 'Seite verloren.',
        ];
        yield 'es' => [
            'es',
            'Sin JavaScript, sus datos se pierden al recargar la '
                . 'página.',
        ];
    }

    #[DataProvider('reloadHintLanguages')]
    public function testContactFormCarriesKeepMarkersAndReloadHint(
        string $lang,
        string $hint
    ): void {
        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', "/contact?lang={$lang}")
        );

        $this->assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $form = $this->single($xpath, '//form[@data-contact-form]');
        $this->assertSame(
            'name email message',
            $form->getAttribute('data-contact-fields')
        );
        $this->assertSame(
            $hint,
            trim($this->single($xpath, '//form//noscript')->textContent)
        );
        $this->assertSame(
            $this->reloadHint($lang),
            $hint
        );
        $this->assertKeepScript($xpath, '/js/contact-keep.js');
    }

    public function testConfirmationCarriesDoneMarkerAndScript(): void
    {
        $response = $this->app()->handle(
            $this->validPost('203.0.113.22', '/contact?lang=de')
        );

        $this->assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->single($xpath, '//*[@data-contact-done]');
        $this->assertKeepScript($xpath, '/js/contact-keep.js');
    }

    public function testBasePathKeepsScriptAndStorageKeyAligned(): void
    {
        $this->compileBasePath('/sub');

        $form = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/sub/contact?lang=de')
        );
        $this->assertSame(200, $form->getStatusCode());
        $formXpath = $this->xpath($form);
        $this->assertKeepScript($formXpath, '/sub/js/contact-keep.js');
        $action = $this->single(
            $formXpath,
            '//form[@data-contact-form]'
        )->getAttribute('action');
        $actionPath = parse_url($action, PHP_URL_PATH);
        $this->assertSame('/sub/contact', $actionPath);

        $postPath = '/sub/contact';
        $sent = $this->app()->handle(
            $this->validPost('203.0.113.23', $postPath . '?lang=de')
        );
        $this->assertSame(200, $sent->getStatusCode());
        $sentXpath = $this->xpath($sent);
        $this->single($sentXpath, '//*[@data-contact-done]');
        $this->assertKeepScript($sentXpath, '/sub/js/contact-keep.js');
        $this->assertSame($actionPath, $postPath);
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

    /** @return iterable<string, array{string, string}> */
    public static function pageLangs(): iterable
    {
        yield 'de' => ['de', '203.0.113.30'];
        yield 'es' => ['es', '203.0.113.31'];
    }

    #[DataProvider('pageLangs')]
    public function testContactFormCarriesRequestLanguage(
        string $lang
    ): void {
        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', "/contact?lang={$lang}")
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertHtmlLang($lang, $response);
    }

    #[DataProvider('pageLangs')]
    public function testConfirmationCarriesRequestLanguage(
        string $lang,
        string $ip
    ): void {
        $response = $this->app()->handle(
            $this->validPost($ip, "/contact?lang={$lang}")
        );

        $this->assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->single($xpath, '//*[@data-contact-done]');
        $this->assertHtmlLang($lang, $response);
    }

    #[DataProvider('pageLangs')]
    public function testRateLimitPageCarriesRequestLanguage(
        string $lang,
        string $ip
    ): void {
        $app = $this->app();
        for ($i = 1; $i <= 21; $i++) {
            $response = $app->handle(
                (new ServerRequestFactory())->createServerRequest(
                    'GET',
                    "/contact?lang={$lang}",
                    ['REMOTE_ADDR' => $ip]
                )
            );
        }

        $this->assertSame(429, $response->getStatusCode());
        $this->assertHtmlLang($lang, $response);
    }

    private function assertHtmlLang(
        string $lang,
        ResponseInterface $response
    ): void {
        $html = $this->single($this->xpath($response), '/html');
        $this->assertSame($lang, $html->getAttribute('lang'));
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

    private function validPost(
        string $ip,
        string $uri
    ): \Psr\Http\Message\ServerRequestInterface {
        $challenge = $this->buildCaptchaService()
            ->createChallenge($this->ipHashFor($ip));
        return (new ServerRequestFactory())
            ->createServerRequest('POST', $uri, ['REMOTE_ADDR' => $ip])
            ->withParsedBody([
                'name' => 'Erika Muster',
                'email' => 'erika@example.com',
                'message' => 'Guten Tag',
                'captcha_id' => $challenge['captcha_id'],
                'captcha_answer' => $challenge['solution_text'],
            ]);
    }

    private function compileBasePath(string $basePath): void
    {
        $file = $this->root . '/src/resources/pipeline-config/dev.yaml';
        $patched = preg_replace(
            '/^(\s*APP_BASE_PATH:\s*).*$/m',
            '${1}"' . $basePath . '"',
            (string) file_get_contents($file),
            1,
            $count
        );
        $this->assertSame(1, $count);
        file_put_contents($file, (string) $patched);
        $config = new PipelineConfig(
            $this->root,
            'src/resources/pipeline-config'
        );
        $config->compile('dev', 'runtime');
    }

    private function reloadHint(string $lang): string
    {
        $labels = json_decode(
            (string) file_get_contents(
                $this->templateRoot() . '/build/labels.json'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $hint = $labels['contact']['childLabels']['reload_hint'];
        return $hint['value'][$lang];
    }

    private function assertKeepScript(
        DOMXPath $xpath,
        string $src
    ): void {
        $scripts = [];
        foreach ($xpath->query('//script[@src]') ?: [] as $script) {
            if (
                $script instanceof DOMElement
                && str_ends_with(
                    $script->getAttribute('src'),
                    'contact-keep.js'
                )
            ) {
                $scripts[] = $script;
            }
        }
        $this->assertCount(1, $scripts);
        $this->assertSame($src, $scripts[0]->getAttribute('src'));
        $this->assertTrue($scripts[0]->hasAttribute('defer'));
    }

    private function single(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $node);
        return $node;
    }

    private function xpath(ResponseInterface $response): DOMXPath
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8">' . (string) $response->getBody()
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($doc);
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
