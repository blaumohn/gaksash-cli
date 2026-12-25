<?php

namespace App\Cli\Command;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prüfung des Pipeline-Namens für Befehle, die eine Pipeline des
 * Projekts nur nennen (ci, deploy): Der Name ist ein Dateiname, die
 * Datei pipeline-config/<name>.yaml muss in der Projektwurzel liegen.
 */
trait KnownPipelineAware
{
    abstract protected function projectRoot(): string;

    /** Meldet eine unbekannte Pipeline und liefert false. */
    protected function requireKnownPipeline(
        string $pipeline,
        OutputInterface $output
    ): bool {
        if ($this->pipelineKnown($pipeline)) {
            return true;
        }
        $output->writeln(sprintf(
            '<error>Unbekannte Pipeline %s: %s fehlt</error>',
            OutputFormatter::escape($pipeline),
            $this->pipelineFile($pipeline)
        ));
        return false;
    }

    /** Pipeline-Datei im Projekt, relativ zur Projektwurzel. */
    private function pipelineFile(string $pipeline): string
    {
        return BasePipelineCommand::INSTANCE_CONFIG_DIR
            . '/' . $pipeline . '.yaml';
    }

    /** Der Name ist nur ein Dateiname, die Datei muss existieren. */
    private function pipelineKnown(string $pipeline): bool
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $pipeline)) {
            return false;
        }
        return is_file(
            $this->projectRoot() . '/' . $this->pipelineFile($pipeline)
        );
    }
}
