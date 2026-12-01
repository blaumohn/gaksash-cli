<?php

namespace App\Cli\Site;

/**
 * Bindung eines Befehls (Schlüssel schemas im Build-Plan): ein
 * Inhaltsschema unter build/schemas der Vorlage und eine Datei oder
 * ein Ordner (abschließendes /) relativ zu CONTENT_PATH.
 */
final class ContentBinding
{
    /**
     * @param string $schema reiner Dateiname unter build/schemas
     * @param string $content Pfad wie im Build-Plan
     */
    public function __construct(
        public readonly string $schema,
        public readonly string $content,
        public readonly bool $isDir
    ) {
    }
}
