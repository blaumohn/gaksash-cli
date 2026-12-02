<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\ConfigValues;
use App\Cli\Site\BuildPlan;
use App\Cli\Site\SiteValidateService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;
use Vorlage\Karriere\Site\BlogIndexRenderer;
use Vorlage\Karriere\Site\BlogPostRenderer;
use Vorlage\Karriere\Site\ContactContentRenderer;
use Vorlage\Karriere\Site\CvContentRenderer;
use Vorlage\Karriere\Site\ErrorRenderer;
use Vorlage\Karriere\Site\HomeContentRenderer;
use Vorlage\Karriere\Site\LangSelectRenderer;
use Vorlage\Karriere\Site\SiteFooterRenderer;
use Vorlage\Karriere\Site\SiteHeaderRenderer;

/**
 * Inhaltsschemas eines Befehls (Schlüssel schemas im Build-Plan):
 * das Gerüst prüft die gebundenen Inhaltsdateien vor dem Build (V3).
 */
final class CommandContentFeatureTest extends FeatureTestCase
{
    private const FIXTURE = 'tests/php/Feature/fixtures/'
        . 'command-builder/write-outputs.php';
    private const OUTPUTS = [
        'command-fixture/{lang}.txt',
        'command-fixture/all.txt',
    ];
    private const CONTENT_DIRS = [
        'vorlagen/karriere/fixtures/blog',
        'vorlagen/karriere/fixtures/home',
        'vorlagen/karriere/fixtures/lebenslauf',
        'vorlagen/karriere/contact',
    ];
    private const RENDERERS_BEFORE = [
        SiteHeaderRenderer::class,
        SiteFooterRenderer::class,
        LangSelectRenderer::class,
        ErrorRenderer::class,
        CvContentRenderer::class,
    ];
    private const RENDERERS_AFTER = [
        BlogIndexRenderer::class,
        BlogPostRenderer::class,
        HomeContentRenderer::class,
        ContactContentRenderer::class,
    ];
    /** Nummer des Befehlseintrags im vollständigen Plan. */
    private const NUMBER = 6;
    private const SCHEMA = 'werk.schema.json';
    /** Schema ohne type: lässt jeden Wert zu. */
    private const OPEN_SCHEMA = 'offen.schema.json';
    private const WERK = ['titel' => 'Esstisch Eiche'];

    protected function setUp(): void
    {
        parent::setUp();
        $target = $this->root . '/' . self::FIXTURE;
        is_dir(dirname($target)) || mkdir(dirname($target), 0775, true);
        copy($this->projectRoot() . '/' . self::FIXTURE, $target);
        $this->copyDemoContent();
        $this->writeSchema(self::SCHEMA, [
            'type' => 'object',
            'required' => ['titel'],
            'additionalProperties' => false,
            'properties' => [
                'titel' => ['type' => 'string', 'minLength' => 1],
            ],
        ]);
    }

    public function testValidFileBindingPassesValidation(): void
    {
        $this->writeContent('werk/tisch.yaml', self::WERK);
        $this->writeCommandPlan([$this->binding('werk/tisch.yaml')]);

        [$valid, $display] = $this->validate();

        self::assertTrue($valid, $display);
        self::assertStringContainsString(
            $this->label() . ': '
                . $this->contentFile('werk/tisch.yaml') . ' OK',
            $display
        );
        $this->assertProgramNotStarted();
    }

    public function testDirBindingChecksYamlFilesDirectlyInDir(): void
    {
        $this->writeContent('werk/a.yaml', self::WERK);
        $this->writeContent('werk/b.yaml', ['titel' => 'Stuhl']);
        $this->writeRaw('werk/notiz.txt', "kein YAML\n");
        $this->writeContent('werk/unter/c.yaml', ['falsch' => 1]);
        $this->writeCommandPlan([$this->binding('werk/')]);

        [$valid, $display] = $this->validate();

        self::assertTrue($valid, $display);
        foreach (['a', 'b'] as $name) {
            self::assertStringContainsString(
                $this->contentFile("werk/{$name}.yaml") . ' OK',
                $display
            );
        }
        self::assertStringNotContainsString('notiz.txt', $display);
        self::assertStringNotContainsString('c.yaml', $display);
    }

    public function testInvalidFileAmongValidOnesFailsDirBinding(): void
    {
        $this->writeContent('werk/a.yaml', self::WERK);
        $this->writeContent('werk/b.yaml', ['titel' => '']);
        $this->writeContent('werk/c.yaml', self::WERK);
        $this->writeCommandPlan([$this->binding('werk/')]);

        [$valid, $display] = $this->validate();

        self::assertFalse($valid, $display);
        $this->assertFailure(
            $display,
            'Schemaverstoß: ' . $this->contentFile('werk/b.yaml')
        );
        self::assertStringContainsString(
            $this->contentFile('werk/c.yaml') . ' OK',
            $display
        );
    }

    public function testSchemaViolationNamesEntryPathAndSchema(): void
    {
        $this->writeContent('werk/tisch.yaml', ['titel' => 3]);
        $this->writeCommandPlan([$this->binding('werk/tisch.yaml')]);

        [$valid, $display] = $this->validate();

        self::assertFalse($valid, $display);
        $this->assertFailure(
            $display,
            'Schemaverstoß: ' . $this->contentFile('werk/tisch.yaml')
        );
        $this->assertProgramNotStarted();
    }

    public function testBuildSiteStopsBeforeProgramStarts(): void
    {
        $this->writeContent('werk/tisch.yaml', ['titel' => 3]);
        $this->writeCommandPlan([$this->binding('werk/tisch.yaml')]);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        $flat = $this->flatten($display);
        self::assertStringContainsString(
            $this->label() . ': Schemaverstoß: '
                . $this->contentFile('werk/tisch.yaml'),
            $flat
        );
        self::assertStringContainsString(
            'Site-Inhalte ungültig — Build abgebrochen.',
            $flat
        );
        $this->assertProgramNotStarted();
        self::assertFileDoesNotExist(
            $this->root . '/var/cache/html/cv-public.de.html'
        );
        $this->assertNoStackTrace($display);
    }

    public function testBuildSiteRunsProgramForValidContent(): void
    {
        $this->writeContent('werk/tisch.yaml', self::WERK);
        $this->writeCommandPlan([$this->binding('werk/tisch.yaml')]);

        [$exitCode, $display] = $this->runBuildSite();

        self::assertSame(Command::SUCCESS, $exitCode, $display);
        self::assertFileExists(
            $this->outFile('command-fixture/all.txt')
        );
    }

    public function testYamlSyntaxErrorNamesPath(): void
    {
        $this->writeRaw('werk/tisch.yaml', "titel: [offen\n");
        $this->writeCommandPlan([$this->binding('werk/tisch.yaml')]);

        [$valid, $display] = $this->validate();

        self::assertFalse($valid, $display);
        $this->assertFailure(
            $display,
            'YAML-Fehler in ' . $this->contentFile('werk/tisch.yaml')
        );
    }

    /** @return iterable<string, array{string}> */
    public static function nonMappings(): iterable
    {
        yield 'Liste' => ["- eins\n- zwei\n"];
        yield 'Skalar' => ["nur Text\n"];
        yield 'leere Datei' => [''];
        yield 'leeres Mapping' => ["{}\n"];
    }

    #[DataProvider('nonMappings')]
    public function testTopLevelWithoutMappingFails(string $yaml): void
    {
        $this->writeSchema(self::OPEN_SCHEMA, new \stdClass());
        $this->writeRaw('offen.yaml', $yaml);
        $this->writeCommandPlan([
            $this->binding('offen.yaml', self::OPEN_SCHEMA),
            $this->binding('werk.yaml'),
        ]);
        $this->writeContent('werk.yaml', self::WERK);

        [$valid, $display] = $this->validate();

        self::assertFalse($valid, $display);
        $this->assertFailure(
            $display,
            'kein Mapping auf oberster Ebene: '
                . $this->contentFile('offen.yaml'),
            self::OPEN_SCHEMA
        );
        self::assertStringNotContainsString(
            'Schema-Validierung fehlgeschlagen',
            $display
        );
    }

    public function testMissingFileFailsAndOtherBindingsRun(): void
    {
        $this->writeContent('werk/b.yaml', ['titel' => '']);
        $this->writeCommandPlan([
            $this->binding('werk/fehlt.yaml'),
            $this->binding('werk/b.yaml'),
        ]);

        [$valid, $display] = $this->validate();

        self::assertFalse($valid, $display);
        $this->assertFailure(
            $display,
            'erklärter Inhalt fehlt: '
                . $this->contentFile('werk/fehlt.yaml')
        );
        $this->assertFailure(
            $display,
            'Schemaverstoß: ' . $this->contentFile('werk/b.yaml')
        );
    }

    /** @return iterable<string, array{bool, string}> */
    public static function missingDirs(): iterable
    {
        yield 'Ordner fehlt' => [
            false,
            'erklärter Inhaltsordner fehlt',
        ];
        yield 'Ordner ohne YAML' => [
            true,
            'erklärter Inhaltsordner ohne Datei *.yaml',
        ];
    }

    #[DataProvider('missingDirs')]
    public function testMissingOrEmptyDirFails(
        bool $create,
        string $message
    ): void {
        if ($create) {
            $this->writeRaw('werk/notiz.txt', "kein YAML\n");
            $this->writeContent('werk/unter/a.yaml', self::WERK);
        }
        $this->writeCommandPlan([$this->binding('werk/')]);

        [$valid, $display] = $this->validate();

        self::assertFalse($valid, $display);
        $this->assertFailure(
            $display,
            $message . ': ' . $this->contentFile('werk') . '/'
        );
    }

    public function testMissingSchemaFileStopsLoading(): void
    {
        $this->writeCommandPlan([
            $this->binding('werk.yaml', 'fehlt.schema.json'),
        ]);

        $this->assertLoadFails(
            'Build-Plan, Eintrag ' . self::NUMBER
                . ': Schema fehlt: fehlt.schema.json ('
                . $this->planPath() . ')'
        );
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSchemaNames(): iterable
    {
        yield 'Schrägstrich' => ['unter/werk.schema.json'];
        yield 'Rückstrich' => ['unter\\werk.schema.json'];
        yield 'Punkt' => ['.'];
        yield 'zwei Punkte' => ['..'];
    }

    #[DataProvider('invalidSchemaNames')]
    public function testInvalidSchemaNameStopsLoading(
        string $name
    ): void {
        $this->writeCommandPlan([$this->binding('werk.yaml', $name)]);

        $this->assertLoadFails(
            'Build-Plan, Eintrag ' . self::NUMBER
                . ": Schemaname ungültig: {$name} ("
                . $this->planPath() . ')'
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidContentPaths(): iterable
    {
        yield 'absolut' => ['/tmp/werk.yaml', 'absolut'];
        yield 'Laufwerk' => ['C:/werk.yaml', 'absolut'];
        yield 'Schema' => ['file://werk.yaml', 'absolut'];
        yield 'Eltern-Segment' => ['werk/../../x.yaml', 'Segment ..'];
        yield 'Punkt-Segment' => ['./werk.yaml', 'Segment .'];
        yield 'leeres Segment' => ['werk//a.yaml', 'leeres Segment'];
    }

    #[DataProvider('invalidContentPaths')]
    public function testInvalidContentPathStopsLoading(
        string $content,
        string $reason
    ): void {
        $this->writeCommandPlan([$this->binding($content)]);

        $this->assertLoadFails(
            'Build-Plan, Eintrag ' . self::NUMBER
                . ": Inhaltspfad ungültig ({$reason}): {$content} ("
                . $this->planPath() . ')'
        );
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function malformedBindings(): iterable
    {
        yield 'ohne content' => [['schema' => self::SCHEMA]];
        yield 'ohne schema' => [['content' => 'werk.yaml']];
        yield 'leeres content' => [
            ['schema' => self::SCHEMA, 'content' => ''],
        ];
        yield 'zusätzliches Feld' => [[
            'schema' => self::SCHEMA,
            'content' => 'werk.yaml',
            'lang' => 'de',
        ]];
    }

    /** @param array<string, string> $binding */
    #[DataProvider('malformedBindings')]
    public function testMalformedBindingFailsPlanSchema(
        array $binding
    ): void {
        $this->writeCommandPlan([$binding]);

        try {
            BuildPlan::load(
                $this->root,
                $this->root,
                $this->templateRoot()
            );
            self::fail('RuntimeException erwartet');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith(
                'Build-Plan ungültig (' . $this->planPath() . '): ',
                $e->getMessage()
            );
        }
    }

    public function testEmptySchemasListFailsPlanSchema(): void
    {
        $this->writeCommandPlan([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Build-Plan ungültig');
        BuildPlan::load(
            $this->root,
            $this->root,
            $this->templateRoot()
        );
    }

    public function testUnboundSchemaFailsCoverage(): void
    {
        $this->writeSchema('frei.schema.json', new \stdClass());
        $this->writeContent('werk.yaml', self::WERK);
        $this->writeCommandPlan([$this->binding('werk.yaml')]);

        [$valid, $display] = $this->validate();

        self::assertFalse($valid, $display);
        self::assertStringContainsString(
            'Schema ohne Validator-Bindung: frei.schema.json',
            $display
        );
        self::assertStringNotContainsString(
            'Schema ohne Validator-Bindung: ' . self::SCHEMA,
            $display
        );
    }

    /** @param list<array<string, string>> $schemas */
    private function writeCommandPlan(array $schemas): void
    {
        $command = [
            'argv' => [PHP_BINARY, self::FIXTURE, 'ok'],
            'outputs' => self::OUTPUTS,
            'schemas' => $schemas,
        ];
        $toEntry = static fn (string $class): array =>
            ['renderer' => $class];
        file_put_contents(
            $this->planPath(),
            Yaml::dump(['builders' => array_merge(
                array_map($toEntry, self::RENDERERS_BEFORE),
                [['command' => $command]],
                array_map($toEntry, self::RENDERERS_AFTER)
            )], 6)
        );
    }

    /** @return array{schema: string, content: string} */
    private function binding(
        string $content,
        string $schema = self::SCHEMA
    ): array {
        return ['schema' => $schema, 'content' => $content];
    }

    private function writeSchema(string $name, mixed $schema): void
    {
        file_put_contents(
            $this->templateRoot() . '/build/schemas/' . $name,
            json_encode($schema, JSON_PRETTY_PRINT)
        );
    }

    /** @param array<string, mixed> $data */
    private function writeContent(string $relative, array $data): void
    {
        $this->writeRaw($relative, Yaml::dump($data));
    }

    private function writeRaw(string $relative, string $body): void
    {
        $path = $this->contentFile($relative);
        is_dir(dirname($path)) || mkdir(dirname($path), 0775, true);
        file_put_contents($path, $body);
    }

    private function contentFile(string $relative): string
    {
        return $this->templateRoot() . '/fixtures/' . $relative;
    }

    private function outFile(string $relative): string
    {
        return $this->root . '/var/cache/html/' . $relative;
    }

    private function planPath(): string
    {
        return $this->templateRoot() . '/build/build-plan.yaml';
    }

    private function label(string $schema = self::SCHEMA): string
    {
        return 'Build-Plan, Eintrag ' . self::NUMBER
            . ", Schema {$schema}";
    }

    /** @return array{bool, string} */
    private function validate(): array
    {
        $output = new BufferedOutput();
        $service = SiteValidateService::create(
            $this->config(),
            $this->root,
            $this->root
        );
        $valid = $service->validate($output);
        return [$valid, $output->fetch()];
    }

    private function config(): ConfigValues
    {
        return new ConfigValues([
            'CONTENT_LANGS' => 'de,es',
            'APP_BASE_PATH' => '/',
            'CONTENT_PATH' => 'vorlagen/karriere/fixtures',
            'TEMPLATE_PATH' => self::TEMPLATE_PATH,
            'SITE_NAME' => 'Alex B.',
        ]);
    }

    private function assertFailure(
        string $display,
        string $message,
        string $schema = self::SCHEMA
    ): void {
        self::assertStringContainsString(
            $this->label($schema) . ': ' . $message,
            $display
        );
    }

    private function assertLoadFails(string $message): void
    {
        try {
            BuildPlan::load(
                $this->root,
                $this->root,
                $this->templateRoot()
            );
            self::fail('RuntimeException erwartet');
        } catch (\RuntimeException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    private function assertProgramNotStarted(): void
    {
        self::assertDirectoryDoesNotExist(
            $this->outFile('command-fixture')
        );
    }

    private function copyDemoContent(): void
    {
        foreach (self::CONTENT_DIRS as $dir) {
            $this->copyTree(
                $this->projectRoot() . '/' . $dir,
                $this->root . '/' . $dir
            );
        }
    }

    private function copyTree(string $source, string $dest): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $source,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        is_dir($dest) || mkdir($dest, 0775, true);
        $offset = strlen($source) + 1;
        foreach ($iterator as $item) {
            $target = $dest . '/'
                . substr($item->getPathname(), $offset);
            if ($item->isDir()) {
                is_dir($target) || mkdir($target, 0775, true);
                continue;
            }
            copy($item->getPathname(), $target);
        }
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
