<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Builder-Art „Befehl“: startet ein externes Programm ohne Shell
 * und prüft danach die im Build-Plan erklärten Ausgaben.
 *
 * Vertrag zum Programm: Arbeitsordner ist der App-Root. Das Gerüst
 * setzt abschließend BUILD_CONTENT_PATH, BUILD_LANGS, BUILD_BASE_PATH,
 * BUILD_OUT_DIR, BUILD_PUBLIC_DIR und BUILD_SITE_NAME (Wert von
 * SITE_NAME). Vor dem Lauf prüft das Gerüst die im Build-Plan unter
 * schemas gebundenen Inhaltsdateien gegen die Schemas der Vorlage
 * (CommandContentValidator); ungültiger Inhalt startet kein Programm.
 *
 * BUILD_PUBLIC_DIR (var/cache/public) ist der Bereitstellungsordner
 * für public-Ausgaben: Das Gerüst leert ihn vor jedem Lauf und kopiert
 * danach nur die im Build-Plan erklärten Dateien und Ordner an
 * denselben relativen Pfad unter public/.
 */
final class CommandBuilder implements ContentRendererInterface
{
    public const TIMEOUT_SECONDS = 300;

    private const STDERR_TAIL_LINES = 20;

    /**
     * @param list<string> $argv
     * @param list<string> $outputs Pfade relativ zu BUILD_OUT_DIR
     *     mit Platzhalter {lang}
     * @param list<PublicOutput> $public geprüfte public-Ausgaben
     *     relativ zu BUILD_PUBLIC_DIR
     * @param CommandContentValidator|null $content Prüfung der
     *     gebundenen Inhaltsdateien; ohne sie gibt es keine Bindung
     */
    public function __construct(
        private readonly int $number,
        private readonly array $argv,
        private readonly array $outputs,
        private readonly array $public,
        private readonly ConfigValues $config,
        private readonly string $rootPath,
        private readonly ?CommandContentValidator $content = null
    ) {
    }

    public function render(OutputInterface $output): void
    {
        $outDir = Path::join($this->rootPath, 'var', 'cache', 'html');
        $publicDir = $this->publicDir();
        $langs = $this->resolveLangs();
        $expected = $this->expectedFiles($outDir, $langs);
        $this->removeFiles($expected);
        $this->preparePublic($publicDir);

        $process = new Process(
            $this->argv,
            $this->rootPath,
            $this->environment($outDir, $publicDir),
            null,
            self::TIMEOUT_SECONDS
        );
        try {
            $process->run();
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException(
                "{$this->label()} abgebrochen: " . $e->getMessage(),
                0,
                $e
            );
        }

        $exitCode = $process->getExitCode();
        if ($exitCode !== 0) {
            throw new \RuntimeException(
                "{$this->label()} endete mit Exit-Code {$exitCode}: "
                    . $this->stderrTail($process->getErrorOutput())
            );
        }

        $missing = array_values(array_filter(
            $expected,
            static fn (string $path): bool => !is_file($path)
        ));
        if ($missing !== []) {
            throw new \RuntimeException(
                "{$this->label()} hat erklärte Ausgaben nicht erzeugt: "
                    . implode(', ', $missing)
            );
        }

        $this->checkPublic($publicDir);
        $copied = $this->copyPublic($publicDir);

        $output->writeln(
            "Befehl {$this->argv[0]}: " . count($expected)
                . " Ausgaben erzeugt, {$copied} public-Dateien kopiert"
        );
    }

    public function sectionKey(): ?string
    {
        return null;
    }

    public function validateContent(OutputInterface $output): bool
    {
        return $this->content?->validateContent($output) ?? true;
    }

    /** @return list<string> */
    public function schemaNames(): array
    {
        return $this->content?->schemaNames() ?? [];
    }

    private function label(): string
    {
        return "Build-Plan, Eintrag {$this->number}: "
            . "Befehl {$this->argv[0]}";
    }

    private function publicDir(): string
    {
        return Path::join($this->rootPath, 'var', 'cache', 'public');
    }

    private function publicTarget(PublicOutput $public): string
    {
        return Path::join(
            $this->rootPath,
            'public',
            $public->relative()
        );
    }

    /**
     * Leert den Bereitstellungsordner und entfernt die erklärten Ziele
     * unter public/, damit weder Reste noch alte Hash-Dateien bleiben.
     */
    private function preparePublic(string $publicDir): void
    {
        $fs = new Filesystem();
        $targets = array_map(
            fn (PublicOutput $public): string =>
                $this->publicTarget($public),
            $this->public
        );
        try {
            $fs->remove([$publicDir, ...$targets]);
            $fs->mkdir($publicDir, 0775);
        } catch (IOException $e) {
            throw new \RuntimeException(
                "{$this->label()}: public-Ausgaben nicht vorbereitet: "
                    . $e->getMessage(),
                0,
                $e
            );
        }
    }

    private function checkPublic(string $publicDir): void
    {
        foreach ($this->public as $public) {
            $source = Path::join($publicDir, $public->relative());
            $present = $public->isDir
                ? is_dir($source) && $this->filesIn($source) !== []
                : is_file($source);
            if (!$present) {
                $shown = $public->isDir ? $source . '/' : $source;
                throw new \RuntimeException(
                    "{$this->label()} hat erklärte public-Ausgabe "
                        . "nicht erzeugt: {$shown}"
                );
            }
        }
    }

    /** Kopiert nur die erklärten Einträge; Zahl der Dateien. */
    private function copyPublic(string $publicDir): int
    {
        $count = 0;
        foreach ($this->public as $public) {
            $source = Path::join($publicDir, $public->relative());
            $target = $this->publicTarget($public);
            $pairs = $public->isDir
                ? array_map(
                    static fn (string $file): array => [
                        Path::join($source, $file),
                        Path::join($target, $file),
                    ],
                    $this->filesIn($source)
                )
                : [[$source, $target]];
            $this->copyFiles($pairs);
            $count += count($pairs);
        }
        return $count;
    }

    /** @param list<array{string, string}> $pairs Quelle, Ziel */
    private function copyFiles(array $pairs): void
    {
        $fs = new Filesystem();
        try {
            foreach ($pairs as [$source, $target]) {
                $fs->copy($source, $target, true);
            }
        } catch (IOException $e) {
            throw new \RuntimeException(
                "{$this->label()}: public-Ausgabe nicht kopiert: "
                    . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /** @return list<string> Dateien unter $dir, relativ und sortiert */
    private function filesIn(string $dir): array
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $dir,
                \FilesystemIterator::SKIP_DOTS
            )
        );
        $files = [];
        foreach ($iterator as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                $files[] = Path::makeRelative(
                    $item->getPathname(),
                    $dir
                );
            }
        }
        sort($files);
        return $files;
    }

    /** @return array<string, string> */
    private function environment(
        string $outDir,
        string $publicDir
    ): array {
        $contentPath = $this->config->get('CONTENT_PATH');
        return [
            'BUILD_CONTENT_PATH' => Path::isAbsolute($contentPath)
                ? $contentPath
                : Path::join($this->rootPath, $contentPath),
            'BUILD_LANGS' => $this->config->get('CONTENT_LANGS'),
            'BUILD_BASE_PATH' => $this->config->get('APP_BASE_PATH'),
            'BUILD_OUT_DIR' => $outDir,
            'BUILD_PUBLIC_DIR' => $publicDir,
            'BUILD_SITE_NAME' => $this->config->get('SITE_NAME'),
        ];
    }

    /**
     * @param list<string> $langs
     * @return list<string>
     */
    private function expectedFiles(string $outDir, array $langs): array
    {
        $files = [];
        foreach ($this->outputs as $relative) {
            $variants = str_contains($relative, '{lang}')
                ? array_map(
                    static fn (string $lang): string =>
                        str_replace('{lang}', $lang, $relative),
                    $langs
                )
                : [$relative];
            foreach ($variants as $variant) {
                $files[] = Path::join($outDir, $variant);
            }
        }
        return array_values(array_unique($files));
    }

    /** @param list<string> $files */
    private function removeFiles(array $files): void
    {
        foreach ($files as $file) {
            if (is_file($file) && !unlink($file)) {
                throw new \RuntimeException(
                    "{$this->label()}: Ausgabe nicht entfernbar: "
                        . $file
                );
            }
        }
    }

    /** @return list<string> */
    private function resolveLangs(): array
    {
        $langs = [];
        $parts = explode(',', $this->config->get('CONTENT_LANGS'));
        foreach ($parts as $part) {
            $value = strtolower(trim($part));
            if ($value !== '') {
                $langs[] = $value;
            }
        }
        $langs = array_values(array_unique($langs));
        if ($langs === []) {
            throw new \RuntimeException(
                'Konfiguration ungültig: CONTENT_LANGS'
            );
        }
        return $langs;
    }

    private function stderrTail(string $stderr): string
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $stderr) ?: []),
            static fn(string $line): bool => $line !== ''
        ));
        $tail = array_slice($lines, -self::STDERR_TAIL_LINES);
        return implode("\n", $tail);
    }
}
