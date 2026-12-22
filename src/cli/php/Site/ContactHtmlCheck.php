<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use Gaksash\Runtime\Contact\ContactHtmlMarkers;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

/**
 * Build-Prüfung des Kontakt-Moduls im HTML-Modus: Nach den Buildern
 * muss je Sprache aus CONTENT_LANGS das erklärte Formular- und
 * Bestätigungs-HTML unter var/cache/html liegen und vollständig
 * markiert sein. Dieselben Markierungen prüft die Laufzeit.
 */
final class ContactHtmlCheck
{
    /**
     * @param string $formArtifact Artefaktpfad mit {lang}
     * @param string $sentArtifact Artefaktpfad mit {lang}
     */
    public function __construct(
        private readonly ContactHtmlMarkers $markers,
        private readonly string $formArtifact,
        private readonly string $sentArtifact,
        private readonly ConfigValues $config,
        private readonly string $rootPath
    ) {
    }

    public function check(OutputInterface $output): void
    {
        $problems = [];
        foreach ($this->langs() as $lang) {
            $form = strtr($this->formArtifact, ['{lang}' => $lang]);
            $sent = strtr($this->sentArtifact, ['{lang}' => $lang]);
            $formHtml = $this->read($form);
            $formLines = $this->markers->formProblems($formHtml);
            foreach ($formLines as $line) {
                $problems[] = "Kontakt-HTML {$form}: {$line}";
            }
            $sentHtml = $this->read($sent);
            $sentLines = $this->markers->sentProblems($sentHtml);
            foreach ($sentLines as $line) {
                $problems[] = "Kontakt-HTML {$sent}: {$line}";
            }
        }
        if ($problems !== []) {
            throw new \RuntimeException(implode('; ', $problems));
        }
        $output->writeln('Kontakt-HTML: OK');
    }

    private function read(string $relative): string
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
            throw new \RuntimeException("Kontakt-HTML fehlt: {$path}");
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
