<?php

namespace App\Http\View;

use App\Http\SiteHtmlCache;
use RuntimeException;

/**
 * HTML-Modus: Sprachauswahl und Fehlerseiten aus den in views der
 * Site-Definition erklärten Artefakten unter var/cache/html, zur
 * Laufzeit über die Markierungen gefüllt. Das Artefakt wird erst beim
 * Aufruf gelesen; Kopf- und Fußfragmente gibt es hier nicht.
 */
final class HtmlRuntimePageView implements RuntimePageView
{
    /**
     * @param string $langSelectArtifact Artefaktpfad ohne Platzhalter
     * @param string $errorArtifact Artefaktpfad mit {lang}
     * @param ?string $allLangsErrorArtifact Artefaktpfad ohne
     *     Platzhalter der Fehlerseite ohne Sprache; null ohne
     */
    public function __construct(
        private readonly SiteHtmlCache $htmlCache,
        private readonly string $langSelectArtifact,
        private readonly string $errorArtifact,
        private readonly ?string $allLangsErrorArtifact = null
    ) {
    }

    public function langSelect(array $hrefs): string
    {
        return RuntimePageMarkers::fillLangSelect(
            $this->read($this->langSelectArtifact),
            $hrefs
        );
    }

    public function error(
        string $lang,
        string $title,
        string $message
    ): string {
        $path = strtr($this->errorArtifact, ['{lang}' => $lang]);
        return RuntimePageMarkers::fillError(
            $this->read($path),
            $title,
            $message
        );
    }

    /** @throws RuntimeException ohne error_all_langs in views */
    public function allLangsError(array $blocks, string $detail): string
    {
        if ($this->allLangsErrorArtifact === null) {
            throw new RuntimeException(
                'Fehlerseite ohne Sprache im HTML-Modus nicht erklärt'
            );
        }
        return RuntimePageMarkers::fillAllLangsError(
            $this->read($this->allLangsErrorArtifact),
            $blocks,
            $detail
        );
    }

    private function read(string $path): string
    {
        $html = $this->htmlCache->getPageHtml($path);
        if ($html === null) {
            throw new RuntimeException("Laufzeitseite fehlt: {$path}");
        }
        return $html;
    }
}
