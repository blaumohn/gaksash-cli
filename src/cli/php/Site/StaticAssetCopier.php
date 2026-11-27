<?php

namespace App\Cli\Site;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Kopiert die in build/assets/static.json der Vorlage deklarierten
 * öffentlichen Dateien bytegleich an ihr Ziel unter public/.
 * Eingänge sind relativ zur Vorlagenwurzel, Ziele relativ zum App-Root.
 */
final class StaticAssetCopier
{
    public const LIST_FILE = 'build/assets/static.json';

    public function __construct(
        private readonly string $rootPath,
        private readonly string $templateRoot
    ) {
    }

    public function copy(OutputInterface $output): void
    {
        $listPath = Path::join($this->templateRoot, self::LIST_FILE);
        if (!is_file($listPath)) {
            return;
        }
        $files = $this->readList($listPath);
        foreach ($files as $file) {
            $this->copyFile($file['input'], $file['output'], $listPath);
        }
        $count = count($files);
        $output->writeln("Statische Dateien: {$count} kopiert");
    }

    /** @return list<array{input: string, output: string}> */
    private function readList(string $listPath): array
    {
        try {
            $data = json_decode(
                (string) file_get_contents($listPath),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $e) {
            throw new \RuntimeException(
                "Statische Dateiliste: JSON-Fehler ({$listPath}): "
                    . $e->getMessage(),
                0,
                $e
            );
        }
        $files = is_array($data) ? ($data['files'] ?? null) : null;
        if (!is_array($files) || !array_is_list($files)) {
            throw new \RuntimeException(
                'Statische Dateiliste ungültig, files fehlt: '
                    . $listPath
            );
        }
        $result = [];
        foreach ($files as $index => $file) {
            $result[] = $this->checkEntry($file, $index + 1, $listPath);
        }
        return $result;
    }

    /** @return array{input: string, output: string} */
    private function checkEntry(
        mixed $file,
        int $number,
        string $listPath
    ): array {
        $input = is_array($file) ? ($file['input'] ?? null) : null;
        $output = is_array($file) ? ($file['output'] ?? null) : null;
        if (!is_string($input) || !is_string($output)) {
            throw new \RuntimeException(
                "Statische Dateiliste, Eintrag {$number}: input und "
                    . "output erforderlich ({$listPath})"
            );
        }
        foreach ([$input, $output] as $path) {
            self::checkPath($path, $number, $listPath);
        }
        if (!str_starts_with($output, 'public/')) {
            throw new \RuntimeException(
                "Statische Dateiliste, Eintrag {$number}: Ziel muss "
                    . "unter public/ liegen: {$output} ({$listPath})"
            );
        }
        return ['input' => $input, 'output' => $output];
    }

    private static function checkPath(
        string $path,
        int $number,
        string $listPath
    ): void {
        $segments = preg_split('#[/\\\\]#', $path) ?: [];
        if (
            $path === ''
            || Path::isAbsolute($path)
            || in_array('..', $segments, true)
        ) {
            throw new \RuntimeException(
                "Statische Dateiliste, Eintrag {$number}: Pfad "
                    . "ungültig: {$path} ({$listPath})"
            );
        }
    }

    private function copyFile(
        string $input,
        string $output,
        string $listPath
    ): void {
        $source = Path::join($this->templateRoot, $input);
        if (!is_file($source)) {
            throw new \RuntimeException(
                "Statische Datei fehlt: {$source} "
                    . "(deklariert in {$listPath})"
            );
        }
        $target = Path::join($this->rootPath, $output);
        $dir = dirname($target);
        if (
            !is_dir($dir)
            && !mkdir($dir, 0775, true)
            && !is_dir($dir)
        ) {
            throw new \RuntimeException(
                "Zielordner konnte nicht angelegt werden: {$dir}"
            );
        }
        if (!copy($source, $target)) {
            throw new \RuntimeException(
                "Kopieren fehlgeschlagen: {$source} -> {$target}"
            );
        }
    }
}
