<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\RuntimePackage;
use Gaksash\Runtime\AppBuilder;
use Gaksash\Runtime\ConfigCompiled;
use Gaksash\Runtime\Module\SiteModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Laufzeit-Modul der Testvorlage (php/Runtime, Klassenname in modules):
 * Wege und Task-Handler kommen aus der Vorlage, ohne Gerüst-Datei. Die
 * Projektwurzel ist ein Temp-Ordner wie in TestvorlageFeatureTest.
 */
final class TestvorlageRuntimeModuleFeatureTest extends TestCase
{
    private const MODULE = 'Testvorlage\Runtime\AngebotModule';

    private string $project;

    protected function setUp(): void
    {
        $project = sys_get_temp_dir() . '/testvorlage-modul-'
            . bin2hex(random_bytes(6));
        mkdir($project, 0775, true);
        $this->project = (string) realpath($project);
        $repo = $this->repoRoot();
        $fs = new Filesystem();
        $fs->mirror($repo . '/tests/vorlage', $this->project . '/vorlage');
        $fs->mirror(
            $repo . '/tests/instanz/inhalt',
            $this->project . '/inhalt'
        );
        $fs->copy(
            $repo . '/tests/instanz/dev.yaml',
            $this->project . '/pipeline-config/dev.yaml'
        );
        $fs->symlink($repo . '/vendor', $this->project . '/vendor');
        $this->build();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    /** Angebot ansehen: ohne Token 403 (mit Token: Verbrauchertest). */
    public function testAngebotPageNeedsToken(): void
    {
        $response = $this->get($this->app(), '/angebot', 'de');

        self::assertSame(403, $response->getStatusCode());
    }

    /** Angebot annehmen: ohne CAPTCHA-Antwort 400. */
    public function testAngebotAcceptNeedsCaptchaAnswer(): void
    {
        $app = $this->app();
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/angebot/annehmen')
            ->withHeader('Accept-Language', 'de')
            ->withParsedBody(['firma' => 'Muster GmbH']);

        $response = $app->handle($request);

        self::assertSame(400, $response->getStatusCode());
    }

    public function testAngebotTaskRunsHandlerOfModule(): void
    {
        $app = $this->app();
        $tasks = $this->project . '/var/tasks';
        (new Filesystem())->dumpFile(
            $tasks . '/20261205T000000Z-angebot.ini',
            "[task]\ntype=angebot\ntask_id=angebot-1\n"
                . "argument=hallo welt\n"
        );

        ob_start();
        try {
            $response = $this->get($app, '/tasks/dispatch');
        } finally {
            ob_end_clean();
        }

        self::assertSame("ok:1\n", (string) $response->getBody());
        self::assertStringEqualsFile(
            $tasks . '/results/angebot-1.result',
            "ok\nhallo welt"
        );
    }

    public function testMissingClassAbortsStart(): void
    {
        $class = 'Testvorlage\Runtime\Fehlt';
        $this->writeModule($class);

        $this->assertStartAborts(
            "Laufzeit-Modul modules[1]: Klasse {$class} fehlt"
        );
    }

    /** Alter Namensraum der Laufzeit: Klasse fehlt, Start bricht ab. */
    public function testModuleWithOldRuntimeNamespaceAbortsStart(): void
    {
        // Zur Laufzeit zusammengesetzt: kein Treffer der Namenssuche.
        $class = 'App' . '\\Http\\Module\\AngebotModule';
        $this->writeModule($class);

        $this->assertStartAborts(
            "Laufzeit-Modul modules[1]: Klasse {$class} fehlt"
        );
    }

    public function testClassWithoutSiteModuleAbortsStart(): void
    {
        // Build-Renderer der Vorlage: vorhanden, aber kein SiteModule.
        $class = 'Testvorlage\SeitenRenderer';
        $this->writeModule($class);

        $this->assertStartAborts(
            "Laufzeit-Modul modules[1]: Klasse {$class} erfüllt "
                . SiteModule::class . ' nicht'
        );
    }

    public function testMissingAutoloadAbortsStart(): void
    {
        $autoload = $this->project . '/vorlage/autoload.php';
        (new Filesystem())->remove($autoload);

        $this->assertStartAborts(
            'Laufzeit-Modul modules[1]: Klasse ' . self::MODULE
                . " braucht {$autoload}, die Datei fehlt"
        );
    }

    /** Modulklasse ohne runtime_php: Build und Start brechen ab. */
    public function testModuleClassWithoutRuntimePhpAbortsBuildAndStart(): void
    {
        $path = $this->project . '/vorlage/build/site.yaml';
        $site = Yaml::parseFile($path);
        unset($site['runtime_php']);
        file_put_contents($path, Yaml::dump($site, 4));
        $message = 'Site-Definition: modules[1] nennt die Klasse '
            . self::MODULE . ', runtime_php fehlt';

        $tester = $this->runBuild();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            $message,
            $tester->getDisplay()
        );
        $this->assertStartAborts($message);
    }

    private function assertStartAborts(string $message): void
    {
        try {
            $this->app();
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** Ersetzt die Klasse des Eintrags mit Pfad /angebot. */
    private function writeModule(string $class): void
    {
        $path = $this->project . '/vorlage/build/site.yaml';
        $site = Yaml::parseFile($path);
        self::assertSame(self::MODULE, $site['modules'][1]['module']);
        $site['modules'][1]['module'] = $class;
        file_put_contents($path, Yaml::dump($site, 4));
    }

    private function build(): void
    {
        $tester = $this->runBuild();
        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
    }

    private function runBuild(): CommandTester
    {
        $tester = new CommandTester(new BuildCommand(
            new CliContext($this->repoRoot(), $this->project)
        ));
        $tester->execute(['pipeline' => 'dev']);
        return $tester;
    }

    private function app(): App
    {
        return AppBuilder::build(
            new ConfigCompiled($this->project),
            $this->project,
            dirname($this->project),
            RuntimePackage::root()
        );
    }

    /** @param App<ContainerInterface|null> $app */
    private function get(
        App $app,
        string $path,
        string $lang = ''
    ): ResponseInterface {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', $path);
        if ($lang !== '') {
            $request = $request->withHeader('Accept-Language', $lang);
        }
        return $app->handle($request);
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
