<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use App\Http\View\RuntimePageMarkers;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Build-Prüfung der Laufzeitseiten aus views der Site-Definition: Nach
 * den Buildern muss die Sprachauswahl und je Sprache aus CONTENT_LANGS
 * die Fehlerseite unter var/cache/html liegen und vollständig markiert
 * sein. Dieselben Markierungen prüft die Laufzeit.
 */
final class RuntimeViewsCheck
{
    /**
     * @param string $langSelectArtifact Artefaktpfad ohne Platzhalter
     * @param string $errorArtifact Artefaktpfad mit {lang}
     */
    public function __construct(
        private readonly string $langSelectArtifact,
        private readonly string $errorArtifact,
        private readonly ConfigValues $config,
        private readonly string $rootPath
    ) {
    }

    public function check(OutputInterface $output): void
    {
        $langs = $this->langs();
        $problems = [];
        $select = $this->langSelectArtifact;
        $html = $this->read($select, $problems);
        $lines = $html === null
            ? []
            : RuntimePageMarkers::langSelectProblems($html, $langs);
        foreach ($lines as $line) {
            $problems[] = "Laufzeitseite {$select}: {$line}";
        }
        foreach ($langs as $lang) {
            $error = strtr($this->errorArtifact, ['{lang}' => $lang]);
            $html = $this->read($error, $problems);
            $lines = $html === null
                ? []
                : RuntimePageMarkers::errorProblems($html);
            foreach ($lines as $line) {
                $problems[] = "Laufzeitseite {$error}: {$line}";
            }
        }
        if ($problems !== []) {
            throw new \RuntimeException(implode('; ', $problems));
        }
        $output->writeln('Laufzeitseiten: OK');
    }

    /** @param list<string> $problems */
    private function read(string $relative, array &$problems): ?string
    {
        $path = Path::join(
            $this->rootPath,
            'var',
            'cache',
            'html',
            $relative
        );
        $html = is_file($path) ? file_get_contents($path) : false;
        if ($html === false) {
            $problems[] = "Laufzeitseite fehlt: {$relative} ({$path})";
            return null;
        }
        return $html;
    }

    /** @return list<string> */
    private function langs(): array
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
}
