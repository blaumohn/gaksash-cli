<?php

namespace App\Http\Contact;

/**
 * Darstellung von Kontaktformular und Bestätigung; die Vorlage wählt
 * in ihrer Site-Definition Twig oder fertiges HTML.
 */
interface ContactView
{
    /**
     * @param array<string, string> $values Werte nach Feldnamen
     * @param ?string $error Meldung oder null ohne Fehler
     */
    public function form(
        string $lang,
        array $values,
        string $captchaId,
        string $captchaUrl,
        ?string $error
    ): string;

    /** @param array<string, string> $values gesendete Werte */
    public function sent(string $lang, array $values): string;
}
