<?php

namespace App\Http\Contact;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * Markierungen im fertigen Kontakt-HTML eines beliebigen
 * Generators: Prüfung für Build und Laufzeit, Einsetzen der Werte
 * über die DOM-API.
 *
 * Formular: genau ein form[data-contact-form]; darin je Schemafeld
 * ein Eingabeelement über name (input bei text und email, textarea
 * bei textarea) sowie input[name=captcha_id] und
 * input[name=captcha_answer].
 * Im Dokument genau ein img[data-contact-captcha] und genau ein
 * [data-contact-error]. Bestätigung: beliebig viele
 * [data-contact-sent="<feld>"].
 *
 * fillForm setzt am Formular data-contact-fields auf die
 * Schemafeldnamen (Leerzeichen-getrennt) für das Skript des Gerüsts,
 * das Eingaben beim Neuladen bewahrt; es ist keine Pflichtmarkierung.
 */
final class ContactHtmlMarkers
{
    public const FORM = 'data-contact-form';
    public const CAPTCHA = 'data-contact-captcha';
    public const ERROR = 'data-contact-error';
    public const SENT = 'data-contact-sent';
    public const FIELDS = 'data-contact-fields';

    /** libxml braucht den Hinweis, sonst liest es Latin-1. */
    private const ENCODING_HINT = '<?xml encoding="UTF-8">';

    public function __construct(private readonly ContactForm $form)
    {
    }

    /** @return list<string> fehlende oder doppelte Markierungen */
    public function formProblems(string $html): array
    {
        return $this->formMarkers(self::load($html))['problems'];
    }

    /** @return list<string> Stellen mit unbekanntem Feldnamen */
    public function sentProblems(string $html): array
    {
        return $this->sentMarkers(self::load($html))['problems'];
    }

    /**
     * @param array<string, string> $values Werte nach Feldnamen
     */
    public function fillForm(
        string $html,
        array $values,
        string $action,
        string $captchaId,
        string $captchaUrl,
        ?string $error
    ): string {
        $doc = self::load($html);
        $markers = $this->formMarkers($doc);
        self::assertNoProblems($markers['problems']);

        $markers['form']?->setAttribute('action', $action);
        $markers['form']?->setAttribute(
            self::FIELDS,
            implode(' ', array_column($this->form->fields(), 'name'))
        );
        self::fillFields($markers['fields'], $values);
        $markers['captcha_id']?->setAttribute('value', $captchaId);
        $markers['captcha_answer']?->setAttribute('value', '');
        $markers['captcha']?->setAttribute('src', $captchaUrl);
        if ($markers['error'] !== null) {
            self::fillError($markers['error'], $error);
        }

        return self::save($doc);
    }

    /** @param array<string, string> $values Werte nach Feldnamen */
    public function fillSent(string $html, array $values): string
    {
        $doc = self::load($html);
        $markers = $this->sentMarkers($doc);
        self::assertNoProblems($markers['problems']);

        foreach ($markers['elements'] as $element) {
            $name = $element->getAttribute(self::SENT);
            $element->textContent = $values[$name] ?? '';
        }

        return self::save($doc);
    }

    /**
     * @return array{
     *     problems: list<string>,
     *     form: ?DOMElement,
     *     fields: array<string, DOMElement>,
     *     captcha_id: ?DOMElement,
     *     captcha_answer: ?DOMElement,
     *     captcha: ?DOMElement,
     *     error: ?DOMElement
     * }
     */
    private function formMarkers(DOMDocument $doc): array
    {
        $xpath = new DOMXPath($doc);
        $problems = [];

        $form = self::single(
            self::query($xpath, '//form[@' . self::FORM . ']'),
            self::FORM,
            $problems
        );

        $fields = [];
        $captchaId = null;
        $captchaAnswer = null;
        if ($form !== null) {
            $fields = $this->fieldMarkers($form, $problems);
            [$idName, $answerName] = ContactForm::CAPTCHA_FIELDS;
            $captchaId = self::single(
                self::named($form, 'input', $idName),
                $idName,
                $problems
            );
            $captchaAnswer = self::single(
                self::named($form, 'input', $answerName),
                $answerName,
                $problems
            );
        }

        $captcha = self::single(
            self::query($xpath, '//img[@' . self::CAPTCHA . ']'),
            self::CAPTCHA,
            $problems
        );
        $error = self::single(
            self::query($xpath, '//*[@' . self::ERROR . ']'),
            self::ERROR,
            $problems
        );

        return [
            'problems' => $problems,
            'form' => $form,
            'fields' => $fields,
            'captcha_id' => $captchaId,
            'captcha_answer' => $captchaAnswer,
            'captcha' => $captcha,
            'error' => $error,
        ];
    }

    /**
     * Je Schemafeld genau ein Eingabeelement im Formular.
     *
     * @param list<string> $problems
     * @return array<string, DOMElement>
     */
    private function fieldMarkers(
        DOMElement $form,
        array &$problems
    ): array {
        $fields = [];
        foreach ($this->form->fields() as $field) {
            $name = $field['name'];
            $tag = $field['type'] === 'textarea' ? 'textarea' : 'input';
            $element = self::single(
                self::named($form, $tag, $name),
                "Feld {$name} ({$tag})",
                $problems
            );
            if ($element !== null) {
                $fields[$name] = $element;
            }
        }
        return $fields;
    }

    /**
     * @param array<string, DOMElement> $fields
     * @param array<string, string> $values
     */
    private static function fillFields(
        array $fields,
        array $values
    ): void {
        foreach ($fields as $name => $element) {
            $value = $values[$name] ?? '';
            if ($element->tagName === 'textarea') {
                $element->textContent = $value;
                continue;
            }
            $element->setAttribute('value', $value);
        }
    }

    /** Ohne Meldung bleibt die Stelle leer und versteckt. */
    private static function fillError(
        DOMElement $element,
        ?string $error
    ): void {
        $element->textContent = $error ?? '';
        if ($error === null) {
            $element->setAttribute('hidden', 'hidden');
            return;
        }
        $element->removeAttribute('hidden');
    }

    /**
     * @return array{problems: list<string>, elements: list<DOMElement>}
     */
    private function sentMarkers(DOMDocument $doc): array
    {
        $known = array_column($this->form->fields(), 'name');
        $elements = self::query(
            new DOMXPath($doc),
            '//*[@' . self::SENT . ']'
        );
        $problems = [];
        foreach ($elements as $element) {
            $name = $element->getAttribute(self::SENT);
            if (!in_array($name, $known, true)) {
                $problems[] = self::SENT
                    . " nennt unbekanntes Feld {$name}";
            }
        }
        return [
            'problems' => array_values(array_unique($problems)),
            'elements' => $elements,
        ];
    }

    /**
     * Genau ein Treffer, sonst eine Zeile „<label> fehlt“ bzw.
     * „<label> doppelt“.
     *
     * @param list<DOMElement> $elements
     * @param list<string> $problems
     */
    private static function single(
        array $elements,
        string $label,
        array &$problems
    ): ?DOMElement {
        if (count($elements) === 1) {
            return $elements[0];
        }
        $problems[] = $label
            . ($elements === [] ? ' fehlt' : ' doppelt');
        return null;
    }

    /** @return list<DOMElement> */
    private static function named(
        DOMElement $scope,
        string $tag,
        string $name
    ): array {
        $found = [];
        foreach ($scope->getElementsByTagName($tag) as $element) {
            if ($element->getAttribute('name') === $name) {
                $found[] = $element;
            }
        }
        return $found;
    }

    /** @return list<DOMElement> */
    private static function query(
        DOMXPath $xpath,
        string $expression
    ): array {
        $found = [];
        foreach ($xpath->query($expression) ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $found[] = $node;
            }
        }
        return $found;
    }

    /** @param list<string> $problems */
    private static function assertNoProblems(array $problems): void
    {
        if ($problems !== []) {
            throw new RuntimeException(
                'Kontakt-HTML unvollständig markiert: '
                    . implode('; ', $problems)
            );
        }
    }

    private static function load(string $html): DOMDocument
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

    private static function save(DOMDocument $doc): string
    {
        $html = $doc->saveHTML();
        if ($html === false) {
            throw new RuntimeException(
                'Kontakt-HTML nicht serialisierbar'
            );
        }
        return $html;
    }
}
