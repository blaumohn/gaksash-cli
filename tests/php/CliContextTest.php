<?php

declare(strict_types=1);

use App\Cli\CliContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Paketwurzel und Projektwurzel im CliContext und in bin/cli
 * (APP_PROJECT_ROOT).
 */
final class CliContextTest extends TestCase
{
    private const PACKAGE = 'local/shared-hosting-site-toolkit';

    private ?string $base = null;

    protected function tearDown(): void
    {
        if ($this->base !== null) {
            (new Filesystem())->remove($this->base);
        }
    }

    public function testWithoutProjectRootBothArePackageRoot(): void
    {
        $context = new CliContext('/paket');

        self::assertSame('/paket', $context->packageRoot());
        self::assertSame('/paket', $context->projectRoot());
    }

    public function testSeparateRootsStaySeparate(): void
    {
        $context = new CliContext('/paket', '/projekt');

        self::assertSame('/paket', $context->packageRoot());
        self::assertSame('/projekt', $context->projectRoot());
    }

    public function testContextHasNoAppRoot(): void
    {
        self::assertFalse(method_exists(CliContext::class, 'appRoot'));
        self::assertFalse(method_exists(
            \App\Cli\Command\BaseCliCommand::class,
            'appRoot'
        ));
    }

    public function testCliStopsForProjectRootThatIsNoFolder(): void
    {
        $missing = sys_get_temp_dir() . '/cli-projekt-gibt-es-nicht-'
            . bin2hex(random_bytes(6));

        $process = $this->runCli(['list'], $missing);

        self::assertSame(1, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertSame(
            'APP_PROJECT_ROOT ist kein Ordner: ' . $missing . "\n",
            $process->getErrorOutput()
        );
    }

    public function testCliResolvesTemplateAgainstProjectRoot(): void
    {
        $base = sys_get_temp_dir() . '/cli-projekt-'
            . bin2hex(random_bytes(6));
        mkdir($base . '/vorlagen/probe', 0775, true);
        $this->base = (string) realpath($base);
        $this->copyInstanceConfig($this->base);

        $process = $this->runCli(
            ['template', 'dev', 'root', '--', 'vorlagen/probe'],
            $this->base
        );

        self::assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput()
        );
        self::assertSame(
            $this->base . "/vorlagen/probe\n",
            $process->getOutput()
        );
        self::assertSame(['pipeline-config', 'vorlagen'], array_values(array_diff(
            scandir($this->base) ?: [],
            ['.', '..']
        )));
    }

    public function testCliSkipsProjectVendorWithoutEntry(): void
    {
        $project = $this->createProjectWithVendor();
        $this->writeInstalled(
            $project,
            'fremd/paket',
            dirname(__DIR__, 2)
        );

        $this->assertPackageVendorLoaded($project);
    }

    public function testCliSkipsProjectVendorNotInstalled(): void
    {
        $project = $this->createProjectWithVendor();

        $this->assertPackageVendorLoaded($project);
    }

    public function testCliSkipsProjectVendorWithOtherCopy(): void
    {
        $project = $this->createProjectWithVendor();
        mkdir($project . '/andere-kopie');
        $this->writeInstalled(
            $project,
            self::PACKAGE,
            $project . '/andere-kopie'
        );

        $this->assertPackageVendorLoaded($project);
    }

    public function testCliLoadsProjectVendorWithThisPackage(): void
    {
        $project = $this->createProjectWithVendor();
        $this->writeInstalled(
            $project,
            self::PACKAGE,
            dirname(__DIR__, 2)
        );

        $process = $this->runTemplateRoot('x', $project);

        self::assertSame(7, $process->getExitCode());
    }

    #[DataProvider('unsetProjectRoots')]
    public function testCliTreatsEmptyOrMissingProjectRootAsUnset(
        string|false $projectRoot
    ): void {
        $process = $this->runTemplateRoot(
            'vorlagen/karriere',
            $projectRoot
        );

        self::assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput()
        );
        self::assertSame(
            dirname(__DIR__, 2) . "/vorlagen/karriere\n",
            $process->getOutput()
        );
        self::assertSame('', $process->getErrorOutput());
    }

    /** @return array<string, array{string|false}> */
    public static function unsetProjectRoots(): array
    {
        return ['leer' => [''], 'fehlt' => [false]];
    }

    /** Projekt, dessen vendor/autoload.php mit Exit 7 abbricht. */
    private function createProjectWithVendor(): string
    {
        $base = sys_get_temp_dir() . '/cli-projekt-'
            . bin2hex(random_bytes(6));
        mkdir($base . '/vendor/composer', 0775, true);
        mkdir($base . '/x');
        $this->base = (string) realpath($base);
        $this->copyInstanceConfig($this->base);
        file_put_contents(
            $this->base . '/vendor/autoload.php',
            "<?php exit(7);\n"
        );
        return $this->base;
    }

    /** Werte der Testinstanz als pipeline-config/dev.yaml des Projekts. */
    private function copyInstanceConfig(string $project): void
    {
        (new Filesystem())->copy(
            dirname(__DIR__) . '/instanz/dev.yaml',
            $project . '/pipeline-config/dev.yaml'
        );
    }

    private function writeInstalled(
        string $project,
        string $package,
        string $installPath
    ): void {
        $versions = [$package => ['install_path' => $installPath]];
        file_put_contents(
            $project . '/vendor/composer/installed.php',
            '<?php return '
                . var_export(['versions' => $versions], true) . ";\n"
        );
    }

    private function assertPackageVendorLoaded(string $project): void
    {
        $process = $this->runTemplateRoot('x', $project);

        self::assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput()
        );
        self::assertSame(
            $project . "/x\n",
            $process->getOutput()
        );
    }

    private function runTemplateRoot(
        string $path,
        string|false $projectRoot
    ): Process {
        return $this->runCli(
            ['template', 'dev', 'root', '--', $path],
            $projectRoot
        );
    }

    /**
     * @param list<string> $args
     * @param string|false $projectRoot false entfernt APP_PROJECT_ROOT
     */
    private function runCli(
        array $args,
        string|false $projectRoot
    ): Process {
        $process = new Process(
            array_merge(
                [PHP_BINARY, dirname(__DIR__, 2) . '/bin/cli'],
                $args
            ),
            sys_get_temp_dir(),
            ['APP_PROJECT_ROOT' => $projectRoot]
        );
        $process->run();
        return $process;
    }
}
