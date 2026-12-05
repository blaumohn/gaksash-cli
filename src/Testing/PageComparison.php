<?php

declare(strict_types=1);

namespace App\Testing;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;
use DOMXPath;
use InvalidArgumentException;
use LogicException;

/**
 * Vergleicht zwei gebaute Fassungen derselben Seite nach
 * Sprachattribut, Titel, Überschriften, Linkzielen und sichtbarem
 * Text. Abweichungen kommen als lesbare deutsche Zeilen zurück.
 */
final class PageComparison
{
    private const ENCODING_PREFIX = '<?xml encoding="UTF-8">';
    private const HIDDEN_TAGS = [
        'script',
        'style',
        'template',
        'noscript',
    ];
    private const HEADINGS = '//h1|//h2|//h3|//h4|//h5|//h6';
    private const SNIPPET_LENGTH = 40;
    private const SNIPPET_LEAD = 10;

    /**
     * @return list<string> leer, wenn beide Fassungen übereinstimmen
     */
    public static function differences(
        string $expectedHtml,
        string $actualHtml
    ): array {
        $expected = self::load($expectedHtml, 'Erwartete');
        $actual = self::load($actualHtml, 'Gefundene');

        return array_merge(
            self::compareValue(
                'Sprachattribut',
                self::lang($expected),
                self::lang($actual)
            ),
            self::compareValue(
                'Titel',
                self::title($expected),
                self::title($actual)
            ),
            self::compareList(
                'Überschrift',
                self::headings($expected),
                self::headings($actual)
            ),
            self::compareList(
                'Link',
                self::links($expected),
                self::links($actual)
            ),
            self::compareText(
                self::visibleText($expected),
                self::visibleText($actual)
            )
        );
    }

    private static function load(string $html, string $which): DOMXPath
    {
        if (trim($html) === '') {
            throw new InvalidArgumentException(
                $which . ' Fassung ist leer.'
            );
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $document->loadHTML(
                self::ENCODING_PREFIX . $html,
                LIBXML_NONET
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }

    private static function lang(DOMXPath $xpath): string
    {
        $root = $xpath->document->documentElement;
        return $root === null ? '' : $root->getAttribute('lang');
    }

    private static function title(DOMXPath $xpath): string
    {
        return self::normalize(
            (string) $xpath->evaluate('string((//title)[1])')
        );
    }

    /**
     * @return list<string>
     */
    private static function headings(DOMXPath $xpath): array
    {
        $headings = [];
        foreach (self::query($xpath, self::HEADINGS) as $node) {
            $headings[] = rtrim(
                strtolower($node->nodeName) . ' '
                . self::normalize($node->textContent)
            );
        }
        return $headings;
    }

    /**
     * @return list<string>
     */
    private static function links(DOMXPath $xpath): array
    {
        $links = [];
        foreach (self::query($xpath, '//a[@href]') as $node) {
            if ($node instanceof DOMElement) {
                $links[] = $node->getAttribute('href');
            }
        }
        return $links;
    }

    private static function visibleText(DOMXPath $xpath): string
    {
        $body = self::query($xpath, '//body')->item(0);
        $clone = $body?->cloneNode(true);
        if (!$clone instanceof DOMElement) {
            return '';
        }

        $hidden = [];
        foreach (self::HIDDEN_TAGS as $tag) {
            $hidden = array_merge(
                $hidden,
                iterator_to_array($clone->getElementsByTagName($tag))
            );
        }
        foreach ($hidden as $node) {
            $node->parentNode?->removeChild($node);
        }

        return self::normalize($clone->textContent);
    }

    /**
     * @return DOMNodeList<DOMNode>
     */
    private static function query(
        DOMXPath $xpath,
        string $expression
    ): DOMNodeList {
        $nodes = $xpath->query($expression);
        if ($nodes === false) {
            throw new LogicException(
                'Ungültiger XPath-Ausdruck: ' . $expression
            );
        }
        return $nodes;
    }

    private static function normalize(string $text): string
    {
        $collapsed = preg_replace('/[ \t\n\r\f\v]+/', ' ', $text);
        return trim((string) $collapsed, ' ');
    }

    /**
     * @return list<string>
     */
    private static function compareValue(
        string $label,
        string $expected,
        string $actual
    ): array {
        if ($expected === $actual) {
            return [];
        }
        return [self::describe($label, $expected, $actual)];
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     * @return list<string>
     */
    private static function compareList(
        string $label,
        array $expected,
        array $actual
    ): array {
        $lines = [];
        $count = max(count($expected), count($actual));
        for ($index = 0; $index < $count; $index++) {
            $lines[] = self::compareEntry(
                $label . ' ' . ($index + 1),
                $expected[$index] ?? null,
                $actual[$index] ?? null
            );
        }
        return array_values(array_filter(
            $lines,
            static fn (?string $line): bool => $line !== null
        ));
    }

    private static function compareEntry(
        string $label,
        ?string $expected,
        ?string $actual
    ): ?string {
        if ($expected === $actual) {
            return null;
        }
        if ($actual === null) {
            return sprintf(
                '%s: fehlt, erwartet „%s“',
                $label,
                $expected
            );
        }
        if ($expected === null) {
            return sprintf(
                '%s: überzählig, gefunden „%s“',
                $label,
                $actual
            );
        }
        return self::describe($label, $expected, $actual);
    }

    /**
     * @return list<string>
     */
    private static function compareText(
        string $expected,
        string $actual
    ): array {
        if ($expected === $actual) {
            return [];
        }

        $expectedChars = mb_str_split($expected, 1, 'UTF-8');
        $actualChars = mb_str_split($actual, 1, 'UTF-8');
        $position = self::firstDifference($expectedChars, $actualChars);

        return [self::describe(
            'Sichtbarer Text ab Zeichen ' . ($position + 1),
            self::snippet($expectedChars, $position),
            self::snippet($actualChars, $position)
        )];
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     */
    private static function firstDifference(
        array $expected,
        array $actual
    ): int {
        $limit = min(count($expected), count($actual));
        $index = 0;
        while (
            $index < $limit
            && $expected[$index] === $actual[$index]
        ) {
            $index++;
        }
        return $index;
    }

    /**
     * @param list<string> $chars
     */
    private static function snippet(array $chars, int $position): string
    {
        $start = max(0, $position - self::SNIPPET_LEAD);
        $end = min(count($chars), $start + self::SNIPPET_LENGTH);
        $text = implode('', array_slice($chars, $start, $end - $start));

        return ($start > 0 ? '…' : '')
            . $text
            . ($end < count($chars) ? '…' : '');
    }

    private static function describe(
        string $label,
        string $expected,
        string $actual
    ): string {
        return sprintf(
            '%s: erwartet „%s“, gefunden „%s“',
            $label,
            $expected,
            $actual
        );
    }
}
