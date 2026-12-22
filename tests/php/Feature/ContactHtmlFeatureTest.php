<?php

declare(strict_types=1);

use Gaksash\Runtime\Contact\ContactForm;
use Gaksash\Runtime\Contact\ContactMessages;
use PipelineConfigSpec\PipelineConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Yaml\Yaml;

/**
 * Kontakt-Modul im HTML-Modus: Die Test-Vorlage erklärt view html, das
 * Formular- und Bestätigungs-HTML der Testdaten entsteht ohne Twig und
 * liegt direkt unter var/cache/html. Eine Kontakt-Twig-Vorlage gibt es
 * nicht.
 */
final class ContactHtmlFeatureTest extends FeatureTestCase
{
    private const FIXTURES =
        '/tests/php/Feature/fixtures/contact-html/';
    private const MODULE_PATH = '/kontakt';
    private const LANGS = ['de', 'en'];

    protected function setUp(): void
    {
        parent::setUp();
        // Kontakt-Twig aus dem Rendern der Testvorlage in setUp: Im
        // HTML-Modus entsteht keine.
        $this->removeDir($this->root . '/var/cache/templates/contact');
        $this->writeHtmlSiteDefinition();
        foreach (self::LANGS as $lang) {
            $this->placeArtifact($lang, 'form');
            $this->placeArtifact($lang, 'sent');
        }
    }

    public function testRunsWithoutContactTwig(): void
    {
        self::assertDirectoryDoesNotExist(
            $this->root . '/var/cache/templates/contact'
        );
        $response = $this->get('de');
        self::assertSame(200, $response->getStatusCode());
        self::assertDirectoryDoesNotExist(
            $this->root . '/var/cache/templates/contact'
        );
    }

    public function testGetShowsCaptchaAndEmptyForm(): void
    {
        $response = $this->get('de');

        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $captchaId = $this->inputValue($xpath, 'captcha_id');
        self::assertNotSame('', $captchaId);
        self::assertNotNull(
            $this->buildCaptchaService()->getChallenge($captchaId)
        );
        self::assertSame(
            '/captcha.png?id=' . $captchaId,
            $this->attr($xpath, '//img[@data-contact-captcha]', 'src')
        );
        $error = $this->element($xpath, '//*[@data-contact-error]');
        self::assertSame('', $error->textContent);
        self::assertTrue($error->hasAttribute('hidden'));
        self::assertSame('', $this->inputValue($xpath, 'name'));
        self::assertSame('', $this->inputValue($xpath, 'email'));
        self::assertSame('', $this->textarea($xpath, 'message'));
        self::assertSame(
            self::MODULE_PATH,
            $this->attr($xpath, '//form[@data-contact-form]', 'action')
        );
        self::assertSame(
            'Kontakt aus dem Generator',
            $this->text($xpath, '//title')
        );
    }

    public function testActionCarriesBasePath(): void
    {
        $this->compileWith('APP_BASE_PATH', '"/basis"');

        $response = $this->app()->handle(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                '/basis' . self::MODULE_PATH . '?lang=de'
            )
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            '/basis' . self::MODULE_PATH,
            $this->attr(
                $this->xpath($response),
                '//form[@data-contact-form]',
                'action'
            )
        );
    }

    public function testFailedPostShowsValuesAndMessage(): void
    {
        $ip = '203.0.113.40';
        $challenge = $this->challengeFor($ip);

        $response = $this->post($ip, 'en', [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'message' => 'Hola',
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => 'wrong',
        ]);

        self::assertSame(400, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame(
            'Max Mustermann',
            $this->inputValue($xpath, 'name')
        );
        self::assertSame(
            'max@example.com',
            $this->inputValue($xpath, 'email')
        );
        self::assertSame('Hola', $this->textarea($xpath, 'message'));
        $error = $this->element($xpath, '//*[@data-contact-error]');
        self::assertSame(
            $this->messages()->text('invalid', 'en'),
            $error->textContent
        );
        self::assertFalse($error->hasAttribute('hidden'));
        $newId = $this->inputValue($xpath, 'captcha_id');
        self::assertNotSame($challenge['captcha_id'], $newId);
        self::assertSame(
            '',
            $this->inputValue($xpath, 'captcha_answer')
        );
    }

    public function testFailedPostEscapesValues(): void
    {
        $ip = '203.0.113.41';
        $challenge = $this->challengeFor($ip);
        $name = '<b>"x"&y</b>';
        $message = '<script>"m"&n</script>';

        $response = $this->post($ip, 'de', [
            'name' => $name,
            'email' => 'max@example.com',
            'message' => $message,
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => 'wrong',
        ]);

        self::assertSame(400, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringNotContainsString($name, $body);
        self::assertStringNotContainsString($message, $body);
        $xpath = $this->xpath($response);
        self::assertSame(
            $name,
            $this->inputValue($xpath, 'name')
        );
        self::assertSame(
            $message,
            $this->textarea($xpath, 'message')
        );
    }

    public function testValidPostSendsAndShowsConfirmation(): void
    {
        $ip = '203.0.113.42';
        $challenge = $this->challengeFor($ip);

        $response = $this->post($ip, 'de', [
            'name' => 'Erika & <Co>',
            'email' => 'erika@example.com',
            'message' => 'Grüße aus Köln',
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => $challenge['solution_text'],
        ]);

        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame(
            'Danke aus dem Generator',
            $this->text($xpath, '//title')
        );
        self::assertSame(
            'Erika & <Co>',
            $this->text($xpath, '//*[@data-contact-sent="name"]')
        );
        self::assertSame(
            'erika@example.com',
            $this->text($xpath, '//*[@data-contact-sent="email"]')
        );
        self::assertSame(
            'Grüße aus Köln',
            $this->text($xpath, '//*[@data-contact-sent="message"]')
        );
        self::assertStringNotContainsString(
            '<Co>',
            (string) $response->getBody()
        );
    }

    public function testMissingFormArtifactAnswers500(): void
    {
        unlink($this->root . '/var/cache/html/contact/de/form.html');
        $this->compileWith('APP_LOG_CHANNEL', 'file');

        $response = $this->get('de');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString(
            'Kontakt-HTML fehlt: contact/de/form.html',
            $this->errorLog()
        );
    }

    /**
     * Grenze aus dem Design: Die Mail geht vor dem Rendern der
     * Bestätigung hinaus. Die Ursache „Kontakt-HTML fehlt“ im
     * Fehlerlog entsteht erst nach erfolgreichem MailService::send;
     * ein Fehlschlag dort gäbe das Formular mit send_failed zurück.
     */
    public function testMissingSentArtifactAnswers500AfterMail(): void
    {
        unlink($this->root . '/var/cache/html/contact/de/sent.html');
        $this->compileWith('APP_LOG_CHANNEL', 'file');
        $ip = '203.0.113.43';
        $challenge = $this->challengeFor($ip);

        $response = $this->post($ip, 'de', [
            'name' => 'Erika Muster',
            'email' => 'erika@example.com',
            'message' => 'Guten Tag',
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => $challenge['solution_text'],
        ]);

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString(
            'Kontakt-HTML fehlt: contact/de/sent.html',
            $this->errorLog()
        );
        $body = (string) $response->getBody();
        self::assertStringNotContainsString('data-contact-form', $body);
        self::assertStringNotContainsString(
            $this->messages()->text('send_failed', 'de'),
            $body
        );
    }

    private function writeHtmlSiteDefinition(): void
    {
        $site = [
            'modules' => [[
                'module' => 'contact',
                'path' => self::MODULE_PATH,
                'view' => 'html',
                'form' => 'contact/{lang}/form.html',
                'sent' => 'contact/{lang}/sent.html',
            ]],
            'pages' => [
                ['path' => '/', 'artifact' => 'home/{lang}/index.html'],
            ],
        ];
        file_put_contents(
            $this->templateRoot() . '/build/site.yaml',
            Yaml::dump($site, 4)
        );
    }

    private function placeArtifact(string $lang, string $kind): void
    {
        $this->copyFile(
            $this->projectRoot() . self::FIXTURES . $kind . '.html',
            $this->root . "/var/cache/html/contact/{$lang}/{$kind}.html"
        );
    }

    /** Setzt einen Wert in dev.yaml des Test-Roots, kompiliert neu. */
    private function compileWith(string $key, string $value): void
    {
        $file = $this->pipelineFile('dev');
        $yaml = (string) file_get_contents($file);
        $patched = preg_replace(
            '/^(\s*' . preg_quote($key, '/') . ':\s*).*$/m',
            '${1}' . $value,
            $yaml,
            1,
            $count
        );
        self::assertSame(1, $count);
        file_put_contents($file, (string) $patched);
        $config = $this->pipelineConfig();
        $config->compile('dev', 'runtime');
    }

    private function errorLog(): string
    {
        $path = $this->root . '/var/log/error.log';
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    private function messages(): ContactMessages
    {
        $form = ContactForm::load(
            $this->templateRoot(),
            $this->runtimeRoot()
        );
        return ContactMessages::load(
            $this->templateRoot(),
            $this->runtimeRoot(),
            $form,
            self::LANGS
        );
    }

    /** @return array{captcha_id: string, solution_text: string} */
    private function challengeFor(string $ip): array
    {
        return $this->buildCaptchaService()
            ->createChallenge($this->ipHashFor($ip));
    }

    private function get(string $lang): ResponseInterface
    {
        return $this->app()->handle(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                self::MODULE_PATH . "?lang={$lang}"
            )
        );
    }

    /** @param array<string, string> $body */
    private function post(
        string $ip,
        string $lang,
        array $body
    ): ResponseInterface {
        return $this->app()->handle(
            $this->postRequest($ip, $lang, $body)
        );
    }

    /** @param array<string, string> $body */
    private function postRequest(
        string $ip,
        string $lang,
        array $body
    ): ServerRequestInterface {
        return (new ServerRequestFactory())
            ->createServerRequest(
                'POST',
                self::MODULE_PATH . "?lang={$lang}",
                ['REMOTE_ADDR' => $ip]
            )
            ->withParsedBody($body);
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

    private function element(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        return $node;
    }

    private function attr(
        DOMXPath $xpath,
        string $query,
        string $name
    ): string {
        return $this->element($xpath, $query)->getAttribute($name);
    }

    private function inputValue(DOMXPath $xpath, string $name): string
    {
        $query = "//input[@name=\"{$name}\"]";
        return $this->attr($xpath, $query, 'value');
    }

    private function textarea(DOMXPath $xpath, string $name): string
    {
        return $this->text($xpath, "//textarea[@name=\"{$name}\"]");
    }

    private function text(DOMXPath $xpath, string $query): string
    {
        return $this->element($xpath, $query)->textContent;
    }
}
