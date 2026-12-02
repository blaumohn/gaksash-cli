<?php

namespace App\Http\Contact;

use App\Http\Mail\MailMessage;
use App\Http\SchemaValidator;
use RuntimeException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Meldungen des Kontakt-Moduls je Sprache und Texte der Mail an den
 * Betreiber, aus den Blöcken messages und mail der Vorlage.
 */
final class ContactMessages
{
    /**
     * @param array<string, array<string, string>> $messages
     * @param array{
     *     subject: string, labels: array<string, string>
     * } $mail
     */
    private function __construct(
        private readonly ContactForm $form,
        private readonly array $messages,
        private readonly array $mail
    ) {
    }

    /**
     * @param string $templateRoot aufgelöste Vorlagenwurzel
     * @param string $packageRoot Paketwurzel (Schema des Gerüsts)
     * @param list<string> $languages Sprachen der Site
     */
    public static function load(
        string $templateRoot,
        string $packageRoot,
        ContactForm $form,
        array $languages
    ): self {
        $path = Path::join($templateRoot, 'contact', 'contact.yaml');
        $data = self::parse($path, $packageRoot);
        $messages = $data['messages'];
        $mail = $data['mail'];

        foreach ($messages as $key => $texts) {
            self::assertLanguages($key, $texts, $languages, $path);
        }
        foreach ($form->fields() as $field) {
            if (!isset($mail['labels'][$field['name']])) {
                throw new RuntimeException(
                    "Kontakt-Meldungen: mail.labels.{$field['name']} "
                        . "fehlt für Feld {$field['name']} ({$path})"
                );
            }
        }
        $names = array_column($form->fields(), 'name');
        foreach (self::placeholders($mail['subject']) as $placeholder) {
            if (!in_array($placeholder, $names, true)) {
                throw new RuntimeException(
                    "Kontakt-Meldungen: Platzhalter {{$placeholder}} "
                        . "in mail.subject ist kein Feld des "
                        . "Formularschemas ({$path})"
                );
            }
        }

        return new self($form, $messages, $mail);
    }

    /** @return array<string, mixed> geprüfte Daten als Array */
    private static function parse(
        string $path,
        string $packageRoot
    ): array {
        $schemaPath = Path::join(
            $packageRoot,
            'src/resources/schemas/contact-messages.schema.json'
        );
        if (!is_file($path)) {
            throw new RuntimeException(
                "Kontakt-Meldungen fehlen: {$path}"
            );
        }

        try {
            $data = Yaml::parseFile($path, Yaml::PARSE_OBJECT_FOR_MAP);
        } catch (ParseException $e) {
            throw new RuntimeException(
                "Kontakt-Meldungen: YAML-Fehler ({$path}): "
                    . $e->getMessage(),
                0,
                $e
            );
        }

        $errors = (new SchemaValidator($schemaPath))->validate($data);
        if ($errors !== []) {
            throw new RuntimeException(
                "Kontakt-Meldungen ungültig ({$path}): "
                    . implode('; ', $errors)
            );
        }

        return json_decode(
            (string) json_encode($data, JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * @param array<string, string> $texts
     * @param list<string> $languages
     */
    private static function assertLanguages(
        string $key,
        array $texts,
        array $languages,
        string $path
    ): void {
        foreach ($languages as $lang) {
            if (!isset($texts[$lang])) {
                throw new RuntimeException(
                    "Kontakt-Meldungen: messages.{$key} fehlt für "
                        . "Sprache {$lang} ({$path})"
                );
            }
        }
    }

    /** @return list<string> Namen in {name} */
    private static function placeholders(string $subject): array
    {
        preg_match_all('/\{([^{}]*)\}/', $subject, $matches);
        return array_values(array_unique($matches[1]));
    }

    public function text(string $key, string $lang): string
    {
        if (!isset($this->messages[$key][$lang])) {
            throw new RuntimeException(
                "Kontakt-Meldungen: messages.{$key} fehlt für "
                    . "Sprache {$lang}"
            );
        }
        return $this->messages[$key][$lang];
    }

    /** @param array<string, string> $values Werte nach Feldnamen */
    public function mailMessage(array $values): MailMessage
    {
        $replace = [];
        $parts = [];
        foreach ($this->form->fields() as $index => $field) {
            $name = $field['name'];
            $value = $values[$name] ?? '';
            $label = $this->mail['labels'][$name];
            $replace['{' . $name . '}'] = $value;
            if ($field['type'] !== 'textarea') {
                $parts[] = "{$label}: {$value}";
                continue;
            }
            $prefix = $index > 0 ? "\n" : '';
            $parts[] = "{$prefix}{$label}:\n{$value}";
        }

        return new MailMessage(
            module: 'Contact',
            title: strtr($this->mail['subject'], $replace),
            body: implode("\n", $parts),
        );
    }
}
