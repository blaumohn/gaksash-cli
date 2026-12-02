<?php

namespace App\Http\Contact;

use App\Http\SchemaValidator;
use RuntimeException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Formularschema der Vorlage: Felder des Kontaktformulars mit Art und
 * Pflicht. Die CAPTCHA-Felder gehören dem Gerüst.
 */
final class ContactForm
{
    /** Felder des Gerüsts; kein Schemafeld trägt ihren Namen. */
    public const CAPTCHA_FIELDS = ['captcha_id', 'captcha_answer'];

    /**
     * @param list<array{
     *     name: string, type: string, required: bool
     * }> $fields
     */
    private function __construct(private readonly array $fields)
    {
    }

    /**
     * @param string $templateRoot aufgelöste Vorlagenwurzel
     * @param string $packageRoot Paketwurzel (Schema des Gerüsts)
     */
    public static function load(
        string $templateRoot,
        string $packageRoot
    ): self {
        $path = Path::join($templateRoot, 'build', 'contact-form.yaml');
        $schemaPath = Path::join(
            $packageRoot,
            'src/resources/schemas/contact-form.schema.json'
        );
        if (!is_file($path)) {
            throw new RuntimeException("Formularschema fehlt: {$path}");
        }

        try {
            $data = Yaml::parseFile($path, Yaml::PARSE_OBJECT_FOR_MAP);
        } catch (ParseException $e) {
            throw new RuntimeException(
                "Formularschema: YAML-Fehler ({$path}): "
                    . $e->getMessage(),
                0,
                $e
            );
        }

        $errors = (new SchemaValidator($schemaPath))->validate($data);
        if ($errors !== []) {
            throw new RuntimeException(
                "Formularschema ungültig ({$path}): "
                    . implode('; ', $errors)
            );
        }

        return new self(self::readFields($data->fields, $path));
    }

    /**
     * @param list<object{
     *     name: string, type: string, required?: bool
     * }> $entries geprüfte Feldeinträge
     * @return list<array{name: string, type: string, required: bool}>
     */
    private static function readFields(
        array $entries,
        string $path
    ): array {
        $fields = [];
        foreach ($entries as $index => $entry) {
            $name = $entry->name;
            $reason = null;
            if (in_array($name, self::CAPTCHA_FIELDS, true)) {
                $reason = 'CAPTCHA-Feld des Gerüsts';
            } elseif (isset($fields[$name])) {
                $reason = 'doppeltes Feld';
            }
            if ($reason !== null) {
                throw new RuntimeException(
                    "Formularschema: Feld {$name} in fields[{$index}]: "
                        . "{$reason} ({$path})"
                );
            }
            $fields[$name] = [
                'name' => $name,
                'type' => $entry->type,
                'required' => $entry->required ?? false,
            ];
        }
        return array_values($fields);
    }

    /**
     * @return list<array{name: string, type: string, required: bool}>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * Werte der Schemafelder aus dem POST, getrimmt; andere Schlüssel
     * fallen weg.
     *
     * @param array<mixed> $post
     * @return array<string, string>
     */
    public function extract(array $post): array
    {
        $values = [];
        foreach ($this->fields as $field) {
            $raw = $post[$field['name']] ?? '';
            $values[$field['name']] = is_scalar($raw)
                ? trim((string) $raw)
                : '';
        }
        return $values;
    }

    /** @param array<string, string> $values */
    public function isValid(array $values): bool
    {
        foreach ($this->fields as $field) {
            $value = $values[$field['name']] ?? '';
            if (!self::isFieldValid($field, $value)) {
                return false;
            }
        }
        return true;
    }

    /** @param array{name: string, type: string, required: bool} $field */
    private static function isFieldValid(
        array $field,
        string $value
    ): bool {
        if ($value === '') {
            return !$field['required'];
        }
        return $field['type'] !== 'email'
            || filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array<string, string> */
    public function emptyValues(): array
    {
        return array_fill_keys(array_column($this->fields, 'name'), '');
    }
}
