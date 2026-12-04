<?php

namespace App\Http\View;

use DOMDocument;
use DOMElement;
use DOMXPath;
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
 * Fehlerseite ohne erkannte Sprache: html mit lang="mul", je Sprache
 * genau ein [data-error-lang="<lang>"], darin genau ein [data-error-title]
 * und genau ein [data-error-message]; auf der Seite genau ein
 * [data-error-detail]. Das Gerüst setzt Text (nie HTML) und lang der
 * Blöcke, entfernt Blöcke fremder Sprachen und ein leeres Detail.
 */
final class RuntimePageMarkers
{
    public const LANG_SELECT = 'data-lang-select';
    public const ERROR_TITLE = 'data-error-title';
    public const ERROR_MESSAGE = 'data-error-message';
    public const ERROR_LANG = 'data-error-lang';
    public const ERROR_DETAIL = 'data-error-detail';
    /** BCP 47 für mehrere Sprachen: lang sprachneutraler Seiten. */
    public const ALL_LANGS = 'mul';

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

    /**
     * @param list<string> $langs Sprachen, die je einen Block brauchen
     * @return list<string> fehlende, doppelte oder unbekannte Blöcke,
     *     fehlende oder doppelte Stellen, lang am html-Element nicht
     *     "mul"
     */
    public static function allLangsErrorProblems(
        string $html,
        array $langs
    ): array {
        $markers = self::langBlocks(HtmlDom::load($html), $langs);
        return array_merge($markers['problems'], $markers['unknown']);
    }

    /**
     * Blöcke in der Reihenfolge von $blocks, je mit lang, Titel und
     * Meldung als Text; Blöcke anderer Sprachen fallen weg, ein leeres
     * Detail entfernt das Detail-Element.
     *
     * @param list<array{
     *     lang: string,
     *     title: string,
     *     message: string
     * }> $blocks
     */
    public static function fillAllLangsError(
        string $html,
        array $blocks,
        string $detail
    ): string {
        $doc = HtmlDom::load($html);
        $langs = array_column($blocks, 'lang');
        $markers = self::langBlocks($doc, $langs);
        self::assertNoProblems($markers['problems']);

        foreach ($markers['strangers'] as $stranger) {
            $stranger->parentNode?->removeChild($stranger);
        }
        self::orderBlocks($doc, $markers['blocks'], $langs);
        foreach ($blocks as $block) {
            $parts = $markers['blocks'][$block['lang']];
            $parts['block']->setAttribute('lang', $block['lang']);
            $parts['title']->textContent = $block['title'];
            $parts['message']->textContent = $block['message'];
        }
        $detailNode = $markers['detail'];
        if ($detailNode !== null) {
            if ($detail === '') {
                $detailNode->parentNode?->removeChild($detailNode);
            } else {
                $detailNode->textContent = $detail;
            }
        }

        return HtmlDom::save($doc, self::LABEL);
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
     * Blöcke der Fehlerseite ohne Sprache. problems: alles außer
     * unbekannten Sprachen; die stehen in unknown, ihre Elemente in
     * strangers (beim Füllen entfernt).
     *
     * @param list<string> $langs
     * @return array{
     *     problems: list<string>,
     *     unknown: list<string>,
     *     strangers: list<DOMElement>,
     *     blocks: array<string, array{
     *         block: DOMElement,
     *         title: DOMElement,
     *         message: DOMElement
     *     }>,
     *     detail: ?DOMElement
     * }
     */
    private static function langBlocks(
        DOMDocument $doc,
        array $langs
    ): array {
        $problems = [];
        $root = $doc->documentElement;
        $mul = self::ALL_LANGS;
        if ($root !== null && $root->getAttribute('lang') !== $mul) {
            $problems[] = "html trägt nicht lang=\"{$mul}\"";
        }
        $sorted = self::blocksByLang($doc, $langs);

        $blocks = [];
        foreach ($langs as $lang) {
            $parts = self::blockParts(
                $lang,
                $sorted['byLang'][$lang] ?? [],
                $problems
            );
            if ($parts !== null) {
                $blocks[$lang] = $parts;
            }
        }
        $detail = self::single($doc, self::ERROR_DETAIL, $problems);

        return [
            'problems' => array_values(array_unique($problems)),
            'unknown' => $sorted['unknown'],
            'strangers' => $sorted['strangers'],
            'blocks' => $blocks,
            'detail' => $detail,
        ];
    }

    /**
     * Markierte Blöcke nach Sprache; Blöcke unbekannter Sprachen mit
     * Problemzeile getrennt.
     *
     * @param list<string> $langs
     * @return array{
     *     byLang: array<string, list<DOMElement>>,
     *     unknown: list<string>,
     *     strangers: list<DOMElement>
     * }
     */
    private static function blocksByLang(
        DOMDocument $doc,
        array $langs
    ): array {
        $byLang = [];
        $unknown = [];
        $strangers = [];
        foreach (self::langMarked($doc) as $element) {
            $value = $element->getAttribute(self::ERROR_LANG);
            if (in_array($value, $langs, true)) {
                $byLang[$value][] = $element;
                continue;
            }
            $unknown[] = self::ERROR_LANG
                . " nennt unbekannte Sprache {$value}";
            $strangers[] = $element;
        }
        return [
            'byLang' => $byLang,
            'unknown' => array_values(array_unique($unknown)),
            'strangers' => $strangers,
        ];
    }

    /**
     * Genau ein Block der Sprache mit Titel und Meldung, sonst null
     * und Problemzeilen.
     *
     * @param list<DOMElement> $found
     * @param list<string> $problems
     * @return ?array{
     *     block: DOMElement,
     *     title: DOMElement,
     *     message: DOMElement
     * }
     */
    private static function blockParts(
        string $lang,
        array $found,
        array &$problems
    ): ?array {
        $label = '[' . self::ERROR_LANG . "=\"{$lang}\"]";
        if (count($found) !== 1) {
            $problems[] = $label
                . ($found === [] ? ' fehlt' : ' doppelt');
            return null;
        }
        $block = $found[0];
        $title = self::inside($block, self::ERROR_TITLE);
        $message = self::inside($block, self::ERROR_MESSAGE);
        $missing = array_filter(
            [$title, $message],
            static fn ($part): bool => is_string($part)
        );
        foreach ($missing as $part) {
            $problems[] = "{$label}: {$part}";
        }
        if (!$title instanceof DOMElement) {
            return null;
        }
        if (!$message instanceof DOMElement) {
            return null;
        }
        return [
            'block' => $block,
            'title' => $title,
            'message' => $message,
        ];
    }

    /** @return list<DOMElement> alle Elemente mit data-error-lang */
    private static function langMarked(DOMDocument $doc): array
    {
        return HtmlDom::query($doc, '//*[@' . self::ERROR_LANG . ']');
    }

    /**
     * Genau ein Element mit dem Attribut unter $block, sonst die
     * Problemzeile.
     */
    private static function inside(
        DOMElement $block,
        string $attribute
    ): DOMElement|string {
        $doc = $block->ownerDocument;
        $query = ".//*[@{$attribute}]";
        $nodes = $doc === null
            ? false
            : (new DOMXPath($doc))->query($query, $block);
        $found = [];
        foreach ($nodes ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $found[] = $node;
            }
        }
        if (count($found) === 1) {
            return $found[0];
        }
        return $attribute . ($found === [] ? ' fehlt' : ' doppelt');
    }

    /**
     * Stellt die Blöcke an ihre Plätze im Dokument in der Reihenfolge
     * von $langs.
     *
     * @param array<string, array{block: DOMElement}> $blocks
     * @param list<string> $langs
     */
    private static function orderBlocks(
        DOMDocument $doc,
        array $blocks,
        array $langs
    ): void {
        $slots = [];
        foreach (self::langMarked($doc) as $element) {
            $slot = $doc->createComment('');
            $element->parentNode?->replaceChild($slot, $element);
            $slots[] = $slot;
        }
        foreach ($langs as $index => $lang) {
            $slots[$index]->parentNode?->replaceChild(
                $blocks[$lang]['block'],
                $slots[$index]
            );
        }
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
