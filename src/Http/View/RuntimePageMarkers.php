<?php

namespace App\Http\View;

use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * Markierungen der Laufzeitseiten (Sprachauswahl, Fehlerseite) im
 * fertigen HTML eines beliebigen Generators: Prüfung für Build und
 * Laufzeit, Einsetzen der Werte über die DOM-API.
 *
 * Sprachauswahl: je Sprache genau ein a[data-lang-select="<lang>"];
 * das Gerüst setzt dessen href, den Linktext schreibt der Generator.
 * Fehlerseite: genau ein [data-error-title] und genau ein
 * [data-error-message]; das Gerüst setzt deren Text.
 */
final class RuntimePageMarkers
{
    public const LANG_SELECT = 'data-lang-select';
    public const ERROR_TITLE = 'data-error-title';
    public const ERROR_MESSAGE = 'data-error-message';

    private const LABEL = 'Laufzeitseite';

    /**
     * @param list<string> $langs Sprachen, die je einen Link brauchen
     * @return list<string> fehlende, doppelte oder unbekannte Links
     */
    public static function langSelectProblems(
        string $html,
        array $langs
    ): array {
        $doc = HtmlDom::load($html);
        return self::langLinks($doc, $langs)['problems'];
    }

    /** @return list<string> fehlende oder doppelte Stellen */
    public static function errorProblems(string $html): array
    {
        return self::errorMarkers(HtmlDom::load($html))['problems'];
    }

    /** @param array<string, string> $hrefs Sprache => href */
    public static function fillLangSelect(
        string $html,
        array $hrefs
    ): string {
        $doc = HtmlDom::load($html);
        $markers = self::langLinks($doc, array_keys($hrefs));
        self::assertNoProblems($markers['problems']);

        foreach ($markers['links'] as $lang => $link) {
            $link->setAttribute('href', $hrefs[$lang]);
        }

        return HtmlDom::save($doc, self::LABEL);
    }

    public static function fillError(
        string $html,
        string $title,
        string $message
    ): string {
        $doc = HtmlDom::load($html);
        $markers = self::errorMarkers($doc);
        self::assertNoProblems($markers['problems']);

        $titleNode = $markers['title'];
        $messageNode = $markers['message'];
        if ($titleNode !== null && $messageNode !== null) {
            $titleNode->textContent = $title;
            $messageNode->textContent = $message;
        }

        return HtmlDom::save($doc, self::LABEL);
    }

    /**
     * @param list<string> $langs
     * @return array{
     *     problems: list<string>,
     *     links: array<string, DOMElement>
     * }
     */
    private static function langLinks(
        DOMDocument $doc,
        array $langs
    ): array {
        $problems = [];
        $byLang = [];
        $marked = HtmlDom::query(
            $doc,
            '//*[@' . self::LANG_SELECT . ']'
        );
        foreach ($marked as $element) {
            $value = $element->getAttribute(self::LANG_SELECT);
            if ($element->tagName !== 'a') {
                $problems[] = self::LANG_SELECT . "=\"{$value}\" "
                    . "an {$element->tagName} statt a";
                continue;
            }
            if (!in_array($value, $langs, true)) {
                $problems[] = self::LANG_SELECT
                    . " nennt unbekannte Sprache {$value}";
                continue;
            }
            $byLang[$value][] = $element;
        }

        $links = [];
        foreach ($langs as $lang) {
            $found = $byLang[$lang] ?? [];
            if (count($found) === 1) {
                $links[$lang] = $found[0];
                continue;
            }
            $problems[] = 'a[' . self::LANG_SELECT . "=\"{$lang}\"] "
                . ($found === [] ? 'fehlt' : 'doppelt');
        }

        return [
            'problems' => array_values(array_unique($problems)),
            'links' => $links,
        ];
    }

    /**
     * @return array{
     *     problems: list<string>,
     *     title: ?DOMElement,
     *     message: ?DOMElement
     * }
     */
    private static function errorMarkers(DOMDocument $doc): array
    {
        $problems = [];
        $title = self::single($doc, self::ERROR_TITLE, $problems);
        $message = self::single($doc, self::ERROR_MESSAGE, $problems);
        return [
            'problems' => $problems,
            'title' => $title,
            'message' => $message,
        ];
    }

    /**
     * Genau ein Element mit dem Attribut, sonst eine Zeile
     * „<attribut> fehlt“ bzw. „<attribut> doppelt“.
     *
     * @param list<string> $problems
     */
    private static function single(
        DOMDocument $doc,
        string $attribute,
        array &$problems
    ): ?DOMElement {
        $found = HtmlDom::query($doc, "//*[@{$attribute}]");
        if (count($found) === 1) {
            return $found[0];
        }
        $problems[] = $attribute
            . ($found === [] ? ' fehlt' : ' doppelt');
        return null;
    }

    /** @param list<string> $problems */
    private static function assertNoProblems(array $problems): void
    {
        if ($problems !== []) {
            throw new RuntimeException(
                self::LABEL . ' unvollständig markiert: '
                    . implode('; ', $problems)
            );
        }
    }
}
