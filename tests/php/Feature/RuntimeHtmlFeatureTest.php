<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use Gaksash\Runtime\AppContext;
use Gaksash\Runtime\ConfigCompiled;
use Gaksash\Runtime\Contact\ContactForm;
use Gaksash\Runtime\Contact\ContactMessages;
use Gaksash\Runtime\ErrorHandler;
use Gaksash\Runtime\Lang\ErrorTexts;
use Gaksash\Runtime\Storage\StorageException;
use Gaksash\Runtime\Url\QueryString;
use Gaksash\Runtime\View\HtmlRuntimePageView;
use PHPUnit\Framework\Attributes\DataProvider;
use PipelineConfigSpec\PipelineConfig;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Runtime ohne Twig: Die Test-Vorlage vorlagen/ohne-twig hat kein
 * templates/ und erklärt views. Ein Befehl aus
 * tests/php/Feature/fixtures/runtime-html/ baut Sprachauswahl,
 * Fehlerseiten, Startseite und Kontakt-HTML; die Runtime liefert
 * Sprachauswahl, 500 und 429 aus diesen Artefakten.
 */
final class RuntimeHtmlFeatureTest extends FeatureTestCase
{
    private const OWN = 'vorlagen/ohne-twig';
    private const FIXTURES = 'tests/php/Feature/fixtures/runtime-html';
    private const CONTACT_FIXTURES =
        'tests/php/Feature/fixtures/contact-html';
    private const BOOM = 'Boom-Detail 84423';
    private const VIEWS = [
        'lang_select' => 'lang-select.html',
        'error' => 'error/{lang}.html',
    ];
    private const HTML_CONTACT = [
        'view' => 'html',
        'form' => 'contact/{lang}/form.html',
        'sent' => 'contact/{lang}/sent.html',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::FIXTURES, self::CONTACT_FIXTURES] as $dir) {
            $this->copyDir(
                $this->projectRoot() . '/' . $dir,
                $this->root . '/' . $dir
            );
        }
        $this->createOwnTemplate();
        $this->configure([
            'TEMPLATE_PATH' => self::OWN,
            'CONTENT_PATH' => self::OWN . '/inhalt',
            'APP_LOG_CHANNEL' => 'file',
        ]);
        $this->buildSite();
    }

    public function testStartsWithoutTwigAndServesPage(): void
    {
        self::assertDirectoryDoesNotExist(
            $this->ownRoot() . '/templates'
        );

        $response = $this->get('/?lang=de');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->root . '/var/cache/html/home/de/index.html',
            (string) $response->getBody()
        );
    }

    public function testContextBuildsNoTwig(): void
    {
        $context = $this->context();

        self::assertNull($context->twig);
        self::assertInstanceOf(
            HtmlRuntimePageView::class,
            $context->pageView
        );
    }

    public function testWithoutLangAnswersWithDeclaredLangSelect(): void
    {
        $response = $this->get('/');

        self::assertSame(300, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame(
            'Sprache wählen – Generator',
            $this->text($xpath, '//title')
        );
        self::assertSame(
            'Deutsch',
            $this->text($xpath, $this->link('de'))
        );
        self::assertSame(
            'English',
            $this->text($xpath, $this->link('en'))
        );
    }

    public function testLangSelectHrefWithoutOtherParameters(): void
    {
        $xpath = $this->xpath($this->get('/'));

        self::assertSame('?lang=en', $this->href($xpath, 'en'));
        self::assertSame('?lang=de', $this->href($xpath, 'de'));
    }

    public function testLangSelectHrefKeepsOtherParameters(): void
    {
        $xpath = $this->xpath($this->get('/?seite=2&lang=fr&x=a'));

        $pairs = [['seite', '2'], ['x', 'a'], ['lang', 'en']];
        self::assertSame(
            '?' . QueryString::build($pairs),
            $this->href($xpath, 'en')
        );
    }

    public function testLangSelectMasksQueryValues(): void
    {
        $value = '<b x="1">&amp;"';

        $response = $this->get('/?q=' . rawurlencode($value));

        self::assertSame(300, $response->getStatusCode());
        $pairs = [['q', $value], ['lang', 'en']];
        self::assertSame(
            '?' . QueryString::build($pairs),
            $this->href($this->xpath($response), 'en')
        );
        $body = (string) $response->getBody();
        $link = '/<a [^>]*data-lang-select="en"[^>]*>/';
        self::assertSame(1, preg_match($link, $body, $tag));
        $attr = '/href="([^"]*)"/';
        self::assertSame(1, preg_match($attr, $tag[0], $m));
        self::assertStringNotContainsString('<', $m[1]);
        self::assertStringNotContainsString('"', $m[1]);
    }

    public function testActionErrorAnswersWithDeclaredErrorPage(): void
    {
        $response = $this->failingRequest('en');

        self::assertSame(500, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame('en', $this->attr($xpath, '//html', 'lang'));
        self::assertSame(
            'Fehlerseite aus dem Generator (en)',
            $this->text($xpath, '//title')
        );
        self::assertSame(
            'Server error',
            $this->text($xpath, '//*[@data-error-title]')
        );
        self::assertSame(
            'An unexpected error has occurred. ' . self::BOOM,
            $this->text($xpath, '//*[@data-error-message]')
        );
    }

    #[DataProvider('langs')]
    public function testServerErrorShowsDetailsWhenEnabled(
        string $lang
    ): void {
        $response = $this->handleError($this->boom(), true, $lang);
        $xpath = $this->xpath($response);

        self::assertSame($lang, $this->attr($xpath, '//html', 'lang'));
        self::assertSame(
            ErrorTexts::text('generic', $lang) . ' ' . self::BOOM,
            $this->text($xpath, '//*[@data-error-message]')
        );
    }

    #[DataProvider('langs')]
    public function testServerErrorHidesDetailsWhenDisabled(
        string $lang
    ): void {
        $response = $this->handleError($this->boom(), false, $lang);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(
            ErrorTexts::text('generic', $lang),
            $this->text(
                $this->xpath($response),
                '//*[@data-error-message]'
            )
        );
        self::assertStringNotContainsString(
            self::BOOM,
            (string) $response->getBody()
        );
    }

    public function testStorageErrorUsesRequestLanguage(): void
    {
        $response = $this->handleError(
            new StorageException(self::BOOM),
            false,
            'en'
        );

        self::assertSame(500, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame(
            'Server error',
            $this->text($xpath, '//*[@data-error-title]')
        );
        self::assertSame(
            'The file could not be saved. '
                . 'Please check the file permissions.',
            $this->text($xpath, '//*[@data-error-message]')
        );
    }

    /** @return iterable<string, array{string}> */
    public static function langs(): iterable
    {
        yield 'de' => ['de'];
        yield 'en' => ['en'];
    }

    public function testRateLimitedGetUsesDeclaredErrorPage(): void
    {
        $app = $this->app();
        $server = ['REMOTE_ADDR' => '203.0.113.60'];
        for ($i = 1; $i <= 21; $i++) {
            $response = $app->handle(
                (new ServerRequestFactory())->createServerRequest(
                    'GET',
                    '/kontakt?lang=en',
                    $server
                )
            );
        }

        self::assertSame(429, $response->getStatusCode());
        $this->assertRateLimitTexts($response, 'en');
    }

    public function testRateLimitedPostUsesDeclaredErrorPage(): void
    {
        $app = $this->app();
        $server = ['REMOTE_ADDR' => '203.0.113.61'];
        for ($i = 1; $i <= 6; $i++) {
            $response = $app->handle(
                (new ServerRequestFactory())
                    ->createServerRequest(
                        'POST',
                        '/kontakt?lang=de',
                        $server
                    )
                    ->withParsedBody([])
            );
        }

        self::assertSame(429, $response->getStatusCode());
        $this->assertRateLimitTexts($response, 'de');
    }

    #[DataProvider('langs')]
    public function testMissingErrorArtifactFallsBack(
        string $lang
    ): void {
        unlink($this->root . "/var/cache/html/error/{$lang}.html");

        $response = $this->failingRequest($lang);

        self::assertSame(500, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame($lang, $this->attr($xpath, '//html', 'lang'));
        self::assertSame(
            ErrorTexts::text('title', $lang),
            $this->text($xpath, '//title')
        );
        self::assertSame(
            ErrorTexts::text('title', $lang),
            $this->text($xpath, '//h1')
        );
        self::assertSame(
            0,
            $xpath->query('//*[@data-error-title]')->length
        );
        self::assertStringContainsString(
            "Laufzeitseite fehlt: error/{$lang}.html",
            $this->errorLog()
        );
    }

    public function testMissingLangSelectArtifactAnswers500(): void
    {
        unlink($this->root . '/var/cache/html/lang-select.html');

        $response = $this->get('/');

        $this->assertAllLangsErrorPage(
            $response,
            500,
            ['de', 'en'],
            'title',
            'generic',
            false
        );
        self::assertStringContainsString(
            'Laufzeitseite fehlt: lang-select.html',
            $this->errorLog()
        );
    }

    /** @param class-string<Throwable> $class */
    #[DataProvider('serverErrorsWithoutLang')]
    public function testServerErrorWithoutLangUsesMinimalPage(
        string $class,
        string $messageKey,
        bool $details
    ): void {
        $response = $this->handleError(
            new $class('<b>' . self::BOOM . '</b>'),
            $details,
            null
        );

        $xpath = $this->assertAllLangsErrorPage(
            $response,
            500,
            ['de', 'en'],
            'title',
            $messageKey,
            false
        );
        $body = (string) $response->getBody();
        $detail = $xpath->query('//p[@data-error-detail]');
        if ($details) {
            self::assertSame(1, $detail->length);
            self::assertSame(
                '<b>' . self::BOOM . '</b>',
                $detail->item(0)?->textContent
            );
            self::assertSame(1, substr_count($body, self::BOOM));
            self::assertStringNotContainsString('<b>', $body);
        } else {
            self::assertSame(0, $detail->length);
            self::assertStringNotContainsString(self::BOOM, $body);
        }
        self::assertStringContainsString(
            'Fehlerseite ohne Sprache im HTML-Modus',
            $this->errorLog()
        );
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function serverErrorsWithoutLang(): iterable
    {
        $generic = RuntimeException::class;
        $storage = StorageException::class;
        yield 'allgemein, Details an' => [$generic, 'generic', true];
        yield 'allgemein, Details aus' => [$generic, 'generic', false];
        yield 'Speicher, Details an' => [$storage, 'storage', true];
        yield 'Speicher, Details aus' => [$storage, 'storage', false];
    }

    public function testActionErrorWithoutLangUsesMinimalPage(): void
    {
        $this->assertAllLangsErrorPage(
            $this->failingRequest(null),
            500,
            ['de', 'en'],
            'title',
            'generic',
            false
        );
    }

    public function testErrorWithoutLangNeedsNoErrorArtifacts(): void
    {
        $this->removeDir($this->root . '/var/cache/html/error');

        $this->assertAllLangsErrorPage(
            $this->failingRequest(null),
            500,
            ['de', 'en'],
            'title',
            'generic',
            false
        );
    }

    public function testNotFoundWithoutLangUsesMinimalPage(): void
    {
        $this->assertAllLangsErrorPage(
            $this->get('/gibt-es-nicht'),
            404,
            ['de', 'en'],
            'not_found_title',
            'not_found',
            false
        );
    }

    public function testErrorWithAcceptLanguageUsesDeclaredPage(): void
    {
        $app = $this->app();
        $this->addFailingRoute($app);
        $response = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/boom')
                ->withHeader('Accept-Language', 'en-GB,en;q=0.9')
        );

        self::assertSame(500, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame('en', $this->attr($xpath, '//html', 'lang'));
        self::assertSame(
            'Fehlerseite aus dem Generator (en)',
            $this->text($xpath, '//title')
        );
        self::assertSame(
            'Server error',
            $this->text($xpath, '//*[@data-error-title]')
        );
    }

    public function testStartFailsWithoutTemplatesAndViews(): void
    {
        $this->writeSite(null, self::HTML_CONTACT);

        try {
            $this->app();
            self::fail('AppBuilder::build ohne Abbruch');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(
                $this->ownRoot(),
                $e->getMessage()
            );
            self::assertStringContainsString('views', $e->getMessage());
        }
    }

    /** @param array<string, string> $view Ansicht des Kontakts */
    #[DataProvider('twigContactViews')]
    public function testStartFailsForContactInTwigMode(
        array $view
    ): void {
        $this->writeSite(self::VIEWS, $view);

        try {
            $this->app();
            self::fail('AppBuilder::build ohne Abbruch');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(
                $this->ownRoot(),
                $e->getMessage()
            );
            self::assertStringContainsString(
                'Kontakt im Modus twig',
                $e->getMessage()
            );
        }
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function twigContactViews(): iterable
    {
        yield 'ausdrücklich twig' => [['view' => 'twig']];
        yield 'Standard ohne view' => [[]];
    }

    private function assertRateLimitTexts(
        ResponseInterface $response,
        string $lang
    ): void {
        $messages = $this->messages();
        $xpath = $this->xpath($response);
        self::assertSame($lang, $this->attr($xpath, '//html', 'lang'));
        self::assertSame(
            $messages->text('rate_limited_title', $lang),
            $this->text($xpath, '//*[@data-error-title]')
        );
        self::assertSame(
            $messages->text('rate_limited_text', $lang),
            $this->text($xpath, '//*[@data-error-message]')
        );
    }

    /** Anfrage an einen Weg, dessen Action eine Ausnahme wirft. */
    private function failingRequest(?string $lang): ResponseInterface
    {
        $app = $this->app();
        $this->addFailingRoute($app);
        return $app->handle(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                $lang === null ? '/boom' : "/boom?lang={$lang}"
            )
        );
    }

    /** @param App<ContainerInterface|null> $app */
    private function addFailingRoute(App $app): void
    {
        $app->get('/boom', static function (): never {
            throw new RuntimeException(self::BOOM);
        });
    }

    private function boom(): RuntimeException
    {
        return new RuntimeException(self::BOOM);
    }

    private function handleError(
        Throwable $exception,
        bool $details,
        ?string $lang
    ): ResponseInterface {
        $handler = new ErrorHandler($this->context());
        return $handler(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                $lang === null ? '/' : "/?lang={$lang}"
            ),
            $exception,
            $details,
            false,
            false
        );
    }

    private function context(): AppContext
    {
        return AppContext::fromConfig(
            new ConfigCompiled($this->root),
            $this->root,
            dirname($this->root),
            '',
            $this->runtimeRoot()
        );
    }

    private function messages(): ContactMessages
    {
        $form = ContactForm::load(
            $this->ownRoot(),
            $this->runtimeRoot()
        );
        return ContactMessages::load(
            $this->ownRoot(),
            $this->runtimeRoot(),
            $form,
            ['de', 'en']
        );
    }

    private function ownRoot(): string
    {
        return $this->root . '/' . self::OWN;
    }

    /**
     * Vorlagenwurzel ohne templates/: Site-Definition mit views und
     * Kontakt im HTML-Modus, Build-Plan mit dem Befehl, Formularschema
     * und Kontakt-Meldungen aus der Testvorlage (tests/vorlage).
     */
    private function createOwnTemplate(): void
    {
        $own = $this->ownRoot();
        $kontakt = ['build/contact-form.yaml', 'contact/contact.yaml'];
        foreach ($kontakt as $rel) {
            $this->copyFile(
                $this->projectTemplateRoot() . '/' . $rel,
                $own . '/' . $rel
            );
        }
        mkdir($own . '/inhalt', 0775, true);
        $this->writeSite(self::VIEWS, self::HTML_CONTACT);
        $command = [
            'argv' => [
                PHP_BINARY,
                self::FIXTURES . '/write-runtime-html.php',
                self::FIXTURES,
                self::CONTACT_FIXTURES,
                '--lang-select=lang-select-de-en.html',
            ],
            'outputs' => [
                'lang-select.html',
                'error/{lang}.html',
                'home/{lang}/index.html',
                'contact/{lang}/form.html',
                'contact/{lang}/sent.html',
            ],
        ];
        file_put_contents(
            $own . '/build/build-plan.yaml',
            Yaml::dump(['builders' => [['command' => $command]]], 5)
        );
    }

    /**
     * @param array<string, string>|null $views
     * @param array<string, string> $contactView
     */
    private function writeSite(?array $views, array $contactView): void
    {
        $contact = ['module' => 'contact', 'path' => '/kontakt'];
        $site = [
            'pages' => [
                ['path' => '/', 'artifact' => 'home/{lang}/index.html'],
            ],
            'modules' => [$contact + $contactView],
        ];
        if ($views !== null) {
            $site['views'] = $views;
        }
        file_put_contents(
            $this->ownRoot() . '/build/site.yaml',
            Yaml::dump($site, 4)
        );
    }

    /** @param array<string, string> $values */
    private function configure(array $values): void
    {
        $file = $this->pipelineFile('dev');
        $yaml = (string) file_get_contents($file);
        foreach ($values as $key => $value) {
            $yaml = (string) preg_replace(
                '/^(\s*' . preg_quote($key, '/') . ':\s*).*$/m',
                '${1}' . $value,
                $yaml,
                1,
                $count
            );
            self::assertSame(1, $count, $key);
        }
        file_put_contents($file, $yaml);
        $config = $this->pipelineConfig();
        $config->compile('dev', 'runtime');
    }

    private function buildSite(): void
    {
        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        $display = $tester->getDisplay();
        self::assertSame(0, $exitCode, $display);
        self::assertStringContainsString(
            'Laufzeitseiten: OK',
            $display
        );
    }

    private function get(string $uri): ResponseInterface
    {
        return $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', $uri)
        );
    }

    private function errorLog(): string
    {
        $path = $this->root . '/var/log/error.log';
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    private function link(string $lang): string
    {
        return "//a[@data-lang-select=\"{$lang}\"]";
    }

    private function href(DOMXPath $xpath, string $lang): string
    {
        return $this->attr($xpath, $this->link($lang), 'href');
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

    private function text(DOMXPath $xpath, string $query): string
    {
        return trim($this->element($xpath, $query)->textContent);
    }
}
