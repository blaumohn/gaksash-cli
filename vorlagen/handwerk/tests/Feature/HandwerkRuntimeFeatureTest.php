<?php

declare(strict_types=1);

// grenze-pruefen: erlaubt AppContext, ErrorHandler (app-844.5.58)

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use Gaksash\Runtime\AppContext;
use Gaksash\Runtime\ConfigCompiled;
use Gaksash\Runtime\Contact\ContactForm;
use Gaksash\Runtime\Contact\ContactMessages;
use Gaksash\Runtime\ErrorHandler;
use Gaksash\Runtime\Lang\ErrorTexts;
use Gaksash\Runtime\View\HtmlRuntimePageView;
use App\Testing\FeatureTestCase;
use App\Testing\TemplateDeps;
use PHPUnit\Framework\Attributes\DataProvider;
use PipelineConfigSpec\PipelineConfig;
use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Handwerk-Vorlage mit der echten Runtime: Kopie von vorlagen/handwerk
 * im Test-Root (node_modules als Symlink auf die Installation im Repo),
 * echter Astro-Build über BuildCommand mit der Pipeline dev, einmal je
 * Klasse. Die Runtime startet ohne templates/ und ohne Twig und bedient
 * Kontakt (HTML-Modus), Sprachauswahl, 429, 404 und die Fehlerseite
 * ohne erkannte Sprache (404, 500) aus den Astro-Artefakten.
 * MAIL_STDOUT der Pipeline dev ersetzt den Versand.
 */
final class HandwerkRuntimeFeatureTest extends FeatureTestCase
{
    private const HANDWERK = 'vorlagen/handwerk';
    private const SKIPPED = ['node_modules', '.astro', 'dist', 'tests'];
    private const SETUP_HINT = 'einmal vorab: .venv/bin/python'
        . ' scripts/site.py vorlagen/handwerk/demo-site setup preview'
        . ' (cli setup, npm ci in vorlagen/handwerk)';
    private const LANGS = ['de', 'en'];
    private const FIELDS = 'name email telefon message';

    /** Ordner mit var/cache/html und public/ des Builds der Klasse. */
    private static ?string $snapshot = null;

    protected function templatePath(): string
    {
        return self::HANDWERK;
    }

    protected function templateSource(): string
    {
        return VORLAGE_ROOT;
    }

    /** Kopie ohne Build-Reste; node_modules als Symlink. */
    protected function installTemplate(): void
    {
        $modules = $this->projectTemplateRoot() . '/node_modules';
        TemplateDeps::require(
            $modules,
            self::HANDWERK . '/node_modules',
            self::SETUP_HINT
        );
        $this->copyHandwerk($modules);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure([
            'TEMPLATE_PATH' => self::HANDWERK,
            'CONTENT_PATH' => self::HANDWERK . '/fixtures',
            'CONTENT_LANGS' => '"de,en"',
            'APP_LOG_CHANNEL' => 'file',
        ]);
        if (self::$snapshot === null) {
            $this->clearHtml();
            $this->buildSite();
            self::$snapshot = $this->saveSnapshot();
            return;
        }
        $this->restoreSnapshot(self::$snapshot);
    }

    protected function tearDown(): void
    {
        // removeDir folgt Symlinks: node_modules der Vorlage im Repo
        // darf nicht mitgelöscht werden.
        if (isset($this->root)) {
            self::unlinkSymlinks($this->root);
        }
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$snapshot !== null) {
            self::removeTree(dirname(self::$snapshot));
            self::$snapshot = null;
        }
    }

    public function testRuntimeStartsWithoutTemplatesAndTwig(): void
    {
        self::assertDirectoryDoesNotExist(
            $this->handwerkRoot() . '/templates'
        );

        $context = AppContext::fromConfig(
            new ConfigCompiled($this->root),
            $this->root,
            dirname($this->root),
            ''
        );

        self::assertNull($context->twig);
        self::assertInstanceOf(
            HtmlRuntimePageView::class,
            $context->pageView
        );
        $response = $this->get('/?lang=de');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->html('home/de/index.html'),
            (string) $response->getBody()
        );
    }

    public function testGetShowsAstroFormWithCaptchaAndFields(): void
    {
        $response = $this->get('/kontakt?lang=de');

        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Kontakt', 'de');
        $form = '//form[@data-contact-form]';
        self::assertSame(
            '/kontakt',
            $this->attr($xpath, $form, 'action')
        );
        self::assertSame(
            self::FIELDS,
            $this->attr($xpath, $form, 'data-contact-fields')
        );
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
        self::assertTrue($error->hasAttribute('hidden'));
        self::assertSame(
            '1',
            (string) $xpath->evaluate(
                'count(//script[@src="/js/contact-keep.js"][@defer])'
            )
        );
    }

    public function testValidPostShowsAstroConfirmationMasked(): void
    {
        $ip = '203.0.113.70';
        $challenge = $this->challengeFor($ip);
        $values = [
            'name' => 'Erika & <Co>',
            'email' => 'erika@example.com',
            'telefon' => '0221 "123"',
            'message' => 'Absatz <b>lösen</b>, bitte',
        ];

        $response = $this->post($ip, 'de', $values + [
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => $challenge['solution_text'],
        ]);

        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Vielen Dank', 'de');
        foreach ($values as $name => $value) {
            $query = "//*[@data-contact-sent=\"{$name}\"]";
            self::assertSame($value, $this->text($xpath, $query));
        }
        $body = (string) $response->getBody();
        self::assertStringNotContainsString('<Co>', $body);
        self::assertStringNotContainsString('<b>lösen</b>', $body);
    }

    public function testInvalidPostShowsAstroFormWithValues(): void
    {
        $ip = '203.0.113.71';
        $challenge = $this->challengeFor($ip);

        $response = $this->post($ip, 'en', [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'telefon' => '0221 123',
            'message' => 'Hello',
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => 'wrong',
        ]);

        self::assertSame(400, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Contact', 'en');
        $expected = [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'telefon' => '0221 123',
        ];
        foreach ($expected as $name => $value) {
            self::assertSame($value, $this->inputValue($xpath, $name));
        }
        self::assertSame(
            'Hello',
            $this->text($xpath, '//textarea[@name="message"]')
        );
        $error = $this->element($xpath, '//*[@data-contact-error]');
        self::assertSame(
            $this->messages()->text('invalid', 'en'),
            trim($error->textContent)
        );
        self::assertFalse($error->hasAttribute('hidden'));
    }

    public function testRateLimitAnswersWithAstroErrorPage(): void
    {
        $app = $this->app();
        $server = ['REMOTE_ADDR' => '203.0.113.72'];
        for ($i = 1; $i <= 6; $i++) {
            $response = $app->handle(
                (new ServerRequestFactory())
                    ->createServerRequest(
                        'POST',
                        '/kontakt?lang=en',
                        $server
                    )
                    ->withParsedBody([])
            );
        }

        self::assertSame(429, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Error', 'en');
        $messages = $this->messages();
        self::assertSame(
            $messages->text('rate_limited_title', 'en'),
            $this->text($xpath, '//*[@data-error-title]')
        );
        self::assertSame(
            $messages->text('rate_limited_text', 'en'),
            $this->text($xpath, '//*[@data-error-message]')
        );
    }

    public function testWithoutLangAnswersWithAstroLangSelect(): void
    {
        $response = $this->get('/');

        self::assertSame(300, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $html = $xpath->query('//html')->item(0);
        self::assertInstanceOf(DOMElement::class, $html);
        self::assertSame('mul', $html->getAttribute('lang'));
        self::assertSame(
            'Sprache wählen · Choose a language | Alex B.',
            $this->text($xpath, '//title')
        );
        self::assertSame(0, $xpath->query('//nav')->length);
        $names = ['de' => 'Deutsch', 'en' => 'English'];
        foreach ($names as $lang => $name) {
            $link = "//a[@data-lang-select=\"{$lang}\"]";
            self::assertSame($name, $this->text($xpath, $link));
            self::assertSame(
                "?lang={$lang}",
                $this->attr($xpath, $link, 'href')
            );
        }
    }

    #[DataProvider('langs')]
    public function testUnknownPathAnswersWithAstroNotFoundPage(
        string $lang
    ): void {
        $response = $this->get("/gibt-es-nicht?lang={$lang}");

        self::assertSame(404, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->html("error-not-found.{$lang}.html"),
            (string) $response->getBody()
        );
        self::assertStringContainsString(
            'href="/kontakt"',
            (string) $response->getBody()
        );
    }

    public function testNotFoundWithoutLangShowsAllLangsPage(): void
    {
        $response = $this->get('/gibt-es-nicht');

        self::assertSame(404, $response->getStatusCode());
        $this->assertAllLangsAstroPage(
            $this->xpath($response),
            'not_found_title',
            'not_found',
            null
        );
    }

    public function testMissingAllLangsPageShowsMinimalPage(): void
    {
        self::assertTrue(unlink($this->html('fehler.html')));

        $response = $this->get('/gibt-es-nicht');

        $this->assertMinimalNotFoundPage(
            $response,
            'Laufzeitseite fehlt: fehler.html'
        );
    }

    #[DataProvider('brokenAllLangsPages')]
    public function testBrokenAllLangsPageShowsMinimalPage(
        string $blockLangs,
        string $problem
    ): void {
        $blocks = '';
        foreach (array_filter(explode(' ', $blockLangs)) as $lang) {
            $blocks .= "<section data-error-lang=\"{$lang}\">"
                . '<h1 data-error-title></h1>'
                . '<p data-error-message></p></section>';
        }
        $page = '<!DOCTYPE html><html lang="mul">'
            . '<head><title>kaputt</title></head>'
            . "<body>{$blocks}<p data-error-detail></p></body></html>";
        self::assertFileExists($this->html('fehler.html'));
        file_put_contents($this->html('fehler.html'), $page);

        $response = $this->get('/gibt-es-nicht');

        $this->assertMinimalNotFoundPage($response, $problem);
    }

    /**
     * Sprachen der Blöcke und die erwartete Problemzeile im Log. Ein
     * zusätzlicher Block fremder Sprache allein ist kein Fehler, die
     * Runtime entfernt ihn; hier fehlt jeweils ein Pflichtblock.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function brokenAllLangsPages(): iterable
    {
        yield 'ohne Sprachblöcke' => [
            '',
            '[data-error-lang="de"] fehlt',
        ];
        yield 'unbekannte Sprache statt en' => [
            'de fr',
            '[data-error-lang="en"] fehlt',
        ];
    }

    #[DataProvider('details')]
    public function testServerErrorWithoutLangShowsAllLangsPage(
        bool $details
    ): void {
        $response = $this->handleError(
            new RuntimeException('kaputt <b>x</b>'),
            $details,
            null
        );

        self::assertSame(500, $response->getStatusCode());
        $this->assertAllLangsAstroPage(
            $this->xpath($response),
            'title',
            'generic',
            $details ? 'kaputt <b>x</b>' : null
        );
        self::assertSame(
            $details ? 1 : 0,
            substr_count(
                (string) $response->getBody(),
                'kaputt &lt;b&gt;x&lt;/b&gt;'
            )
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function details(): iterable
    {
        yield 'mit Details' => [true];
        yield 'ohne Details' => [false];
    }

    public function testServerErrorWithLangKeepsAstroErrorPage(): void
    {
        $response = $this->handleError(
            new RuntimeException('kaputt'),
            false,
            'en'
        );

        self::assertSame(500, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Error', 'en');
        self::assertSame(
            ErrorTexts::text('generic', 'en'),
            $this->text($xpath, '//*[@data-error-message]')
        );
        $blocks = $xpath->query('//*[@data-error-lang]');
        self::assertSame(0, $blocks->length);
    }

    public function testNotFoundWithLangKeepsAstroNotFoundPage(): void
    {
        $response = $this->handleError(
            new HttpNotFoundException(
                (new ServerRequestFactory())
                    ->createServerRequest('GET', '/x?lang=de')
            ),
            false,
            'de'
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->html('error-not-found.de.html'),
            (string) $response->getBody()
        );
    }

    /** @return iterable<string, array{string}> */
    public static function langs(): iterable
    {
        foreach (self::LANGS as $lang) {
            yield $lang => [$lang];
        }
    }

    /**
     * Seite aus dem Astro-Build: Sprache, Titel mit Anzeigenamen und
     * Navigation mit dem Kontakt-Link.
     */
    private function assertAstroPage(
        DOMXPath $xpath,
        string $title,
        string $lang
    ): void {
        self::assertSame($lang, $this->attr($xpath, '//html', 'lang'));
        self::assertSame(
            $title . ' | Alex B.',
            $this->text($xpath, '//title')
        );
        self::assertSame(
            1,
            $xpath->query('//header//nav//a[@href="/kontakt"]')->length
        );
    }

    /**
     * Fehlerseite ohne Sprache aus fehler.html: html mit lang="mul", je
     * Sprache aus CONTENT_LANGS ein Block mit lang, Titel und Meldung
     * aus ErrorTexts in deren Reihenfolge, Design der Vorlage (Name der
     * Site, Hintergrund am body), Detail nur mit Text.
     */
    private function assertAllLangsAstroPage(
        DOMXPath $xpath,
        string $titleKey,
        string $messageKey,
        ?string $detail
    ): void {
        self::assertSame(
            'mul',
            $this->element($xpath, '//html')->getAttribute('lang')
        );
        self::assertSame(0, $xpath->query('//nav')->length);
        self::assertSame(
            'Alex B.',
            $this->text($xpath, '//*[@data-site-name]')
        );
        $body = '//body[contains(@class, "bg-neutral-200")]';
        $this->element($xpath, $body);
        $langs = [];
        $blocks = $xpath->query('//*[@data-error-lang]') ?: [];
        foreach ($blocks as $block) {
            self::assertInstanceOf(DOMElement::class, $block);
            $lang = $block->getAttribute('data-error-lang');
            $langs[] = $lang;
            self::assertSame($lang, $block->getAttribute('lang'));
            $base = "//*[@data-error-lang=\"{$lang}\"]";
            self::assertSame(
                ErrorTexts::text($titleKey, $lang),
                $this->text($xpath, "{$base}//*[@data-error-title]")
            );
            self::assertSame(
                ErrorTexts::text($messageKey, $lang),
                $this->text($xpath, "{$base}//*[@data-error-message]")
            );
        }
        self::assertSame(self::LANGS, $langs);
        if ($detail === null) {
            self::assertSame(
                0,
                $xpath->query('//*[@data-error-detail]')->length
            );
            return;
        }
        self::assertSame(
            $detail,
            $this->text($xpath, '//*[@data-error-detail]')
        );
        self::assertSame(0, $xpath->query('//main//b')->length);
    }

    /**
     * 404 mit der festen Minimalseite des ErrorHandlers statt der
     * Seite der Vorlage: html mit lang="mul", je Sprache ein section
     * mit lang, Titel und Meldung aus ErrorTexts; im Log der Instanz
     * der Rückfall mit seiner Ursache.
     */
    private function assertMinimalNotFoundPage(
        ResponseInterface $response,
        string $cause
    ): void {
        self::assertSame(404, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame('mul', $this->attr($xpath, '//html', 'lang'));
        $langs = [];
        foreach ($xpath->query('//body/section') ?: [] as $section) {
            self::assertInstanceOf(DOMElement::class, $section);
            $langs[] = $section->getAttribute('lang');
        }
        self::assertSame(self::LANGS, $langs);
        foreach (self::LANGS as $lang) {
            $base = "//body/section[@lang=\"{$lang}\"]";
            self::assertSame(
                ErrorTexts::text('not_found_title', $lang),
                $this->text($xpath, "{$base}/h1")
            );
            self::assertSame(
                ErrorTexts::text('not_found', $lang),
                $this->text($xpath, "{$base}/p")
            );
        }
        $foreign = '//*[@data-error-lang or @data-site-name] | //nav';
        self::assertSame(0, $xpath->query($foreign)->length);

        $logFile = $this->root . '/var/log/error.log';
        self::assertFileExists($logFile);
        $log = (string) file_get_contents($logFile);
        self::assertStringContainsString(
            'Fehlerseite nicht darstellbar, feste Minimalseite',
            $log
        );
        // Monolog schreibt den Kontext als JSON; die Meldung selbst
        // steht unmaskiert in der Zeile.
        self::assertStringContainsString($cause, $log);
    }

    private function handleError(
        Throwable $exception,
        bool $details,
        ?string $lang
    ): ResponseInterface {
        $context = AppContext::fromConfig(
            new ConfigCompiled($this->root),
            $this->root,
            dirname($this->root),
            ''
        );
        return (new ErrorHandler($context))(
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

    /** Vorlage ohne node_modules, .astro und dist; node_modules als Symlink. */
    private function copyHandwerk(string $modules): void
    {
        $source = $this->projectTemplateRoot();
        $target = $this->handwerkRoot();
        foreach (scandir($source) ?: [] as $item) {
            $skip = array_merge(['.', '..'], self::SKIPPED);
            if (in_array($item, $skip, true)) {
                continue;
            }
            $path = $source . '/' . $item;
            is_dir($path)
                ? $this->copyDir($path, $target . '/' . $item)
                : $this->copyFile($path, $target . '/' . $item);
        }
        symlink($modules, $target . '/node_modules');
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
        foreach (['Kontakt-HTML: OK', 'Laufzeitseiten: OK'] as $line) {
            self::assertStringContainsString($line, $display);
        }
    }

    private function saveSnapshot(): string
    {
        $base = sys_get_temp_dir() . '/handwerk-runtime-'
            . bin2hex(random_bytes(6));
        $snapshot = $base . '/snapshot';
        $this->copyDir(
            $this->root . '/var/cache/html',
            $snapshot . '/html'
        );
        $this->copyDir($this->root . '/public', $snapshot . '/public');
        return $snapshot;
    }

    /** Ersetzt var/cache/html und public/ durch das Ergebnis des Builds. */
    private function restoreSnapshot(string $snapshot): void
    {
        $this->clearHtml();
        $this->copyDir($snapshot . '/html', $this->html(''));
        $this->copyDir($snapshot . '/public', $this->root . '/public');
    }

    /** Leert var/cache/html. */
    private function clearHtml(): void
    {
        self::removeTree($this->html(''));
        mkdir($this->html(''), 0775, true);
    }

    /** Entfernt Symlinks unter $dir, ohne ihnen zu folgen. */
    private static function unlinkSymlinks(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                self::unlinkSymlinks($path);
            }
        }
    }

    /** Löscht $dir rekursiv; Symlinks werden entfernt, nie verfolgt. */
    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    private function handwerkRoot(): string
    {
        return $this->root . '/' . self::HANDWERK;
    }

    private function html(string $relative): string
    {
        return $this->root . '/var/cache/html/' . $relative;
    }

    private function messages(): ContactMessages
    {
        $form = ContactForm::load(
            $this->handwerkRoot(),
            $this->runtimeRoot()
        );
        return ContactMessages::load(
            $this->handwerkRoot(),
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

    private function get(string $uri): ResponseInterface
    {
        return $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', $uri)
        );
    }

    /** @param array<string, string> $body */
    private function post(
        string $ip,
        string $lang,
        array $body
    ): ResponseInterface {
        return $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest(
                    'POST',
                    "/kontakt?lang={$lang}",
                    ['REMOTE_ADDR' => $ip]
                )
                ->withParsedBody($body)
        );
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

    private function text(DOMXPath $xpath, string $query): string
    {
        return trim($this->element($xpath, $query)->textContent);
    }
}
