<?php

namespace App\Http\Contact;

use App\Http\SiteHtmlCache;
use RuntimeException;

/**
 * HTML-Modus: fertiges Formular- und Bestätigungs-HTML aus
 * var/cache/html, zur Laufzeit über die Markierungen gefüllt. Das
 * Artefakt wird erst beim Aufruf gelesen.
 */
final class HtmlContactView implements ContactView
{
    /**
     * @param string $formArtifact Artefaktpfad mit {lang}
     * @param string $sentArtifact Artefaktpfad mit {lang}
     * @param string $action Modulpfad mit Basispfad-Präfix
     */
    public function __construct(
        private readonly SiteHtmlCache $htmlCache,
        private readonly ContactHtmlMarkers $markers,
        private readonly string $formArtifact,
        private readonly string $sentArtifact,
        private readonly string $action
    ) {
    }

    public function form(
        string $lang,
        array $values,
        string $captchaId,
        string $captchaUrl,
        ?string $error
    ): string {
        return $this->markers->fillForm(
            $this->read($this->formArtifact, $lang),
            $values,
            $this->action,
            $captchaId,
            $captchaUrl,
            $error
        );
    }

    public function sent(string $lang, array $values): string
    {
        return $this->markers->fillSent(
            $this->read($this->sentArtifact, $lang),
            $values
        );
    }

    private function read(string $artifact, string $lang): string
    {
        $path = strtr($artifact, ['{lang}' => $lang]);
        $html = $this->htmlCache->getPageHtml($path);
        if ($html === null) {
            throw new RuntimeException("Kontakt-HTML fehlt: {$path}");
        }
        return $html;
    }
}
