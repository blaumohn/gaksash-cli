<?php

namespace App\Cli\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'ci', description: 'Führt die CI-Pipeline aus.')]
final class CiCommand extends BaseCliCommand
{
    use PythonRunnerAware;

    private const SCRIPT = 'src/cli/py/ci/runner.py';

    protected function configure(): void
    {
        $this->addArgument('pipeline', InputArgument::REQUIRED, 'Pipeline-Name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pipeline = trim((string) $input->getArgument('pipeline'));
        if (!$this->pipelineKnown($pipeline)) {
            $output->writeln(sprintf(
                '<error>Unbekannte Pipeline %s: %s fehlt</error>',
                OutputFormatter::escape($pipeline),
                $this->pipelineFile($pipeline)
            ));
            return Command::FAILURE;
        }
        return $this->pythonRunner()->runScript(self::SCRIPT, [], [$pipeline]);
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
