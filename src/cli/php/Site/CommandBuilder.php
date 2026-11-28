<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Builder-Art „Befehl“: startet ein externes Programm ohne Shell
 * und prüft danach die im Build-Plan erklärten Ausgaben.
 *
 * Vertrag zum Programm: Arbeitsordner ist der App-Root. Das Gerüst
 * setzt abschließend BUILD_CONTENT_PATH, BUILD_LANGS, BUILD_BASE_PATH,
 * BUILD_OUT_DIR und BUILD_SITE_NAME (Wert von SITE_NAME).
 */
final class CommandBuilder implements ContentRendererInterface
{
    public const TIMEOUT_SECONDS = 300;

    private const STDERR_TAIL_LINES = 20;

    /**
     * @param list<string> $argv
     * @param list<string> $outputs Pfade relativ zu BUILD_OUT_DIR
     *     mit Platzhalter {lang}
     */
    public function __construct(
        private readonly int $number,
        private readonly array $argv,
        private readonly array $outputs,
        private readonly ConfigValues $config,
        private readonly string $rootPath
    ) {
    }

    public function render(OutputInterface $output): void
    {
        $outDir = Path::join($this->rootPath, 'var', 'cache', 'html');
        $langs = $this->resolveLangs();
        $expected = $this->expectedFiles($outDir, $langs);
        $this->removeFiles($expected);

        $process = new Process(
            $this->argv,
            $this->rootPath,
            $this->environment($outDir),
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

        $output->writeln(
            "Befehl {$this->argv[0]}: " . count($expected)
                . ' Ausgaben erzeugt'
        );
    }

    public function sectionKey(): ?string
    {
        return null;
    }

    public function validateContent(OutputInterface $output): bool
    {
        return true;
    }

    /** @return list<string> */
    public function schemaNames(): array
    {
        return [];
    }

    private function label(): string
    {
        return "Build-Plan, Eintrag {$this->number}: "
            . "Befehl {$this->argv[0]}";
    }

    /** @return array<string, string> */
    private function environment(string $outDir): array
    {
        $contentPath = $this->config->get('CONTENT_PATH');
        return [
            'BUILD_CONTENT_PATH' => Path::isAbsolute($contentPath)
                ? $contentPath
                : Path::join($this->rootPath, $contentPath),
            'BUILD_LANGS' => $this->config->get('CONTENT_LANGS'),
            'BUILD_BASE_PATH' => $this->config->get('APP_BASE_PATH'),
            'BUILD_OUT_DIR' => $outDir,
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
