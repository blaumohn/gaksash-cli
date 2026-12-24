<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Testvorlage\SeitenRenderer;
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
        $src = $this->templateSource() . '/contact/contact.yaml';
        $dest = $this->root . '/vorlage/contact/contact.yaml';
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0775, true);
        }
        copy($src, $dest);
    }

    private function generateContactTemplate(): void
    {
        $config = new ConfigValues([
            'CONTENT_LANGS' => 'de,en',
            'CONTENT_PATH' => self::CONTENT_PATH,
            'APP_BASE_PATH' => '/',
            'SITE_NAME' => 'Testinstanz',
        ]);
        $renderer = new SeitenRenderer(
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
            'CONTENT_PATH' => self::CONTENT_PATH,
            'APP_BASE_PATH' => '/',
            'SITE_NAME' => 'Testinstanz',
        ]);
        $renderer = new SeitenRenderer(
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
            ->createServerRequest('GET', '/kontakt?lang=de');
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
            ->createServerRequest('POST', '/kontakt?lang=de', $server)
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
            ->createServerRequest('POST', '/kontakt?lang=de', $server)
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
        $this->assertStringContainsString('Erneut absenden.', $body);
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
            ->createServerRequest('POST', '/kontakt?lang=de', $server)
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
        $this->assertStringContainsString(
            '<dd>Max Mustermann</dd>',
            $body
        );
    }

    public function testInvalidSubmitShowsEnglishMessage(): void
    {
        $app = $this->app();
        $service = $this->buildCaptchaService();
        $ip = '203.0.113.20';
        $challenge = $service->createChallenge($this->ipHashFor($ip));

        $response = $app->handle($this->post($ip, 'en', [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'message' => 'Hola',
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => 'wrong',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertStringContainsString(
            'Fill in all fields.',
            $body
        );
        $this->assertStringContainsString(
            '<title>Contact</title>',
            $body
        );
    }

    public function testContactFormTitleFollowsLanguage(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/kontakt?lang=en');
        $response = $this->app()->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(
            '<title>Contact</title>',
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
                '<dt>name</dt><dd>Erika Muster</dd>',
                '<dt>email</dt><dd>erika@example.com</dd>',
                '<dt>message</dt><dd>Guten Tag</dd>',
            ] as $row
        ) {
            $this->assertStringContainsString($row, $body);
        }
    }

    public function testRateLimitTitlesFollowLanguage(): void
    {
        $app = $this->app();
        $ip = '203.0.113.22';
        $title = '<title>Too many requests</title>';

        for ($i = 1; $i <= 6; $i++) {
            $response = $app->handle($this->post($ip, 'en', []));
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
                    '/kontakt?lang=en',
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
        yield 'en' => ['en', '203.0.113.31'];
    }

    #[DataProvider('pageLangs')]
    public function testContactFormCarriesRequestLanguage(
        string $lang
    ): void {
        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', "/kontakt?lang={$lang}")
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
            $this->validPost($ip, "/kontakt?lang={$lang}")
        );

        $this->assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->single($xpath, '//*[@data-kontakt-gesendet]');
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
                    "/kontakt?lang={$lang}",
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
                "/kontakt?lang={$lang}",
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
        $pattern = '/name="captcha_id"\s+value="([^"]+)"/';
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
