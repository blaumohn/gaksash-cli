<?php

namespace App\Cli\Site;

use Symfony\Component\Filesystem\Path;

/**
 * Liest die output-Felder aus build/assets/css/entries.json der Vorlage
 * (Ziele von build css, relativ zum App-Root). Gebaut wird das CSS von
 * scripts/template-css.mjs; hier zählen nur die Ziele.
 */
final class CssEntryTargets
{
    public const LIST_FILE = 'build/assets/css/entries.json';

    public function __construct(private readonly string $templateRoot)
    {
    }

    public function listPath(): string
    {
        return Path::join($this->templateRoot, self::LIST_FILE);
    }

    /**
     * Ziele mit Eintragsnummer; ohne Datei keine.
     *
     * @return list<array{number: int, output: string}>
     */
    public function targets(): array
    {
        $listPath = $this->listPath();
        if (!is_file($listPath)) {
            return [];
        }
        $targets = [];
        foreach (self::entries($listPath) as $index => $entry) {
            $number = $index + 1;
            $targets[] = [
                'number' => $number,
                'output' => self::output($entry, $number, $listPath),
            ];
        }
        return $targets;
    }

    /** @return list<mixed> */
    private static function entries(string $listPath): array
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
                "CSS-Eingangsliste: JSON-Fehler ({$listPath}): "
                    . $e->getMessage(),
                0,
                $e
            );
        }
        $entries = is_array($data) ? ($data['entries'] ?? null) : null;
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new \RuntimeException(
                'CSS-Eingangsliste ungültig, entries fehlt: '
                    . $listPath
            );
        }
        return $entries;
    }

    private static function output(
        mixed $entry,
        int $number,
        string $listPath
    ): string {
        $output = is_array($entry) ? ($entry['output'] ?? null) : null;
        if (!is_string($output) || $output === '') {
            throw new \RuntimeException(
                "CSS-Eingangsliste, Eintrag {$number}: output "
                    . "erforderlich ({$listPath})"
            );
        }
        return $output;
    }
}
