<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Testvorlage\SeitenRenderer;

/**
 * Verbraucher-Projekt mit setup, build und PHP-Server. Geprüft werden
 * die Wege der Testvorlage: Startseite, Token-Seite, Kontaktformular
 * und die Wege ihres Laufzeit-Moduls Angebot annehmen (/angebot).
 * Ausgeliefert wird $served, zu Beginn das Projekt selbst.
 */
abstract class ConsumerServerTestCase extends ConsumerTestCase
{
    /** Beide Zeilen wie in _inject_vendor_dir() des Uploaders. */
    protected const VENDOR_LINE = "\$vendorDir  = \$appSlot . '/vendor';";
    protected const SLOT_LINE =
        "\$vendorDir  = dirname(__DIR__, 2) . '/{vendor_dir}';";
    protected const VENDOR_SLOT = 'vendor-a';
    protected const TIMEOUT = 60;
    /** Token-Profil mit privater Seite in der Testinstanz. */
    protected const PROFILE = 'demo';

    /** App-Wurzel, deren public/ der Server ausliefert. */
    protected string $served;
    private ?Process $server = null;
    protected string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->served = $this->consumer;
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    /**
     * Jede Sprache liefert ihre Startseite, Token-Seite und ihr
     * Kontaktformular; ohne Sprache kommt die Auswahl. Ohne $index
     * bleibt public/index.php, wie setup sie erzeugt hat.
     */
    protected function assertPages(?string $index = null): void
    {
        $langs = $this->contentLangs();

        $this->startServer($index);
        $pages = [];
        foreach ($langs as $lang) {
            $pages[$lang] = $this->assertHomePage($lang);
            $this->assertTokenPage($lang);
            $this->assertContactForm($lang);
            $this->assertAngebotPage($lang);
        }
        self::assertSame($pages, array_unique($pages));
        $this->assertLangSelect($langs);
        $this->stopServer();
    }

    protected function assertHomePage(string $lang): string
    {
        [$status, $body] = $this->get("Accept-Language: {$lang}\r\n");

        self::assertSame(200, $status, "{$lang}: {$body}");
        self::assertStringEqualsFile(
            $this->consumer
                . "/var/cache/html/start/{$lang}/index.html",
            $body
        );
        self::assertStringContainsString(
            "<html lang=\"{$lang}\"",
            $body
        );
        return $body;
    }

    /** Mit gültigem Token die private Seite des Profils. */
    protected function assertTokenPage(string $lang): void
    {
        [$status, $body] = $this->get(
            "Accept-Language: {$lang}\r\n",
            '/privat?token=' . rawurlencode($this->token)
        );

        self::assertSame(200, $status, "{$lang}: {$body}");
        self::assertStringEqualsFile(
            $this->consumer . '/var/cache/html/privat-'
                . self::PROFILE . ".{$lang}.html",
            $body
        );
    }

    protected function assertContactForm(string $lang): void
    {
        [$status, $body] = $this->get(
            "Accept-Language: {$lang}\r\n",
            '/kontakt'
        );

        self::assertSame(200, $status, "{$lang}: {$body}");
        self::assertStringContainsString(
            "<html lang=\"{$lang}\"",
            $body
        );
        self::assertStringContainsString('data-kontakt', $body);
        self::assertStringContainsString('name="captcha_id"', $body);

        [$status, $body] = $this->get('', "/kontakt?lang={$lang}");
        self::assertSame(200, $status, "{$lang}: {$body}");
        $this->assertContactLabels($lang, $body);
    }

    /**
     * Jedes Eingabefeld des Kontaktformulars hat ein label, dessen
     * for auf die id des Felds zeigt; der Text stammt aus den Texten
     * der Testvorlage in der Sprache der Seite.
     */
    private function assertContactLabels(
        string $lang,
        string $body
    ): void {
        $texte = (new \ReflectionClassConstant(
            SeitenRenderer::class,
            'TEXTE'
        ))->getValue();
        $felder = [
            'name' => 'label-name',
            'email' => 'label-email',
            'message' => 'label-message',
            'captcha_answer' => 'label-captcha',
        ];
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . $body);
        $xpath = new \DOMXPath($doc);
        foreach ($felder as $name => $textKey) {
            $field = $xpath->query("//*[@name='{$name}']")->item(0);
            self::assertNotNull($field, "{$lang}: Feld {$name}");
            $id = $field->getAttribute('id');
            self::assertNotSame('', $id, "{$lang}: id von {$name}");
            $label = $xpath->query("//label[@for='{$id}']")->item(0);
            self::assertNotNull($label, "{$lang}: label zu {$name}");
            self::assertSame(
                $texte[$lang][$textKey],
                trim($label->textContent),
                "{$lang}: Beschriftung von {$name}"
            );
        }
    }

    /**
     * Laufzeit-Modul der Vorlage (php/Runtime), Angebot ansehen: ohne
     * oder mit falschem Token 403, mit gültigem Token 200 in der
     * Sprache der Anfrage.
     */
    protected function assertAngebotPage(string $lang): void
    {
        $header = "Accept-Language: {$lang}\r\n";
        foreach (['/angebot', '/angebot?token=falsch'] as $path) {
            [$status, $body] = $this->get($header, $path);

            self::assertSame(403, $status, "{$lang} {$path}: {$body}");
        }

        [$status, $body] = $this->get(
            $header,
            '/angebot?token=' . rawurlencode($this->token)
        );

        self::assertSame(200, $status, "{$lang}: {$body}");
        self::assertSame("Angebot ansehen: {$lang}", $body);
    }

    /**
     * Angebot annehmen (POST /angebot/annehmen) mit der Grenze zwei je
     * Absender und Minute: falsche CAPTCHA-Antwort 400, gültige 200 mit
     * den Feldern des Formulars angebot, die dritte Anfrage 429. Der
     * Zähler liegt in var/ und bleibt; die Methode läuft darum je
     * Projekt einmal.
     */
    protected function assertAngebotAnnehmen(): void
    {
        [$id] = $this->challenge();
        $fields = ['firma' => 'Muster GmbH', 'umfang' => 'zehn Stück'];
        $this->startServer(null);

        [$status, $body] = $this->post('/angebot/annehmen', $fields + [
            'captcha_id' => $id,
            'captcha_answer' => 'falsch',
        ]);
        self::assertSame(400, $status, $body);

        [$id, $solution] = $this->challenge();
        [$status, $body] = $this->post('/angebot/annehmen', $fields + [
            'captcha_id' => $id,
            'captcha_answer' => $solution,
        ]);
        self::assertSame(200, $status, $body);
        $answer = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            ['firma', 'umfang', 'rueckruf'],
            $answer['felder']
        );
        self::assertSame(
            $fields + ['rueckruf' => ''],
            $answer['werte']
        );

        [$id, $solution] = $this->challenge();
        [$status, $body] = $this->post('/angebot/annehmen', $fields + [
            'captcha_id' => $id,
            'captcha_answer' => $solution,
        ]);
        self::assertSame(429, $status, $body);
        $this->stopServer();
    }

    /**
     * Neue CAPTCHA-Aufgabe für den Absender des Servers (127.0.0.1),
     * erzeugt im Projekt wie beim Server, mit denselben Ordnern.
     *
     * @return array{string, string} Kennung und Lösung
     */
    private function challenge(): array
    {
        $script = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            use Gaksash\Runtime\AppContext;
            use Gaksash\Runtime\ConfigCompiled;
            $root = $argv[1];
            $context = AppContext::fromConfig(
                new ConfigCompiled($root),
                $root,
                dirname($root),
                ''
            );
            $hash = $context->ipHashService->hashIp('127.0.0.1');
            $captcha = $context->captchaService->createChallenge($hash);
            echo json_encode([
                $captcha['captcha_id'],
                $captcha['solution_text'],
            ]);
            PHP;
        $process = $this->runProcess(
            [PHP_BINARY, '-r', $script, $this->served],
            $this->foreign
        );
        self::assertSame(
            0,
            $process->getExitCode(),
            $this->outputOf($process)
        );
        $pair = json_decode(
            $process->getOutput(),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        return [(string) $pair[0], (string) $pair[1]];
    }

    /** @param list<string> $langs */
    protected function assertLangSelect(array $langs): void
    {
        [$status, $body] = $this->get();

        self::assertSame(300, $status, $body);
        preg_match_all('/href="\?lang=([^"]+)"/', $body, $links);
        self::assertSame($langs, $links[1], $body);
    }

    /** Token für das Profil mit privater Seite, ohne Ablauf. */
    protected function addToken(): string
    {
        $add = $this->vendorCli([
            'token',
            'dev',
            'add',
            self::PROFILE,
            '--no-expiry',
        ]);
        self::assertSame(0, $add->getExitCode(), $this->outputOf($add));
        $token = trim($add->getOutput());
        self::assertNotSame('', $token);
        return $token;
    }

    /**
     * vendor/bin/cli setup dev ohne Netz: npm-Attrappe vorn im PATH
     * und eine vorab angelegte .venv mit Python-Attrappe; beide
     * entfernt der Test danach wieder, build und token laufen wie
     * zuvor.
     */
    protected function runSetup(): void
    {
        $bin = $this->base . '/attrappen';
        $python = $this->consumer . '/.venv/bin/python3';
        $fs = new Filesystem();
        $fs->dumpFile($bin . '/npm', "#!/bin/sh\nexit 0\n");
        $fs->dumpFile($python, "#!/bin/sh\nexit 0\n");
        $fs->chmod([$bin . '/npm', $python], 0755);

        $setup = $this->runProcess(
            [$this->consumer . '/vendor/bin/cli', 'setup', 'dev'],
            $this->foreign,
            ['PATH' => $bin . ':' . (string) getenv('PATH')]
        );

        $fs->remove([$bin, $this->consumer . '/.venv']);
        self::assertSame(
            0,
            $setup->getExitCode(),
            $this->outputOf($setup)
        );
        self::assertFileExists($this->consumer . '/public/index.php');
        self::assertFileExists($this->consumer . '/public/.htaccess');
    }

    protected function build(): void
    {
        $build = $this->vendorCli(['build', 'dev']);
        self::assertSame(
            0,
            $build->getExitCode(),
            $this->outputOf($build)
        );
    }

    /** @return non-empty-list<string> CONTENT_LANGS beim Verbraucher */
    protected function contentLangs(): array
    {
        $config = json_decode(
            (string) file_get_contents(
                $this->consumer . '/var/config/config.json'
            ),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $langs = preg_split(
            '/[\s,]+/',
            strtolower($config['values']['CONTENT_LANGS']),
            -1,
            PREG_SPLIT_NO_EMPTY
        );
        self::assertIsArray($langs);
        self::assertNotEmpty($langs, 'CONTENT_LANGS ist leer');
        return $langs;
    }

    protected function injectVendorDir(string $index): string
    {
        return $this->replaceOnce(
            $index,
            self::VENDOR_LINE,
            str_replace(
                '{vendor_dir}',
                self::VENDOR_SLOT,
                self::SLOT_LINE
            )
        );
    }

    protected function replaceOnce(
        string $text,
        string $old,
        string $new
    ): string {
        self::assertSame(
            1,
            substr_count($text, $old),
            "index.php enthält nicht genau einmal: {$old}"
        );
        return str_replace($old, $new, $text);
    }

    /**
     * Schreibt public/index.php, wenn $index gesetzt ist, und startet
     * dafür einen neuen Server, damit kein Zwischenspeicher von PHP
     * alten Stand liefert. Port 0 lässt das System einen freien Port
     * wählen.
     */
    protected function startServer(?string $index): void
    {
        $public = $this->served . '/public';
        if ($index !== null) {
            (new Filesystem())->dumpFile(
                $public . '/index.php',
                $index
            );
        }
        $this->server = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:0', '-t', $public],
            $this->foreign,
            [
                'APP_PROJECT_ROOT' => false,
                'PHP_CLI_SERVER_WORKERS' => false,
            ],
            null,
            self::TIMEOUT
        );
        $output = '';
        $this->server->start();
        $started = $this->server->waitUntil(
            function (string $type, string $data) use (&$output): bool {
                $output .= $data;
                return $this->portIn($output) !== null;
            }
        );
        self::assertTrue($started, "PHP-Server:\n" . $output);
    }

    protected function stopServer(): void
    {
        $this->server?->stop();
        $this->server = null;
    }

    protected function portIn(string $output): ?int
    {
        $pattern = '~http://127\.0\.0\.1:(\d+)\) started~';
        return preg_match($pattern, $output, $match) === 1
            ? (int) $match[1]
            : null;
    }

    /** @return array{int, string} Status und Text der Antwort */
    protected function get(string $header = '', string $path = '/'): array
    {
        $output = (string) $this->server?->getErrorOutput();
        $port = $this->portIn($output);
        $context = stream_context_create(['http' => [
            'header' => $header,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => self::TIMEOUT,
        ]]);
        $body = file_get_contents(
            "http://127.0.0.1:{$port}{$path}",
            false,
            $context
        );
        self::assertIsString($body);
        $status = explode(' ', $http_response_header[0])[1];
        return [(int) $status, $body];
    }

    /**
     * @param array<string, string> $fields
     * @return array{int, string} Status und Text der Antwort
     */
    protected function post(string $path, array $fields): array
    {
        $output = (string) $this->server?->getErrorOutput();
        $port = $this->portIn($output);
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Accept-Language: de\r\n"
                . "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($fields),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => self::TIMEOUT,
        ]]);
        $body = file_get_contents(
            "http://127.0.0.1:{$port}{$path}",
            false,
            $context
        );
        self::assertIsString($body);
        $status = explode(' ', $http_response_header[0])[1];
        return [(int) $status, $body];
    }
}
