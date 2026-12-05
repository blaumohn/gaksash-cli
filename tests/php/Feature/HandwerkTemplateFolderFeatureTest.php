<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Handwerk-Vorlage in einem Projekt, dessen Vorlagenordner anders
 * heißt als im Monorepo: Der echte Astro-Build erzeugt byte-gleiche
 * Ausgaben wie unter vorlagen/handwerk. node_modules der Vorlage ist
 * ein Symlink auf die Installation im Repo; Filesystem::remove folgt
 * ihm nicht.
 */
final class HandwerkTemplateFolderFeatureTest extends TestCase
{
    private const HANDWERK = 'vorlagen/handwerk';
    private const OTHER = 'eigene/werkstatt';
    private const SKIPPED = ['node_modules', '.astro', 'dist'];
    private const OUTPUT_DIRS = ['var/cache/html', 'public'];
    private const SETUP_HINT = 'einmal vorab: .venv/bin/python'
        . ' scripts/site.py vorlagen/handwerk/demo-site setup preview'
        . ' (cli setup, npm ci in vorlagen/handwerk)';

    private string $base;

    protected function setUp(): void
    {
        TemplateDeps::require(
            $this->modules(),
            self::HANDWERK . '/node_modules',
            self::SETUP_HINT
        );
        $base = sys_get_temp_dir() . '/handwerk-folder-'
            . bin2hex(random_bytes(6));
        mkdir($base, 0775, true);
        $this->base = (string) realpath($base);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            (new Filesystem())->remove($this->base);
        }
    }

    public function testOtherFolderNameGivesSameOutputs(): void
    {
        $expected = $this->build('monorepo', self::HANDWERK);
        $actual = $this->build('eigenes', self::OTHER);

        self::assertArrayHasKey(
            'var/cache/html/home/de/index.html',
            $expected
        );
        self::assertSame($expected, $actual);
    }

    /** @return array<string, string> Ausgabedatei => sha1 */
    private function build(string $name, string $template): array
    {
        $project = $this->base . '/' . $name;
        $this->createProject($project, $template);
        $tester = new CommandTester(new BuildCommand(
            new CliContext($this->repoRoot(), $project)
        ));
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        self::assertSame(0, $exitCode, $tester->getDisplay());
        return $this->outputs($project);
    }

    private function createProject(
        string $project,
        string $template
    ): void {
        $fs = new Filesystem();
        $source = $this->repoRoot() . '/' . self::HANDWERK;
        $target = $project . '/' . $template;
        $fs->mkdir($target);
        $skip = array_merge(['.', '..'], self::SKIPPED);
        foreach (array_diff(scandir($source) ?: [], $skip) as $item) {
            $path = $source . '/' . $item;
            is_dir($path)
                ? $fs->mirror($path, $target . '/' . $item)
                : $fs->copy($path, $target . '/' . $item);
        }
        $fs->symlink($this->modules(), $target . '/node_modules');
        $fs->copy(
            $this->repoRoot() . '/pipeline-config/dev.yaml',
            $project . '/pipeline-config/dev.yaml'
        );
        $fs->dumpFile(
            $project . '/.local/dev.yaml',
            "app:\n  TEMPLATE_PATH: {$template}\n"
                . "content:\n"
                . "  CONTENT_PATH: {$template}/fixtures\n"
                . "  CONTENT_LANGS: \"de,en\"\n"
        );
    }

    /** @return array<string, string> Ausgabedatei => sha1 */
    private function outputs(string $project): array
    {
        $outputs = [];
        foreach (self::OUTPUT_DIRS as $dir) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $project . '/' . $dir,
                    FilesystemIterator::SKIP_DOTS
                )
            );
            foreach ($files as $file) {
                $path = $file->getPathname();
                $relative = substr($path, strlen($project) + 1);
                $outputs[$relative] = (string) sha1_file($path);
            }
        }
        ksort($outputs);
        return $outputs;
    }

    private function modules(): string
    {
        return $this->repoRoot() . '/' . self::HANDWERK
            . '/node_modules';
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
