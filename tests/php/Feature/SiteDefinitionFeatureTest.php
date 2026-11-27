<?php

declare(strict_types=1);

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
        yield 'Token-Merkmal ist kein Boolean' => [
            ['pages' => [$page + ['token_view' => 'true']]],
        ];
        yield 'Pfad doppelt' => [['pages' => [$page, $page]]];
        yield 'ungültiger Pfad' => [
            ['pages' => [['path' => '/a.b'] + $page]],
        ];
        yield 'Pfad ohne führenden Schrägstrich' => [
            ['pages' => [['path' => 'blog/{slug}'] + $page]],
        ];
        yield from self::invalidArtifacts($page);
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
