<?php

declare(strict_types=1);

namespace CommandBuilderFixture;

use App\Cli\Site\BaseContentRenderer;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Renderer nach dem Befehl im Build-Plan der CommandBuilder-Tests:
 * schreibt je Sprache schluss/<lang>.txt mit den Dateien, die er unter
 * command-fixture/ vorfindet.
 */
final class SchlussRenderer extends BaseContentRenderer
{
    public function render(OutputInterface $output): void
    {
        $html = $this->rootPath . '/var/cache/html';
        $found = glob($html . '/command-fixture/*.txt') ?: [];
        $names = array_map('basename', $found);
        sort($names);
        foreach ($this->resolveLangs() as $lang) {
            $path = "{$html}/schluss/{$lang}.txt";
            is_dir(dirname($path)) || mkdir(dirname($path), 0775, true);
            file_put_contents($path, implode("\n", $names) . "\n");
        }
    }
}
