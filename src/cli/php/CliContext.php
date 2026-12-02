<?php

namespace App\Cli;

/**
 * Wurzeln eines CLI-Laufs. Die Paketwurzel ist der Ort des Codes und
 * der mitgelieferten Ressourcen (src/resources, scripts, bin/cli). Die
 * Projektwurzel ist der Ort der Daten eines Projekts (var, public,
 * .local, .venv, TEMPLATE_PATH, CONTENT_PATH). Ohne Projektwurzel gilt
 * die Paketwurzel.
 */
final class CliContext
{
    private string $projectRoot;

    public function __construct(
        private string $packageRoot,
        ?string $projectRoot = null
    ) {
        $this->projectRoot = $projectRoot ?? $packageRoot;
    }

    public function packageRoot(): string
    {
        return $this->packageRoot;
    }

    public function projectRoot(): string
    {
        return $this->projectRoot;
    }
}
