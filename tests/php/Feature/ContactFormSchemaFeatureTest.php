<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Yaml\Yaml;

/** Kontakt-Modul nach dem Formularschema der Vorlage. */
final class ContactFormSchemaFeatureTest extends FeatureTestCase
{
    private const FORM_FILE = '/build/contact-form.yaml';
    private const MESSAGES_FILE = '/contact/contact.yaml';
    private const SITE_FILE = '/build/site.yaml';

    public function testOptionalFieldsMayBeMissing(): void
    {
        $this->writeForm([
            ['name' => 'name', 'type' => 'text', 'required' => true],
            ['name' => 'email', 'type' => 'email', 'required' => true],
            ['name' => 'message', 'type' => 'textarea'],
            ['name' => 'phone', 'type' => 'text'],
        ]);
        $this->addMailLabel('phone', 'Telefon');

        $response = $this->submit($this->app(), '203.0.113.30', [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(
            'Max Mustermann',
            (string) $response->getBody()
        );
    }

    public function testUnknownPostFieldIsIgnored(): void
    {
        $response = $this->submit($this->app(), '203.0.113.31', [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'message' => 'Hallo',
            'foo' => 'bar',
        ]);

        self::assertSame(200, $response->getStatusCode());
    }

    /** @return iterable<string, array{?string, string}> */
    public static function brokenFormSchemas(): iterable
    {
        yield 'Datei fehlt' => [null, 'Formularschema fehlt'];
        yield 'YAML-Fehler' => ["fields: [\n  - x", 'YAML-Fehler'];
        yield 'unbekannte Art' => [
            "fields:\n  - name: phone\n    type: phone\n",
            'Formularschema ungültig',
        ];
    }

    /** @dataProvider brokenFormSchemas */
    public function testBrokenFormSchemaStopsAppBuild(
        ?string $yaml,
        string $reason
    ): void {
        $path = $this->templateRoot() . self::FORM_FILE;
        $yaml === null
            ? unlink($path)
            : file_put_contents($path, $yaml);

        try {
            $this->app();
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        self::assertStringContainsString($path, $message);
        self::assertStringContainsString($reason, $message);
    }

    public function testSiteWithoutContactNeedsNoContactFiles(): void
    {
        $site = $this->templateRoot() . self::SITE_FILE;
        $data = Yaml::parseFile($site);
        unset($data['modules']);
        file_put_contents($site, Yaml::dump($data, 4));
        unlink($this->templateRoot() . self::FORM_FILE);
        $messages = $this->templateRoot() . self::MESSAGES_FILE;
        // Meldungen ohne messages: nur der Mail-Teil bleibt.
        $mail = Yaml::parseFile($messages)['mail'];
        file_put_contents(
            $messages,
            Yaml::dump(['mail' => $mail], 4)
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/kontakt?lang=de');
        $response = $this->app()->handle($request);

        self::assertSame(404, $response->getStatusCode());
    }

    /** @param array<string, string> $fields */
    private function submit(
        App $app,
        string $ip,
        array $fields
    ): ResponseInterface {
        $service = $this->buildCaptchaService();
        $challenge = $service->createChallenge($this->ipHashFor($ip));
        $request = (new ServerRequestFactory())
            ->createServerRequest(
                'POST',
                '/kontakt?lang=de',
                ['REMOTE_ADDR' => $ip]
            )
            ->withParsedBody($fields + [
                'captcha_id' => $challenge['captcha_id'],
                'captcha_answer' => $challenge['solution_text'],
            ]);
        return $app->handle($request);
    }

    /** @param list<array<string, string|bool>> $fields */
    private function writeForm(array $fields): void
    {
        file_put_contents(
            $this->templateRoot() . self::FORM_FILE,
            Yaml::dump(['fields' => $fields], 4, 2)
        );
    }

    private function addMailLabel(string $field, string $label): void
    {
        $path = $this->templateRoot() . self::MESSAGES_FILE;
        $data = Yaml::parseFile($path);
        $data['mail']['labels'][$field] = $label;
        file_put_contents($path, Yaml::dump($data, 6, 2));
    }
}
