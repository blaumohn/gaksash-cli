<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\Site\LabelsValidator;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Vertrag V2 Build → Runtime: Der Build der Demo-Inhalte erzeugt genau
 * die Dateien aus expected/build-artifacts.txt unter var/cache/html
 * und var/cache/templates.
 */
final class BuildArtifactContractFeatureTest extends FeatureTestCase
{
    private const EXPECTED_LIST =
        __DIR__ . '/expected/build-artifacts.txt';
    private const ARTIFACT_DIRS = ['html', 'templates'];
    private const CONTENT_DIRS = ['blog', 'home', 'lebenslauf'];

    /** Erklärte Artefakte der Test-Vorlage im HTML-Modus. */
    private const HTML_CONTACT_ARTIFACTS = [
        'html/contact/de/form.html',
        'html/contact/de/sent.html',
        'html/contact/es/form.html',
        'html/contact/es/sent.html',
    ];

    private const HTML_CONTACT_FIXTURES =
        'tests/php/Feature/fixtures/contact-html';

    private const RUNTIME_FIXTURES =
        'tests/php/Feature/fixtures/runtime-html';

    /** Vorlagenwurzel der Test-Vorlage ohne templates/. */
    private const OWN = 'vorlagen/ohne-twig';

    /**
     * Erklärte Artefakte der Test-Vorlage mit views: Sprachauswahl und
     * Fehlerseiten aus views, dazu Startseite (pages) und Kontakt-HTML
     * (modules) derselben Site-Definition.
     */
    private const RUNTIME_ARTIFACTS = [
        'html/lang-select.html',
        'html/error/de.html',
        'html/error/es.html',
        'html/home/de/index.html',
        'html/home/es/index.html',
        'html/contact/de/form.html',
        'html/contact/de/sent.html',
        'html/contact/es/form.html',
        'html/contact/es/sent.html',
    ];

    public function testSiteBuildWritesExactlyTheListedArtifacts(): void
    {
        $this->prepareDemoContent();
        $this->clearArtifactDirs();

        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task'     => 'site',
        ]);

        self::assertSame(0, $exitCode, $tester->getDisplay());

        $expected = $this->readExpectedArtifacts();
        $actual = $this->listBuiltArtifacts();
        $missing = array_values(array_diff($expected, $actual));
        $unlisted = array_values(array_diff($actual, $expected));

        self::assertTrue(
            $missing === [] && $unlisted === [],
            $this->describeMismatch($missing, $unlisted)
        );
    }

    /**
     * Art „Formular-HTML mit Markierungen“: Die Test-Vorlage im
     * HTML-Modus erzeugt über einen Befehl je Sprache genau die
     * erklärten Formular- und Bestätigungsdateien, ohne Kontakt-Twig.
     */
    public function testHtmlContactBuildWritesOnlyMarkedFormHtml(): void
    {
        $this->prepareHtmlContactTemplate();
        $this->clearArtifactDirs();

        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task'     => 'site',
        ]);

        self::assertSame(0, $exitCode, $tester->getDisplay());
        $expected = self::HTML_CONTACT_ARTIFACTS;
        sort($expected, SORT_STRING);
        $actual = $this->listBuiltArtifacts();
        self::assertSame(
            $expected,
            $actual,
            $this->describeMismatch(
                array_values(array_diff($expected, $actual)),
                array_values(array_diff($actual, $expected))
            )
        );
        self::assertDirectoryDoesNotExist(
            $this->root . '/var/cache/templates/contact'
        );
    }

    /**
     * Art „Laufzeitseite mit Markierungen“: Die Test-Vorlage ohne
     * templates/ erklärt views und erzeugt über einen Befehl genau die
     * erklärten Sprachauswahl- und Fehlerdateien (neben Startseite und
     * Kontakt-HTML), ohne var/cache/templates zu füllen.
     */
    public function testRuntimeViewsBuildWritesOnlyDeclaredHtml(): void
    {
        $this->prepareRuntimeViewsTemplate();
        $this->clearArtifactDirs();

        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task'     => 'site',
            '--overrides' => (string) json_encode([
                'TEMPLATE_PATH' => self::OWN,
                'CONTENT_PATH' => self::OWN . '/inhalt',
            ]),
        ]);

        self::assertSame(0, $exitCode, $tester->getDisplay());
        self::assertStringContainsString(
            'Laufzeitseiten: OK',
            $tester->getDisplay()
        );
        $expected = self::RUNTIME_ARTIFACTS;
        sort($expected, SORT_STRING);
        $actual = $this->listBuiltArtifacts();
        self::assertSame(
            $expected,
            $actual,
            $this->describeMismatch(
                array_values(array_diff($expected, $actual)),
                array_values(array_diff($actual, $expected))
            )
        );
        self::assertDirectoryDoesNotExist(
            $this->root . '/' . self::OWN . '/templates'
        );
    }

    /**
     * Test-Vorlage ohne templates/: Site-Definition mit views und
     * Kontakt im HTML-Modus, Build-Plan nur mit dem Befehl,
     * Formularschema und Meldungen aus Karriere.
     */
    private function prepareRuntimeViewsTemplate(): void
    {
        $dirs = [self::RUNTIME_FIXTURES, self::HTML_CONTACT_FIXTURES];
        foreach ($dirs as $dir) {
            $this->copyTree(
                $this->projectRoot() . '/' . $dir,
                $this->root . '/' . $dir
            );
        }
        $own = $this->root . '/' . self::OWN;
        $karriere = ['build/contact-form.yaml', 'contact/contact.yaml'];
        foreach ($karriere as $rel) {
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
        file_put_contents($own . '/build/build-plan.yaml', Yaml::dump([
            'builders' => [[
                'command' => [
                    'argv' => [
                        PHP_BINARY,
                        self::RUNTIME_FIXTURES
                            . '/write-runtime-html.php',
                        self::RUNTIME_FIXTURES,
                        self::HTML_CONTACT_FIXTURES,
                    ],
                    'outputs' => [
                        'lang-select.html',
                        'error/{lang}.html',
                        'home/{lang}/index.html',
                        'contact/{lang}/form.html',
                        'contact/{lang}/sent.html',
                    ],
                ],
            ]],
        ], 5));
    }

    /**
     * Test-Vorlage: Site-Definition mit view html, Build-Plan nur mit
     * dem Befehlseintrag, keine Inhaltsschemas außer Labels und
     * common.
     */
    private function prepareHtmlContactTemplate(): void
    {
        $fixtures = self::HTML_CONTACT_FIXTURES;
        $this->copyTree(
            $this->projectRoot() . '/' . $fixtures,
            $this->root . '/' . $fixtures
        );
        $build = $this->templateRoot() . '/build';
        file_put_contents($build . '/site.yaml', Yaml::dump([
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
        ], 4));
        file_put_contents($build . '/build-plan.yaml', Yaml::dump([
            'builders' => [[
                'command' => [
                    'argv' => [
                        PHP_BINARY,
                        $fixtures . '/write-contact-html.php',
                        $fixtures . '/form.html',
                        $fixtures . '/sent.html',
                    ],
                    'outputs' => [
                        'contact/{lang}/form.html',
                        'contact/{lang}/sent.html',
                    ],
                ],
            ]],
        ], 5));
        $kept = ['common.schema.json', LabelsValidator::SCHEMA];
        foreach (glob($build . '/schemas/*.json') ?: [] as $schema) {
            if (!in_array(basename($schema), $kept, true)) {
                unlink($schema);
            }
        }
    }

    private function prepareDemoContent(): void
    {
        $fixtures = $this->projectTemplateRoot() . '/fixtures';
        foreach (self::CONTENT_DIRS as $dir) {
            $this->copyTree(
                $fixtures . '/' . $dir,
                $this->templateRoot() . '/fixtures/' . $dir
            );
        }
        $this->copyTree(
            $this->projectTemplateRoot() . '/contact',
            $this->templateRoot() . '/contact'
        );
    }

    private function clearArtifactDirs(): void
    {
        foreach (self::ARTIFACT_DIRS as $dir) {
            $path = $this->root . '/var/cache/' . $dir;
            $this->removeTree($path);
            mkdir($path, 0775, true);
        }
    }

    /**
     * @return list<string>
     */
    private function readExpectedArtifacts(): array
    {
        $lines = file(self::EXPECTED_LIST, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException(
                'Erwartete Liste nicht lesbar: ' . self::EXPECTED_LIST
            );
        }
        $paths = array_values(array_filter(
            array_map('trim', $lines),
            static fn (string $line): bool => $line !== ''
        ));
        sort($paths, SORT_STRING);
        return $paths;
    }

    /**
     * @return list<string>
     */
    private function listBuiltArtifacts(): array
    {
        $cacheDir = $this->root . '/var/cache';
        $offset = strlen($cacheDir) + 1;
        $paths = [];
        foreach (self::ARTIFACT_DIRS as $dir) {
            $base = $cacheDir . '/' . $dir;
            if (!is_dir($base)) {
                continue;
            }
            $paths = array_merge(
                $paths,
                $this->artifactPaths($base, $offset)
            );
        }
        sort($paths, SORT_STRING);
        return $paths;
    }

    /** @return list<string> */
    private function artifactPaths(string $base, int $offset): array
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $base,
                FilesystemIterator::SKIP_DOTS
            )
        );
        $paths = [];
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $paths[] = substr($file->getPathname(), $offset);
            }
        }
        return $paths;
    }

    /**
     * @param list<string> $missing
     * @param list<string> $unlisted
     */
    private function describeMismatch(
        array $missing,
        array $unlisted
    ): string {
        $lines = [
            'Build-Artefakte weichen von '
                . 'tests/php/Feature/expected/build-artifacts.txt ab.',
        ];
        $lines[] = 'Fehlt im Build:' . ($missing === [] ? ' -' : '');
        foreach ($missing as $path) {
            $lines[] = '  ' . $path;
        }
        $lines[] = 'Nicht in der Liste:'
            . ($unlisted === [] ? ' -' : '');
        foreach ($unlisted as $path) {
            $lines[] = '  ' . $path;
        }
        return implode("\n", $lines);
    }

    private function copyTree(string $source, string $dest): void
    {
        if (!is_dir($dest)) {
            mkdir($dest, 0775, true);
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $source,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $offset = strlen($source) + 1;
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), $offset);
            $target = $dest . '/' . $relative;
            if (!$item->isDir()) {
                copy($item->getPathname(), $target);
                continue;
            }
            if (!is_dir($target)) {
                mkdir($target, 0775, true);
            }
        }
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $path,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $itemPath = $item->getPathname();
            $item->isDir() ? rmdir($itemPath) : unlink($itemPath);
        }
        rmdir($path);
    }
}
