<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\RuntimePackage;
use Gaksash\Runtime\AppBuilder;
use Gaksash\Runtime\ConfigCompiled;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Build der Testvorlage mit getrennten Wurzeln: Die Paketwurzel
 * enthält nur die mitgelieferten Ressourcen (Pipeline-Manifest,
 * Build-Plan-Schema, Assets, template-css.mjs) und das Node-Werkzeug
 * (node_modules, postcss.config.cjs), die Projektwurzel liegt daneben
 * und enthält Vorlage, Inhalte, pipeline-config und .local. Der Build
 * läuft über den echten BuildCommand und CliContext(Paket, Projekt).
 * Schemas der Site und des Kontakt-Moduls kommen aus dem
 * Laufzeit-Paket, nicht aus der Paketwurzel.
 */
final class SeparateRootsFeatureTest extends TestCase
{
    /** Vorlagenpfad relativ zur Projektwurzel, kein Standardwert. */
    private const TEMPLATE_PATH = 'vorlagen/eigene';
    private const PACKAGE_DIRS = [
        'src/resources/pipeline-config',
        'src/resources/schemas',
        'src/resources/assets',
        'src/resources/project-public',
    ];
    private const BUILD_PLAN_SCHEMA =
        'src/resources/schemas/build-plan.schema.json';
    /** Schemas der Laufzeit, die nur das Laufzeit-Paket liefert. */
    private const RUNTIME_SCHEMAS = [
        'site.schema.json',
        'contact-form.schema.json',
        'contact-messages.schema.json',
    ];

    private string $base;
    private string $package;
    private string $project;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/separate-roots-'
            . bin2hex(random_bytes(6));
        mkdir($base . '/paket', 0775, true);
        mkdir($base . '/projekt', 0775, true);
        $this->base = (string) realpath($base);
        $this->package = $this->base . '/paket';
        $this->project = $this->base . '/projekt';
        $this->createPackage();
        $this->createProject();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->base);
    }

    public function testBuildWritesArtifactsIntoProjectRoot(): void
    {
        $before = $this->packageSnapshot();

        $tester = $this->build();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertFileExists(
            $this->project . '/var/config/config.json'
        );
        $config = json_decode(
            (string) file_get_contents(
                $this->project . '/var/config/config.json'
            ),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        self::assertSame(
            self::TEMPLATE_PATH,
            $config['values']['TEMPLATE_PATH']
        );
        $html = $this->project . '/var/cache/html';
        foreach (['de', 'en'] as $lang) {
            self::assertFileExists("{$html}/start/{$lang}/index.html");
            self::assertFileExists("{$html}/privat-demo.{$lang}.html");
        }
        foreach (
            [
                'public/css/site.css',
                'public/robots.txt',
                'public/js/contact-keep.js',
                'public/notizen-media/punkt.svg',
                'public/index.php',
                'public/.htaccess',
            ] as $target
        ) {
            self::assertFileExists($this->project . '/' . $target);
        }
        self::assertFileEquals(
            $this->package . '/src/resources/assets/js/contact-keep.js',
            $this->project . '/public/js/contact-keep.js'
        );
        self::assertDirectoryDoesNotExist($this->project . '/src');
        self::assertDirectoryDoesNotExist($this->package . '/var');
        self::assertDirectoryDoesNotExist($this->package . '/public');
        self::assertSame($before, $this->packageSnapshot());
    }

    public function testRuntimeSchemasComeFromRuntimePackage(): void
    {
        foreach (self::RUNTIME_SCHEMAS as $name) {
            self::assertFileDoesNotExist(
                $this->package . '/src/resources/schemas/' . $name
            );
            self::assertFileExists(
                RuntimePackage::root() . '/src/resources/schemas/'
                    . $name
            );
        }

        $tester = $this->build();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertStringContainsString(
            'Kontakt: OK',
            $tester->getDisplay()
        );
    }

    public function testMissingBuildPlanSchemaStopsBuild(): void
    {
        $schema = $this->package . '/' . self::BUILD_PLAN_SCHEMA;
        unlink($schema);

        $tester = $this->build();

        self::assertNotSame(0, $tester->getStatusCode());
        self::assertStringContainsString(
            $schema,
            $tester->getDisplay()
        );
    }

    public function testRuntimeAnswersPageForProjectWithoutSrc(): void
    {
        $tester = $this->build();
        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertDirectoryDoesNotExist($this->project . '/src');

        $app = AppBuilder::build(
            new ConfigCompiled($this->project),
            $this->project,
            $this->base
        );
        $response = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/?lang=de')
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            (string) file_get_contents(
                $this->project . '/var/cache/html/start/de/index.html'
            ),
            (string) $response->getBody()
        );
    }

    private function build(): CommandTester
    {
        $tester = new CommandTester(new BuildCommand(
            new CliContext($this->package, $this->project)
        ));
        $tester->execute(['pipeline' => 'dev']);
        return $tester;
    }

    private function createPackage(): void
    {
        $fs = new Filesystem();
        foreach (self::PACKAGE_DIRS as $dir) {
            $fs->mirror(
                $this->repoRoot() . '/' . $dir,
                $this->package . '/' . $dir
            );
        }
        $fs->copy(
            $this->repoRoot() . '/scripts/template-css.mjs',
            $this->package . '/scripts/template-css.mjs'
        );
    }

    /**
     * Testvorlage unter TEMPLATE_PATH, Inhalte der Testinstanz unter
     * inhalt, deren pipeline-config/dev.yaml und .local/dev.yaml mit
     * TEMPLATE_PATH und CONTENT_PATH relativ zur Projektwurzel. Das
     * Node-Werkzeug liegt in der Paketwurzel.
     */
    private function createProject(): void
    {
        $fs = new Filesystem();
        $fs->mirror(
            $this->repoRoot() . '/tests/vorlage',
            $this->project . '/' . self::TEMPLATE_PATH
        );
        $fs->mirror(
            $this->repoRoot() . '/tests/vorlage/fixtures',
            $this->project . '/inhalt'
        );
        // Der Notizen-Befehl der Testvorlage lädt vendor/autoload.php
        // der Projektwurzel.
        $fs->symlink(
            $this->repoRoot() . '/vendor',
            $this->project . '/vendor'
        );
        $fs->symlink(
            $this->repoRoot() . '/node_modules',
            $this->package . '/node_modules'
        );
        $fs->copy(
            $this->repoRoot() . '/postcss.config.cjs',
            $this->package . '/postcss.config.cjs'
        );
        $fs->copy(
            $this->repoRoot() . '/tests/instanz/dev.yaml',
            $this->project . '/pipeline-config/dev.yaml'
        );
        $fs->dumpFile(
            $this->project . '/.local/dev.yaml',
            "app:\n"
                . '  TEMPLATE_PATH: ' . self::TEMPLATE_PATH . "\n"
                . "content:\n"
                . "  CONTENT_PATH: inhalt\n"
        );
    }

    /** @return array<string, string> relativer Pfad => sha1 */
    private function packageSnapshot(): array
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $this->package,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $snapshot = [];
        foreach ($files as $file) {
            $relative = substr(
                $file->getPathname(),
                strlen($this->package) + 1
            );
            $snapshot[$relative] = $file->isDir()
                ? 'dir'
                : sha1_file($file->getPathname());
        }
        ksort($snapshot);
        return $snapshot;
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
