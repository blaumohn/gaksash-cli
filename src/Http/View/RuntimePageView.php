<?php

namespace App\Http\View;

/**
 * Darstellung der Laufzeitseiten des Gerüsts: Sprachauswahl (300),
 * Fehlerseite (500 und 429) und Fehlerseite ohne erkannte Sprache
 * (404 und 500, alle Sprachen aus CONTENT_LANGS). Die Vorlage wählt
 * in ihrer Site-Definition Twig (ohne views) oder fertiges HTML
 * (views).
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

    /**
     * Fehlerseite ohne erkannte Sprache: je Block Titel und Meldung
     * einer Sprache, das html-Element mit lang="mul".
     *
     * @param non-empty-list<array{
     *     lang: string,
     *     title: string,
     *     message: string
     * }> $blocks in der Reihenfolge von CONTENT_LANGS
     * @param string $detail Text der Ausnahme oder leer
     */
    public function allLangsError(
        array $blocks,
        string $detail
    ): string;
}
