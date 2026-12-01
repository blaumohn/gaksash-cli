<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\Site\LabelsValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Build-Prüfung des Kontakt-HTML: Die Test-Vorlage erklärt view html,
 * ein Befehl der Builder-Art „Befehl“ erzeugt das Formular- und
 * Bestätigungs-HTML ohne Twig; build site prüft danach die
 * Markierungen.
 */
final class ContactHtmlBuildFeatureTest extends FeatureTestCase
{
    private const FIXTURE_DIR =
        'tests/php/Feature/fixtures/contact-html';
    private const SCRIPT =
        self::FIXTURE_DIR . '/write-contact-html.php';
    private const FORM = self::FIXTURE_DIR . '/form.html';
    private const SENT = self::FIXTURE_DIR . '/sent.html';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::SCRIPT, self::FORM, self::SENT] as $file) {
            $this->copyFile(
                $this->projectRoot() . '/' . $file,
                $this->root . '/' . $file
            );
        }
        $this->writeHtmlSiteDefinition();
        $this->removeContentSchemas();
    }

    public function testCompleteHtmlPassesCheck(): void
    {
        $this->writePlan(self::FORM, self::SENT);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        self::assertStringContainsString('Kontakt-HTML: OK', $display);
        foreach (['de', 'es'] as $lang) {
            foreach (['form', 'sent'] as $kind) {
                self::assertFileExists(
                    $this->outFile("contact/{$lang}/{$kind}.html")
                );
            }
        }
    }

    public function testMissingSchemaFieldFailsBuild(): void
    {
        $form = $this->variant(
            'form-ohne-email.html',
            '<input type="email" name="email" required>',
            ''
        );
        $this->writePlan($form, self::SENT);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertNotSame(Command::SUCCESS, $exitCode, $display);
        $flat = $this->flatten($display);
        self::assertStringContainsString(
            'Kontakt-HTML contact/de/form.html: '
                . 'Feld email (input) fehlt',
            $flat
        );
        self::assertStringNotContainsString(
            'Kontakt-HTML: OK',
            $display
        );
        $this->assertNoStackTrace($display);
    }

    /** @param string $search Stelle im Formular-HTML der Testdaten */
    #[DataProvider('missingMarkers')]
    public function testMissingMarkerFailsBuild(
        string $search,
        string $replace,
        string $marker
    ): void {
        $form = $this->variant('ohne-marke.html', $search, $replace);
        $this->writePlan($form, self::SENT);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertNotSame(Command::SUCCESS, $exitCode, $display);
        self::assertStringContainsString(
            "Kontakt-HTML contact/de/form.html: {$marker} fehlt",
            $this->flatten($display)
        );
        $this->assertNoStackTrace($display);
    }

    public static function missingMarkers(): iterable
    {
        yield 'data-contact-form' => [
            ' data-contact-form>',
            '>',
            'data-contact-form',
        ];
        yield 'captcha_id' => [
            '<input type="hidden" name="captcha_id" value="">',
            '',
            'captcha_id',
        ];
        yield 'captcha_answer' => [
            'name="captcha_answer"',
            'name="code"',
            'captcha_answer',
        ];
        yield 'data-contact-captcha' => [
            '<img data-contact-captcha',
            '<img',
            'data-contact-captcha',
        ];
        yield 'data-contact-error' => [
            ' data-contact-error hidden',
            '',
            'data-contact-error',
        ];
    }

    public function testUnknownSentFieldFailsBuild(): void
    {
        $sent = $this->variant(
            'sent-phone.html',
            '</dl>',
            '<dd data-contact-sent="phone"></dd></dl>',
            'sent.html'
        );
        $this->writePlan(self::FORM, $sent);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertNotSame(Command::SUCCESS, $exitCode, $display);
        self::assertStringContainsString(
            'Kontakt-HTML contact/de/sent.html: '
                . 'data-contact-sent nennt unbekanntes Feld phone',
            $this->flatten($display)
        );
        $this->assertNoStackTrace($display);
    }

    public function testMissingSentArtifactFailsBuild(): void
    {
        $this->writePlan(self::FORM, null);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertNotSame(Command::SUCCESS, $exitCode, $display);
        self::assertStringContainsString(
            'Kontakt-HTML fehlt: '
                . $this->outFile('contact/de/sent.html'),
            $this->flatten($display)
        );
        self::assertFileExists($this->outFile('contact/de/form.html'));
        $this->assertNoStackTrace($display);
    }

    /**
     * Die Test-Vorlage hat nur den Befehl und keine Inhaltsschemas; die
     * Inhaltsschemas der kopierten Karriere-Vorlage hätten keinen
     * Validator. Label- und gemeinsames Schema bleiben.
     */
    private function removeContentSchemas(): void
    {
        $dir = $this->templateRoot() . '/build/schemas';
        $kept = ['common.schema.json', LabelsValidator::SCHEMA];
        foreach (glob($dir . '/*.json') ?: [] as $schema) {
            if (!in_array(basename($schema), $kept, true)) {
                unlink($schema);
            }
        }
    }

    private function writeHtmlSiteDefinition(): void
    {
        $site = [
            'modules' => [[
                'module' => 'contact',
                'path' => '/kontakt',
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

    /**
     * Build-Plan nur mit dem Befehlseintrag. Ohne Bestätigungsquelle
     * schreibt der Befehl kein sent.html und erklärt nur form.
     */
    private function writePlan(string $form, ?string $sent): void
    {
        $argv = [PHP_BINARY, self::SCRIPT, $form];
        $outputs = ['contact/{lang}/form.html'];
        if ($sent !== null) {
            $argv[] = $sent;
            $outputs[] = 'contact/{lang}/sent.html';
        }
        $plan = ['builders' => [
            ['command' => ['argv' => $argv, 'outputs' => $outputs]],
        ]];
        file_put_contents(
            $this->templateRoot() . '/build/build-plan.yaml',
            Yaml::dump($plan, 5)
        );
    }

    /** Variante einer Testdatei unter dem Test-Root, relativer Pfad. */
    private function variant(
        string $name,
        string $search,
        string $replace,
        string $source = 'form.html'
    ): string {
        $html = (string) file_get_contents(
            "{$this->projectRoot()}/" . self::FIXTURE_DIR . "/{$source}"
        );
        self::assertStringContainsString($search, $html);
        $relative = 'var/tmp/contact-html/' . $name;
        $dir = dirname($this->root . '/' . $relative);
        is_dir($dir) || mkdir($dir, 0775, true);
        file_put_contents(
            $this->root . '/' . $relative,
            str_replace($search, $replace, $html)
        );
        return $relative;
    }

    private function outFile(string $relative): string
    {
        return $this->root . '/var/cache/html/' . $relative;
    }

    /** @return array{int, string} */
    private function runBuildSite(): array
    {
        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        return [$exitCode, $tester->getDisplay()];
    }

    private function assertNoStackTrace(string $display): void
    {
        self::assertStringNotContainsString('#0 ', $display);
        self::assertStringNotContainsString('Stack trace', $display);
        self::assertStringNotContainsString(
            'RuntimeException',
            $display
        );
    }

    private function flatten(string $display): string
    {
        return (string) preg_replace('/\s*\n\s*/', '', $display);
    }
}
