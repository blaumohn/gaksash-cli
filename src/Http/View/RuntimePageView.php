<?php

namespace App\Http\View;

/**
 * Darstellung der Laufzeitseiten des Gerüsts: Sprachauswahl (300) und
 * Fehlerseite (500 und 429). Die Vorlage wählt in ihrer
 * Site-Definition Twig (ohne views) oder fertiges HTML (views).
 */
interface RuntimePageView
{
    /** @param array<string, string> $hrefs Sprache => href */
    public function langSelect(array $hrefs): string;

    public function error(
        string $lang,
        string $title,
        string $message
    ): string;
}
