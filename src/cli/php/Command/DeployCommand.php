<?php

namespace App\Cli\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deployt die Pipeline preview oder prod des Projekts mit bin/cd des
 * Pakets. Die Werte der Pipeline kommen von stdin, LAST_DEPLOY_COMMIT
 * und PIPELINE_RUN_ID aus der Umgebung.
 */
#[AsCommand(
    name: 'deploy',
    description: 'Deployt eine Pipeline (preview, prod).'
)]
final class DeployCommand extends BaseCliCommand
{
    use KnownPipelineAware;

    /** Skript des Pakets, das den Deploy ausführt. */
    private const SCRIPT = 'bin/cd';

    /** run_pipeline nimmt für dev den Testweg: kein Deploy-Ziel. */
    private const NO_TARGET = 'dev';

    protected function configure(): void
    {
        $this->addArgument(
            'pipeline',
            InputArgument::REQUIRED,
            'Pipeline-Name (preview, prod)'
        );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $pipeline = trim((string) $input->getArgument('pipeline'));
        if ($pipeline === self::NO_TARGET) {
            $output->writeln(sprintf(
                '<error>Pipeline %s ist kein Deploy-Ziel</error>',
                OutputFormatter::escape($pipeline)
            ));
            return Command::FAILURE;
        }
        if (!$this->requireKnownPipeline($pipeline, $output)) {
            return Command::FAILURE;
        }
        return $this->runDeployScript($pipeline, $output);
    }

    /**
     * bin/cd in der Projektwurzel. stdin, stdout und stderr gehören dem
     * Skript selbst (es prüft, ob stdin ein Terminal ist); keine
     * Zeitgrenze. Der Exit-Code ist der des Skripts.
     */
    private function runDeployScript(
        string $pipeline,
        OutputInterface $output
    ): int {
        $script = $this->packageRoot() . '/' . self::SCRIPT;
        if (!is_file($script)) {
            $output->writeln(sprintf(
                '<error>Paket-Datei fehlt: %s</error>',
                OutputFormatter::escape($script)
            ));
            return Command::FAILURE;
        }
        $env = array_merge(getenv(), ['PIPELINE' => $pipeline]);
        $process = proc_open(
            ['bash', $script],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR],
            $pipes,
            $this->projectRoot(),
            $env
        );
        if (!is_resource($process)) {
            $output->writeln('<error>bin/cd startet nicht</error>');
            return Command::FAILURE;
        }
        $exitCode = proc_close($process);
        return $exitCode < 0 ? Command::FAILURE : $exitCode;
    }
}
