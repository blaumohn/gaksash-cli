<?php

namespace App\Http\View;

use App\Http\SiteHtmlCache;
use RuntimeException;

/**
 * HTML-Modus: Sprachauswahl und Fehlerseite aus den in views der
 * Site-Definition erklärten Artefakten unter var/cache/html, zur
 * Laufzeit über die Markierungen gefüllt. Das Artefakt wird erst beim
 * Aufruf gelesen; Kopf- und Fußfragmente gibt es hier nicht.
 */
final class HtmlRuntimePageView implements RuntimePageView
{
    /**
     * @param string $langSelectArtifact Artefaktpfad ohne Platzhalter
     * @param string $errorArtifact Artefaktpfad mit {lang}
     */
    public function __construct(
        private readonly SiteHtmlCache $htmlCache,
        private readonly string $langSelectArtifact,
        private readonly string $errorArtifact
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

    /** @throws RuntimeException im HTML-Modus noch nicht erklärt */
    public function allLangsError(array $blocks, string $detail): string
    {
        throw new RuntimeException(
            'Fehlerseite ohne Sprache im HTML-Modus nicht erklärt'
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
