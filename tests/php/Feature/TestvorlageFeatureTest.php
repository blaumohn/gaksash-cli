<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Testvorlage des Gerüsts (tests/vorlage) mit Inhalten und Werten der
 * Testinstanz (tests/instanz). Der Code kommt aus dem Repo, die
 * Projektwurzel ist ein Temp-Ordner mit vorlage/, inhalt/ und
 * pipeline-config/dev.yaml; der Build schreibt nichts ins Repo.
 */
final class TestvorlageFeatureTest extends TestCase
{
    private const EXPECTED =
        __DIR__ . '/expected/testvorlage-artifacts.txt';
    /** Ausgabeorte des Builds relativ zur Projektwurzel. */
    private const OUTPUT_DIRS = ['var/cache', 'var/config', 'public'];

    private string $project;

    protected function setUp(): void
    {
        $project = sys_get_temp_dir() . '/testvorlage-'
            . bin2hex(random_bytes(6));
        mkdir($project, 0775, true);
        $this->project = (string) realpath($project);
        $repo = $this->repoRoot();
        $fs = new Filesystem();
        $fs->mirror(
            $repo . '/tests/vorlage',
            $this->project . '/vorlage'
        );
        $fs->mirror(
            $repo . '/tests/instanz/inhalt',
            $this->project . '/inhalt'
        );
        $fs->copy(
            $repo . '/tests/instanz/dev.yaml',
            $this->project . '/pipeline-config/dev.yaml'
        );
        // Das Befehls-Programm lädt vendor/autoload.php des
        // Projekts.
        $fs->symlink($repo . '/vendor', $this->project . '/vendor');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    public function testBuildWritesExpectedFiles(): void
    {
        $repoBefore = $this->repoOutputs();

        $tester = $this->build();

        self::assertSame(
            0,
            $tester->getStatusCode(),
            $tester->getDisplay()
        );
        self::assertSame($this->expectedFiles(), $this->outputs());
        self::assertSame($repoBefore, $this->repoOutputs());
    }

    #[DataProvider('contentFiles')]
    public function testMissingContentFileStopsBuild(string $file): void
    {
        $path = $this->project . '/inhalt/' . $file;
        (new Filesystem())->remove($path);

        $tester = $this->build();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString($path, $tester->getDisplay());
        self::assertDirectoryDoesNotExist(
            $this->project . '/var/cache'
        );
    }

    public function testMissingContentPathStopsBuildAndNamesPath(): void
    {
        $values = $this->project . '/pipeline-config/dev.yaml';
        $text = file_get_contents($values);
        self::assertIsString($text);
        $changed = str_replace(
            'CONTENT_PATH: inhalt',
            'CONTENT_PATH: gibt-es-nicht',
            $text
        );
        self::assertNotSame($text, $changed);
        file_put_contents($values, $changed);

        $tester = $this->build();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            $this->project . '/gibt-es-nicht',
            $tester->getDisplay()
        );
    }

    /** @return array<string, array{string}> */
    public static function contentFiles(): array
    {
        return [
            'Renderer' => ['start.yaml'],
            'Befehl' => ['notizen.yaml'],
        ];
    }

    private function build(): CommandTester
    {
        $tester = new CommandTester(new BuildCommand(
            new CliContext($this->repoRoot(), $this->project)
        ));
        $tester->execute(['pipeline' => 'dev']);
        return $tester;
    }

    /** @return list<string> */
    private function expectedFiles(): array
    {
        $lines = file(self::EXPECTED, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        return array_values(array_filter(
            $lines,
            static fn (string $line): bool => $line !== ''
        ));
    }

    /** @return list<string> Dateien der Ausgabeorte, sortiert */
    private function outputs(): array
    {
        return array_keys($this->filesUnder($this->project));
    }

    /** @return array<string, int|false> Ausgaben im Repo mit mtime */
    private function repoOutputs(): array
    {
        $root = $this->repoRoot();
        $files = [];
        foreach (array_keys($this->filesUnder($root)) as $path) {
            $files[$path] = filemtime($root . '/' . $path);
        }
        return $files;
    }

    /** @return array<string, true> Pfad relativ zu $root, sortiert */
    private function filesUnder(string $root): array
    {
        $files = [];
        foreach (self::OUTPUT_DIRS as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $root . '/' . $dir,
                    FilesystemIterator::SKIP_DOTS
                )
            );
            foreach ($items as $item) {
                $path = $item->getPathname();
                $files[substr($path, strlen($root) + 1)] = true;
            }
        }
        ksort($files);
        return $files;
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
