<?php

namespace App\Http\Lang;

use RuntimeException;

/**
 * Texte der Serverfehlerseite (500) je Sprache. Eine Sprache ohne
 * Eintrag hat keinen Ersatz: AppBuilder::build bricht den Start ab.
 */
final class ErrorTexts
{
    /** @var array<string, array<string, string>> Sprache => Texte */
    public const TABLE = [
        'de' => [
            'title' => 'Serverfehler',
            'generic' => 'Ein unerwarteter Fehler ist aufgetreten.',
            'storage' => 'Datei konnte nicht gespeichert werden. '
                . 'Bitte Dateirechte prüfen.',
        ],
        'en' => [
            'title' => 'Server error',
            'generic' => 'An unexpected error has occurred.',
            'storage' => 'The file could not be saved. '
                . 'Please check the file permissions.',
        ],
        'es' => [
            'title' => 'Error del servidor',
            'generic' => 'Se ha producido un error inesperado.',
            'storage' => 'No se pudo guardar el archivo. '
                . 'Compruebe los permisos del archivo.',
        ],
        'pt' => [
            'title' => 'Erro do servidor',
            'generic' => 'Ocorreu um erro inesperado.',
            'storage' => 'Não foi possível guardar o ficheiro. '
                . 'Verifique as permissões do ficheiro.',
        ],
    ];

    /** @throws RuntimeException ohne Text für Sprache und Schlüssel */
    public static function text(string $key, string $lang): string
    {
        $text = self::TABLE[$lang][$key] ?? null;
        if ($text === null) {
            throw new RuntimeException(
                "Fehlertexte: kein Text für Schlüssel {$key}"
                    . " in Sprache {$lang}"
            );
        }
        return $text;
    }

    /**
     * @param list<string> $langs
     * @throws RuntimeException für die erste Sprache ohne Eintrag
     */
    public static function assertLanguages(array $langs): void
    {
        foreach ($langs as $lang) {
            if (!isset(self::TABLE[$lang])) {
                throw new RuntimeException(
                    "Fehlertexte: Sprache {$lang} fehlt in "
                        . self::class . '.'
                );
            }
        }
    }
}
