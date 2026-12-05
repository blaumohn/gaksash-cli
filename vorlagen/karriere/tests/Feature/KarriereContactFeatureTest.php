<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Vorlage\Karriere\Site\ContactContentRenderer;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Kontaktformular der Karriere-Vorlage: Keep-Markierungen,
 * Reload-Hinweis aus labels.json und Keep-Skript, auch mit Basispfad.
 */
final class KarriereContactFeatureTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->generateContactTemplate();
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
        $file = $this->pipelineFile('dev');
        $patched = preg_replace(
            '/^(\s*APP_BASE_PATH:\s*).*$/m',
            '${1}"' . $basePath . '"',
            (string) file_get_contents($file),
            1,
            $count
        );
        $this->assertSame(1, $count);
        file_put_contents($file, (string) $patched);
        $config = $this->pipelineConfig();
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
}
