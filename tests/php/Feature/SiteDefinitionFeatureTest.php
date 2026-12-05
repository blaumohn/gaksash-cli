<?php

declare(strict_types=1);

use App\Http\SchemaValidator;
use App\Http\SiteDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

final class SiteDefinitionFeatureTest extends FeatureTestCase
{
    private const SITE_FILE = '/vorlagen/karriere/build/site.yaml';

    public function testDeclaredPagesMatchBuildArtifacts(): void
    {
        $pages = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->projectRoot()
        )->pages();
        $artifacts = file(
            __DIR__ . '/expected/build-artifacts.txt',
            FILE_IGNORE_NEW_LINES
        );
        self::assertIsArray($artifacts);
        self::assertNotEmpty($pages);

        foreach ($pages as $page) {
            $this->assertBuiltForBothLanguages(
                $page['artifact'],
                $artifacts
            );
        }
    }

    private function assertBuiltForBothLanguages(
        string $artifact,
        array $artifacts
    ): void {
        foreach (['de', 'es'] as $lang) {
            $path = 'html/' . str_replace('{lang}', $lang, $artifact);
            $pattern = str_replace(
                preg_quote('{slug}', '~'),
                '[A-Za-z0-9_-]+',
                preg_quote($path, '~')
            );
            self::assertNotEmpty(
                preg_grep('~^' . $pattern . '$~D', $artifacts),
                "Kein Build-Artefakt für {$path}"
            );
        }
    }

    #[DataProvider('invalidDefinitions')]
    public function testRejectsDefinition(mixed $definition): void
    {
        $path = $this->root . self::SITE_FILE;
        file_put_contents(
            $path,
            Yaml::dump($definition, flags: Yaml::DUMP_OBJECT_AS_MAP)
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path);
        SiteDefinition::load($this->templateRoot(), $this->root);
    }

    public static function invalidDefinitions(): iterable
    {
        $page = ['path' => '/', 'artifact' => 'home/{lang}.html'];
        yield 'Seiten fehlen' => [[]];
        yield 'leere Liste' => [['pages' => []]];
        yield 'Liste als Zuordnung' => [
            ['pages' => (object) [$page]],
        ];
        yield 'unbekannter Schlüssel' => [
            ['pages' => [$page + ['unexpected' => true]]],
        ];
        yield 'Artefakt fehlt' => [['pages' => [['path' => '/']]]];
        yield 'privates Artefakt ist kein Text' => [
            ['pages' => [$page + ['private_artifact' => true]]],
        ];
        yield 'Pfad doppelt' => [['pages' => [$page, $page]]];
        yield 'ungültiger Pfad' => [
            ['pages' => [['path' => '/a.b'] + $page]],
        ];
        yield 'Pfad ohne führenden Schrägstrich' => [
            ['pages' => [['path' => 'blog/{slug}'] + $page]],
        ];
        yield from self::invalidArtifacts($page);
        yield from self::invalidPrivateArtifacts($page);
        yield from self::invalidModules($page);
        yield from self::invalidHtmlModules($page);
    }

    private static function invalidHtmlModules(array $page): iterable
    {
        $module = ['module' => 'contact', 'path' => '/kontakt'];
        $html = $module + [
            'view' => 'html',
            'form' => 'contact/{lang}/form.html',
            'sent' => 'contact/{lang}/sent.html',
        ];
        $without = static fn (string $key): array =>
            array_diff_key($html, [$key => true]);
        $cases = [
            'view html ohne form' => $without('form'),
            'view html ohne sent' => $without('sent'),
            'form ohne view html' => $module
                + ['form' => 'contact/{lang}/form.html'],
            'sent ohne view html' => $module
                + ['sent' => 'contact/{lang}/sent.html'],
            'form und sent bei view twig' => ['view' => 'twig'] + $html,
            'unbekannte view' => ['view' => 'react'] + $html,
            'form mit {slug}' => [
                'form' => 'contact/{lang}/{slug}.html',
            ] + $html,
            'sent mit {slug}' => [
                'sent' => 'contact/{lang}/{slug}.html',
            ] + $html,
            'form ohne {lang}' => ['form' => 'c/form.html'] + $html,
            'sent ohne {lang}' => ['sent' => 'c/sent.html'] + $html,
            'form absolut' => [
                'form' => '/contact/{lang}/form.html',
            ] + $html,
            'form mit ..' => ['form' => '../{lang}/form.html'] + $html,
            'form ohne .html' => ['form' => 'c/{lang}/form'] + $html,
        ];
        foreach ($cases as $case => $entry) {
            yield $case => [
                ['pages' => [$page], 'modules' => [$entry]],
            ];
        }
    }

    private static function invalidModules(array $page): iterable
    {
        $module = ['module' => 'contact', 'path' => '/kontakt'];
        $cases = [
            '{slug} im Modulpfad' => [
                ['path' => '/k/{slug}'] + $module,
            ],
            'unbekannter Schlüssel im Modul' => [
                $module + ['unexpected' => true],
            ],
            'Modul ohne Pfad' => [['module' => 'contact']],
            'Modul ohne Name' => [['path' => '/kontakt']],
            'Modulpfad ohne führenden Schrägstrich' => [
                ['path' => 'kontakt'] + $module,
            ],
            'Module als Zuordnung' => (object) ['contact' => $module],
        ];
        foreach ($cases as $case => $modules) {
            yield $case => [
                ['pages' => [$page], 'modules' => $modules],
            ];
        }
    }

    private static function invalidArtifacts(array $page): iterable
    {
        $patterns = [
            'Sprache fehlt' => 'home/index.html',
            'Slug fehlt im Pfad' => 'home/{lang}/{slug}.html',
            'unbekannter Platzhalter' => 'home/{lang}/{other}.html',
            'absoluter Pfad' => '/home/{lang}.html',
            'absoluter Windows-Pfad' => 'C:\home\{lang}.html',
            'übergeordnetes Verzeichnis' => 'home/../{lang}.html',
            'falsche Endung' => 'home/{lang}.txt',
        ];
        foreach ($patterns as $case => $artifact) {
            yield $case => [
                ['pages' => [['artifact' => $artifact] + $page]],
            ];
        }
    }

    /**
     * @param array<string, string> $page
     * @return iterable<string, array{array<string, mixed>}>
     */
    private static function invalidPrivateArtifacts(array $page): iterable
    {
        $patterns = [
            'privat mit {slug}' => 'p/{profile}.{lang}.{slug}.html',
            'privat mit unbekanntem Platzhalter' =>
                'p/{profile}.{lang}.{x}.html',
            'privat absolut' => '/p/{profile}.{lang}.html',
            'privat mit ..' => 'p/../{profile}.{lang}.html',
            'privat falsche Endung' => 'p/{profile}.{lang}.txt',
        ];
        foreach ($patterns as $case => $private) {
            yield $case => [
                ['pages' => [['private_artifact' => $private] + $page]],
            ];
        }
    }

    public function testKarriereDeclaresTokenPage(): void
    {
        $site = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->projectRoot()
        );

        self::assertSame(
            [[
                'private_artifact' => 'cv-private-{profile}.{lang}.html',
                'path' => '/cv',
                'artifact' => 'cv-public.{lang}.html',
            ]],
            $site->tokenPages()
        );
        $private = array_column($site->pages(), 'private_artifact', 'path');
        self::assertNull($private['/']);
        self::assertSame(
            'cv-private-{profile}.{lang}.html',
            $private['/cv']
        );
    }

    /**
     * @param array<string, mixed> $definition
     * @param list<string> $parts
     */
    #[DataProvider('rejectedPrivateArtifacts')]
    public function testRejectsPrivateArtifactWithReason(
        array $definition,
        array $parts
    ): void {
        try {
            $this->loadDefinition($definition);
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            $parts[] = $this->root . self::SITE_FILE;
            foreach ($parts as $part) {
                self::assertStringContainsString(
                    $part,
                    $e->getMessage()
                );
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function rejectedPrivateArtifacts(): iterable
    {
        $home = ['path' => '/', 'artifact' => 'home/{lang}.html'];
        $page = ['path' => '/angebot', 'artifact' => 'angebot/{lang}.html'];
        yield 'ohne {profile}' => [
            ['pages' => [
                $home,
                $page + ['private_artifact' => 'angebot/privat.{lang}.html'],
            ]],
            ['pages[1]', 'private_artifact', '{profile}'],
        ];
        yield 'ohne {lang}' => [
            ['pages' => [
                $home,
                $page + ['private_artifact' => 'angebot/{profile}.html'],
            ]],
            ['pages[1]', 'private_artifact', '{lang}'],
        ];
        yield 'token_view' => [
            ['pages' => [$home, $page + ['token_view' => true]]],
            ['pages[1]', 'token_view', 'private_artifact'],
        ];
    }

    public function testKarriereDeclaresContactPath(): void
    {
        $site = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->projectRoot()
        );

        self::assertSame('/contact', $site->modulePath('contact'));
    }

    public function testKarriereKeepsContactInTwig(): void
    {
        $site = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->projectRoot()
        );

        self::assertNull($site->moduleHtml('contact'));
    }

    public function testHtmlModuleDeliversArtifactPaths(): void
    {
        $site = $this->loadDefinition([
            'pages' => [
                ['path' => '/', 'artifact' => 'home/{lang}.html'],
            ],
            'modules' => [[
                'module' => 'contact',
                'path' => '/kontakt',
                'view' => 'html',
                'form' => 'contact/{lang}/form.html',
                'sent' => 'contact/{lang}/sent.html',
            ]],
        ]);

        self::assertSame(
            [
                'form' => 'contact/{lang}/form.html',
                'sent' => 'contact/{lang}/sent.html',
            ],
            $site->moduleHtml('contact')
        );
        self::assertSame('/kontakt', $site->modulePath('contact'));
    }

    public function testExplicitTwigViewHasNoHtmlArtifacts(): void
    {
        $site = $this->loadDefinition([
            'pages' => [
                ['path' => '/', 'artifact' => 'home/{lang}.html'],
            ],
            'modules' => [[
                'module' => 'contact',
                'path' => '/kontakt',
                'view' => 'twig',
            ]],
        ]);

        self::assertNull($site->moduleHtml('contact'));
    }

    public function testDefinitionWithoutModulesHasNoContactPath(): void
    {
        $site = $this->loadDefinition([
            'pages' => [
                ['path' => '/', 'artifact' => 'home/{lang}.html'],
            ],
        ]);

        self::assertNull($site->modulePath('contact'));
        self::assertCount(1, $site->pages());
    }

    /** @param list<string> $parts */
    #[DataProvider('rejectedModules')]
    public function testRejectsModuleWithReason(
        array $definition,
        array $parts
    ): void {
        try {
            $this->loadDefinition($definition);
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            $parts[] = $this->root . self::SITE_FILE;
            foreach ($parts as $part) {
                self::assertStringContainsString(
                    $part,
                    $e->getMessage()
                );
            }
        }
    }

    public static function rejectedModules(): iterable
    {
        $page = ['path' => '/cv', 'artifact' => 'cv.{lang}.html'];
        $contact = ['module' => 'contact', 'path' => '/kontakt'];
        yield 'unbekanntes Modul' => [
            [
                'pages' => [$page],
                'modules' => [
                    ['module' => 'newsletter', 'path' => '/n'],
                ],
            ],
            ['newsletter', 'modules[0]', 'unbekanntes Modul'],
        ];
        yield 'doppeltes Modul' => [
            [
                'pages' => [$page],
                'modules' => [$contact, ['path' => '/k2'] + $contact],
            ],
            ['contact', 'modules[1]', 'doppeltes Modul'],
        ];
        yield 'Modulpfad gleicht Seitenpfad' => [
            [
                'pages' => [$page],
                'modules' => [['path' => '/cv'] + $contact],
            ],
            ['/cv', 'modules[0]', 'doppelter Pfad'],
        ];
        yield 'Seitenpfad doppelt' => [
            ['pages' => [$page, $page]],
            ['/cv', 'pages[1]', 'doppelter Pfad'],
        ];
        $reserved = ['/tasks/dispatch', 'fester Gerüst-Weg'];
        yield 'Seitenpfad /tasks/dispatch' => [
            ['pages' => [['path' => '/tasks/dispatch'] + $page]],
            ['pages[0]', ...$reserved],
        ];
        yield 'Seitenpfad /tasks/{slug}' => [
            [
                'pages' => [[
                    'path' => '/tasks/{slug}',
                    'artifact' => 't/{lang}/{slug}.html',
                ]],
            ],
            ['/tasks/{slug}', 'pages[0]', ...$reserved],
        ];
        yield 'Seitenpfad /{slug}/dispatch' => [
            [
                'pages' => [[
                    'path' => '/{slug}/dispatch',
                    'artifact' => 't/{lang}/{slug}.html',
                ]],
            ],
            ['/{slug}/dispatch', 'pages[0]', ...$reserved],
        ];
        yield 'Modulpfad /tasks/dispatch' => [
            [
                'pages' => [$page],
                'modules' => [['path' => '/tasks/dispatch'] + $contact],
            ],
            ['modules[0]', ...$reserved],
        ];
    }

    #[DataProvider('allowedNearReservedPaths')]
    public function testAllowsPathNearReservedRoute(string $path): void
    {
        $page = ['path' => '/', 'artifact' => 'home/{lang}.html'];
        $site = $this->loadDefinition([
            'pages' => [['path' => $path] + $page],
            'modules' => [
                ['module' => 'contact', 'path' => $path . '/k'],
            ],
        ]);

        self::assertSame($path, $site->pages()[0]['path']);
        self::assertSame($path . '/k', $site->modulePath('contact'));
    }

    public static function allowedNearReservedPaths(): iterable
    {
        yield '/tasks' => ['/tasks'];
        yield '/tasks/dispatch/x' => ['/tasks/dispatch/x'];
    }

    public function testAllowsModulePathBelowSlugPage(): void
    {
        $site = $this->loadDefinition([
            'pages' => [[
                'path' => '/blog/{slug}',
                'artifact' => 'blog/{lang}/{slug}.html',
            ]],
            'modules' => [
                ['module' => 'contact', 'path' => '/blog/kontakt'],
            ],
        ]);

        self::assertSame('/blog/kontakt', $site->modulePath('contact'));
    }

    public function testKarriereDeclaresNoViews(): void
    {
        $site = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->projectRoot()
        );

        self::assertNull($site->views());
    }

    public function testViewsDeliverArtifactPaths(): void
    {
        $views = [
            'lang_select' => 'sprachwahl/index.html',
            'error' => 'fehler/{lang}/500.html',
        ];
        $site = $this->loadDefinition([
            'pages' => [
                ['path' => '/', 'artifact' => 'home/{lang}.html'],
            ],
            'views' => $views,
        ]);

        self::assertSame(
            $views + ['error_all_langs' => null],
            $site->views()
        );
    }

    public function testViewsDeliverOptionalAllLangsErrorPath(): void
    {
        $views = [
            'lang_select' => 'sprachwahl/index.html',
            'error' => 'fehler/{lang}/500.html',
            'error_all_langs' => 'fehler/alle.html',
        ];
        $site = $this->loadDefinition([
            'pages' => [
                ['path' => '/', 'artifact' => 'home/{lang}.html'],
            ],
            'views' => $views,
        ]);

        self::assertSame($views, $site->views());
    }

    /** @param array<string, mixed> $views Block views der Definition */
    #[DataProvider('invalidViews')]
    public function testRejectsInvalidViews(array $views): void
    {
        try {
            $this->loadDefinition([
                'pages' => [
                    ['path' => '/', 'artifact' => 'home/{lang}.html'],
                ],
                'views' => $views,
            ]);
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(
                'Site-Definition ungültig ('
                    . $this->root . self::SITE_FILE,
                $e->getMessage()
            );
            self::assertStringContainsString('views', $e->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function invalidViews(): iterable
    {
        $ok = [
            'lang_select' => 'lang-select.html',
            'error' => 'error/{lang}.html',
        ];
        yield 'lang_select mit ..' => [
            ['lang_select' => '../lang-select.html'] + $ok,
        ];
        yield 'error mit ..' => [['error' => 'a/../{lang}.html'] + $ok];
        yield 'lang_select absolut' => [
            ['lang_select' => '/lang-select.html'] + $ok,
        ];
        yield 'error absolut mit Backslash' => [
            ['error' => '\\error\\{lang}.html'] + $ok,
        ];
        yield 'error mit Laufwerk' => [
            ['error' => 'C:error/{lang}.html'] + $ok,
        ];
        yield 'lang_select mit Schema' => [
            ['lang_select' => 'https://beispiel.de/l.html'] + $ok,
        ];
        yield 'error ohne {lang}' => [
            ['error' => 'error/500.html'] + $ok,
        ];
        yield 'error_all_langs mit {lang}' => [
            ['error_all_langs' => 'fehler/{lang}.html'] + $ok,
        ];
        yield 'error_all_langs mit ..' => [
            ['error_all_langs' => '../fehler.html'] + $ok,
        ];
        yield 'error_all_langs ohne .html' => [
            ['error_all_langs' => 'fehler.txt'] + $ok,
        ];
        yield 'error mit {slug}' => [
            ['error' => 'error/{lang}/{slug}.html'] + $ok,
        ];
        yield 'lang_select mit {lang}' => [
            ['lang_select' => 'lang-select.{lang}.html'] + $ok,
        ];
        yield 'lang_select mit {slug}' => [
            ['lang_select' => 'lang/{slug}.html'] + $ok,
        ];
        yield 'lang_select ohne .html' => [
            ['lang_select' => 'lang-select.htm'] + $ok,
        ];
        yield 'error ohne .html' => [
            ['error' => 'error/{lang}.txt'] + $ok,
        ];
        yield 'lang_select fehlt' => [['error' => $ok['error']]];
        yield 'error fehlt' => [['lang_select' => $ok['lang_select']]];
        yield 'zusätzlicher Schlüssel' => [
            $ok + ['not_found' => 'x.html'],
        ];
    }

    /** Modulklasse der Vorlage und runtime_php erlaubt das Schema. */
    public function testAllowsModuleClassWithRuntimePhp(): void
    {
        $class = 'Vorlage\Beispiel\Runtime\EchoModul';
        $site = $this->loadDefinition([
            'runtime_php' => 'php/Runtime',
            'pages' => [['path' => '/', 'artifact' => 'home/{lang}.html']],
            'modules' => [['module' => $class, 'path' => '/echo']],
        ]);

        self::assertSame('/echo', $site->modulePath($class));
        self::assertSame(
            [['module' => $class, 'path' => '/echo']],
            $site->modules()
        );
    }

    #[DataProvider('invalidRuntimePhp')]
    public function testRejectsRuntimePhpBySchema(string $runtimePhp): void
    {
        try {
            $this->loadDefinition([
                'runtime_php' => $runtimePhp,
                'pages' => [
                    ['path' => '/', 'artifact' => 'home/{lang}.html'],
                ],
            ]);
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith(
                'Site-Definition ungültig (' . $this->root
                    . self::SITE_FILE . ')',
                $e->getMessage()
            );
            self::assertStringContainsString(
                'runtime_php',
                $e->getMessage()
            );
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidRuntimePhp(): iterable
    {
        yield '.. am Anfang' => ['../php'];
        yield '.. in der Mitte' => ['php/../../x'];
        yield '.. am Ende' => ['php/..'];
        yield 'absolut' => ['/srv/php'];
        yield 'Backslash absolut' => ['\\srv\\php'];
        yield 'Laufwerk' => ['C:/php'];
        yield 'leer' => [''];
    }

    /** Modulklasse ohne runtime_php: Meldung mit Eintrag und Klasse. */
    public function testRejectsModuleClassWithoutRuntimePhp(): void
    {
        $class = 'Vorlage\Beispiel\Runtime\EchoModul';
        try {
            $this->loadDefinition([
                'pages' => [
                    ['path' => '/', 'artifact' => 'home/{lang}.html'],
                ],
                'modules' => [
                    ['module' => 'contact', 'path' => '/kontakt'],
                    ['module' => $class, 'path' => '/echo'],
                ],
            ]);
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            self::assertSame(
                "Site-Definition: modules[1] nennt die Klasse {$class}, "
                    . 'runtime_php fehlt (' . $this->root
                    . self::SITE_FILE . ')',
                $e->getMessage()
            );
        }
    }

    /** Dieselbe Pflicht im Schema, soweit ausdrückbar (if/then). */
    public function testSchemaRequiresRuntimePhpForModuleClass(): void
    {
        $validator = new SchemaValidator(
            $this->projectRoot() . '/src/resources/schemas/site.schema.json'
        );
        $site = static fn (array $extra): object => json_decode(
            (string) json_encode([
                'pages' => [
                    ['path' => '/', 'artifact' => 'home/{lang}.html'],
                ],
                'modules' => [
                    ['module' => 'Vorlage\Beispiel\Modul', 'path' => '/m'],
                ],
            ] + $extra),
            false,
            flags: JSON_THROW_ON_ERROR
        );

        self::assertNotSame([], $validator->validate($site([])));
        self::assertSame(
            [],
            $validator->validate($site(['runtime_php' => 'php/Runtime']))
        );
    }

    #[DataProvider('invalidModuleNames')]
    public function testRejectsModuleNameBySchema(string $name): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Site-Definition ungültig');

        $this->loadDefinition([
            'runtime_php' => 'php/Runtime',
            'pages' => [['path' => '/', 'artifact' => 'home/{lang}.html']],
            'modules' => [['module' => $name, 'path' => '/m']],
        ]);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidModuleNames(): iterable
    {
        yield 'Klasse ohne Namensraum' => ['EchoModul'];
        yield 'führender Backslash' => ['\\Vorlage\\EchoModul'];
        yield 'Backslash am Ende' => ['Vorlage\\'];
        yield 'Ziffer am Anfang' => ['Vorlage\\1Modul'];
    }

    private function loadDefinition(array $definition): SiteDefinition
    {
        file_put_contents(
            $this->root . self::SITE_FILE,
            Yaml::dump($definition, 4, flags: Yaml::DUMP_OBJECT_AS_MAP)
        );
        return SiteDefinition::load($this->templateRoot(), $this->root);
    }

    public function testRejectsMalformedYaml(): void
    {
        $path = $this->root . self::SITE_FILE;
        file_put_contents($path, 'pages: [');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path);
        SiteDefinition::load($this->templateRoot(), $this->root);
    }

    public function testRejectsMissingFile(): void
    {
        $path = $this->root . self::SITE_FILE;
        unlink($path);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path);
        SiteDefinition::load($this->templateRoot(), $this->root);
    }
}
