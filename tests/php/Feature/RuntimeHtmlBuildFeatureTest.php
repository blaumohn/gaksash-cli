<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PipelineConfigSpec\PipelineConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Build-Prüfung der Laufzeitseiten aus views: Die Test-Vorlage
 * vorlagen/ohne-twig (ohne templates/) baut Sprachauswahl und
 * Fehlerseiten über den Befehl aus
 * tests/php/Feature/fixtures/runtime-html/; dessen Schalter lassen eine
 * Datei oder Markierung weg. build site prüft danach Vorliegen und
 * Markierungen. Formularschema und Kontakt-Meldungen stammen aus der
 * Testvorlage (tests/vorlage).
 */
final class RuntimeHtmlBuildFeatureTest extends FeatureTestCase
{
    private const OWN = 'vorlagen/ohne-twig';
    private const FIXTURES = 'tests/php/Feature/fixtures/runtime-html';
    private const CONTACT_FIXTURES =
        'tests/php/Feature/fixtures/contact-html';
    private const OUTPUTS = [
        'lang-select.html',
        'error/{lang}.html',
        'home/{lang}/index.html',
        'contact/{lang}/form.html',
        'contact/{lang}/sent.html',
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
        $own = $this->ownRoot();
        $kontakt = ['build/contact-form.yaml', 'contact/contact.yaml'];
        foreach ($kontakt as $rel) {
            $this->copyFile(
                $this->projectTemplateRoot() . '/' . $rel,
                $own . '/' . $rel
            );
        }
        mkdir($own . '/inhalt', 0775, true);
        file_put_contents($own . '/build/site.yaml', Yaml::dump([
            'pages' => [
                ['path' => '/', 'artifact' => 'home/{lang}/index.html'],
            ],
            'modules' => [[
                'module' => 'contact',
                'path' => '/kontakt',
                'view' => 'html',
                'form' => 'contact/{lang}/form.html',
                'sent' => 'contact/{lang}/sent.html',
            ]],
            'views' => [
                'lang_select' => 'lang-select.html',
                'error' => 'error/{lang}.html',
            ],
        ], 4));
        $this->configure([
            'TEMPLATE_PATH' => self::OWN,
            'CONTENT_PATH' => self::OWN . '/inhalt',
        ]);
    }

    public function testCompleteRuntimePagesPassCheck(): void
    {
        $this->writePlan([]);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        self::assertStringContainsString(
            'Laufzeitseiten: OK',
            $display
        );
        self::assertDirectoryDoesNotExist(
            $this->ownRoot() . '/templates'
        );
        $built = ['lang-select.html', 'error/de.html', 'error/en.html'];
        foreach ($built as $rel) {
            self::assertFileExists($this->htmlFile($rel));
        }
    }

    public function testMissingLangSelectFailsBuild(): void
    {
        $this->writePlan(['--drop=lang-select.html']);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertFailedWith(
            $exitCode,
            $display,
            'Laufzeitseite fehlt: lang-select.html'
        );
    }

    public function testMissingErrorPageOfOneLanguageFailsBuild(): void
    {
        $this->writePlan(['--drop=error/en.html']);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertFailedWith(
            $exitCode,
            $display,
            'Laufzeitseite fehlt: error/en.html'
        );
        self::assertStringNotContainsString(
            'error/de.html',
            $this->flatten($display)
        );
        self::assertFileExists($this->htmlFile('error/de.html'));
    }

    public function testMissingLangLinkFailsBuild(): void
    {
        $this->writePlan(['--replace= data-lang-select="en"=>']);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertFailedWith(
            $exitCode,
            $display,
            'Laufzeitseite lang-select.html: '
                . 'a[data-lang-select="en"] fehlt'
        );
    }

    public function testLinkForUnknownLanguageFailsBuild(): void
    {
        $this->writePlan([
            '--replace=</ul>=><li><a data-lang-select="fr" href="#">'
                . 'Français</a></li></ul>',
        ]);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertFailedWith(
            $exitCode,
            $display,
            'Laufzeitseite lang-select.html: '
                . 'data-lang-select nennt unbekannte Sprache fr'
        );
    }

    #[DataProvider('brokenErrorMarkers')]
    public function testBrokenErrorMarkerFailsBuild(
        string $replace,
        string $problem
    ): void {
        $this->writePlan(['--replace=' . $replace]);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertFailedWith(
            $exitCode,
            $display,
            "Laufzeitseite error/de.html: {$problem}"
        );
        self::assertStringContainsString(
            "Laufzeitseite error/en.html: {$problem}",
            $this->flatten($display)
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenErrorMarkers(): iterable
    {
        yield 'Titel fehlt' => [
            ' data-error-title=>',
            'data-error-title fehlt',
        ];
        yield 'Meldung fehlt' => [
            ' data-error-message=>',
            'data-error-message fehlt',
        ];
        yield 'Titel doppelt' => [
            '</main>=><p data-error-title>zweiter Titel</p></main>',
            'data-error-title doppelt',
        ];
        yield 'Meldung doppelt' => [
            '</main>=><p data-error-message>zweite Meldung</p></main>',
            'data-error-message doppelt',
        ];
    }

    public function testCompleteAllLangsErrorPagePassesCheck(): void
    {
        $this->declareAllLangsError('de,en');

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        self::assertStringContainsString(
            'Laufzeitseiten: OK',
            $display
        );
    }

    #[DataProvider('brokenAllLangsErrorPages')]
    public function testBrokenAllLangsErrorPageFailsBuild(
        string $langs,
        string $problem
    ): void {
        $this->declareAllLangsError($langs);

        [$exitCode, $display] = $this->runBuildSite();

        $this->assertFailedWith(
            $exitCode,
            $display,
            "Laufzeitseite error-all-langs.html: {$problem}"
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function brokenAllLangsErrorPages(): iterable
    {
        yield 'Sprache fehlt' => [
            'de',
            '[data-error-lang="en"] fehlt',
        ];
        yield 'Markierung doppelt' => [
            'de,en,en',
            '[data-error-lang="en"] doppelt',
        ];
    }

    /**
     * views.error_all_langs erklärt, der Befehl schreibt die Datei mit
     * je einem Block der Sprachen aus $langs.
     */
    private function declareAllLangsError(string $langs): void
    {
        $site = $this->ownRoot() . '/build/site.yaml';
        $data = Yaml::parseFile($site);
        $data['views']['error_all_langs'] = 'error-all-langs.html';
        file_put_contents($site, Yaml::dump($data, 4));
        $this->writePlan(['--all-langs=' . $langs]);
        $plan = $this->ownRoot() . '/build/build-plan.yaml';
        $data = Yaml::parseFile($plan);
        $data['builders'][0]['command']['outputs'][] =
            'error-all-langs.html';
        file_put_contents($plan, Yaml::dump($data, 5));
    }

    private function assertFailedWith(
        int $exitCode,
        string $display,
        string $message
    ): void {
        self::assertNotSame(Command::SUCCESS, $exitCode, $display);
        self::assertStringContainsString(
            $message,
            $this->flatten($display)
        );
        self::assertStringNotContainsString(
            'Laufzeitseiten: OK',
            $display
        );
        self::assertStringNotContainsString('Stack trace', $display);
        self::assertStringNotContainsString(
            'RuntimeException',
            $display
        );
    }

    /**
     * Build-Plan nur mit dem Befehl; eine weggelassene Datei ist nicht
     * als Ausgabe erklärt, sonst bräche schon der Befehls-Builder ab.
     *
     * @param list<string> $switches Schalter von write-runtime-html.php
     */
    private function writePlan(array $switches): void
    {
        $skip = [];
        if (in_array('--drop=lang-select.html', $switches, true)) {
            $skip[] = 'lang-select.html';
        }
        if (preg_grep('#^--drop=error/#', $switches) !== []) {
            $skip[] = 'error/{lang}.html';
        }
        $argv = [
            PHP_BINARY,
            self::FIXTURES . '/write-runtime-html.php',
            self::FIXTURES,
            self::CONTACT_FIXTURES,
            '--lang-select=lang-select-de-en.html',
            ...$switches,
        ];
        $command = [
            'argv' => $argv,
            'outputs' => array_values(array_diff(self::OUTPUTS, $skip)),
        ];
        file_put_contents(
            $this->ownRoot() . '/build/build-plan.yaml',
            Yaml::dump(['builders' => [['command' => $command]]], 5)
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

    private function htmlFile(string $relative): string
    {
        return $this->root . '/var/cache/html/' . $relative;
    }

    private function ownRoot(): string
    {
        return $this->root . '/' . self::OWN;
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

    private function flatten(string $display): string
    {
        return (string) preg_replace('/\s*\n\s*/', '', $display);
    }
}
