<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use Gaksash\Runtime\View\RuntimePageMarkers;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Build-Prüfung der Laufzeitseiten aus views der Site-Definition: Nach
 * den Buildern muss die Sprachauswahl und je Sprache aus CONTENT_LANGS
 * die Fehlerseite, mit error_all_langs auch die Fehlerseite ohne
 * Sprache, unter var/cache/html liegen und vollständig markiert
 * sein. Dieselben Markierungen prüft die Laufzeit.
 */
final class RuntimeViewsCheck
{
    /**
     * @param string $langSelectArtifact Artefaktpfad ohne Platzhalter
     * @param string $errorArtifact Artefaktpfad mit {lang}
     * @param ?string $allLangsErrorArtifact Fehlerseite ohne Sprache,
     *     ohne Platzhalter; null ohne error_all_langs
     */
    public function __construct(
        private readonly string $langSelectArtifact,
        private readonly string $errorArtifact,
        private readonly ConfigValues $config,
        private readonly string $rootPath,
        private readonly ?string $allLangsErrorArtifact = null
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
        $this->checkAllLangsError($langs, $problems);
        if ($problems !== []) {
            throw new \RuntimeException(implode('; ', $problems));
        }
        $output->writeln('Laufzeitseiten: OK');
    }

    /**
     * Fehlerseite ohne Sprache, nur wenn error_all_langs erklärt ist.
     *
     * @param list<string> $langs
     * @param list<string> $problems
     */
    private function checkAllLangsError(
        array $langs,
        array &$problems
    ): void {
        $all = $this->allLangsErrorArtifact;
        if ($all === null) {
            return;
        }
        $html = $this->read($all, $problems);
        $lines = $html === null
            ? []
            : RuntimePageMarkers::allLangsErrorProblems(
                $html,
                $langs
            );
        foreach ($lines as $line) {
            $problems[] = "Laufzeitseite {$all}: {$line}";
        }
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
