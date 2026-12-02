<?php

namespace App\Http\View;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * Laden und Speichern fertigen HTMLs eines beliebigen Generators für
 * die Marker-Klassen des Gerüsts. libxml liest HTML 4 und gibt nicht
 * byte-gleich zurück; ohne Hinweis liest es Latin-1.
 */
final class HtmlDom
{
    /** libxml braucht den Hinweis, sonst liest es Latin-1. */
    private const ENCODING_HINT = '<?xml encoding="UTF-8">';

    public static function load(string $html): DOMDocument
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML(
                self::ENCODING_HINT . $html,
                LIBXML_HTML_NODEFDTD | LIBXML_NONET
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        foreach (iterator_to_array($doc->childNodes) as $node) {
            if ($node->nodeType === XML_PI_NODE) {
                $doc->removeChild($node);
            }
        }
        return $doc;
    }

    /** @param string $label Art des HTML für die Fehlermeldung */
    public static function save(DOMDocument $doc, string $label): string
    {
        $html = $doc->saveHTML();
        if ($html === false) {
            throw new RuntimeException("{$label} nicht serialisierbar");
        }
        return $html;
    }

    /** @return list<DOMElement> */
    public static function query(
        DOMDocument $doc,
        string $expression
    ): array {
        $found = [];
        $nodes = (new DOMXPath($doc))->query($expression);
        foreach ($nodes ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $found[] = $node;
            }
        }
        return $found;
    }
}
