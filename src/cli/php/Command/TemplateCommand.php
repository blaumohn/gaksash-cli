<?php

namespace App\Cli\Command;

use App\Cli\Site\SiteValidateService;
use App\Cli\Util\TemplateCssScript;
use App\Http\TemplateRoot;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'template',
    description: 'Vorlage-Operationen (validate, lint-css, root).'
)]
final class TemplateCommand extends BasePipelinePhaseCommand
{
    private const USAGE =
        'Usage: template <PIPELINE> [validate|lint-css|root [WERT]]';

    protected function commandPhase(): string
    {
        return 'build';
    }

    protected function configurePipelineCommand(): void
    {
        $this->addArgument(
            'task',
            InputArgument::OPTIONAL,
            'Subtask (validate, lint-css, root)'
        )->addArgument(
            'value',
            InputArgument::OPTIONAL,
            'root: zu prüfender TEMPLATE_PATH-Wert '
                . '(ohne Angabe aus der Konfiguration)'
        );
    }

    protected function runPipelineCommand(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $task = strtolower(trim((string) $input->getArgument('task')));
        if ($task === 'validate') {
            return $this->runValidate($output);
        }
        if ($task === 'lint-css') {
            return $this->runLintCss($output);
        }
        if ($task === 'root') {
            return $this->runRoot(
                $input->getArgument('value'),
                $output
            );
        }
        $output->writeln('<error>' . self::USAGE . '</error>');
        return Command::FAILURE;
    }

    private function runValidate(OutputInterface $output): int
    {
        try {
            $service = SiteValidateService::create(
                $this->commandConfig(),
                $this->appRoot()
            );
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        return $service->validate($output)
            ? Command::SUCCESS
            : Command::FAILURE;
    }

    /**
     * stylelint über die CSS-Dateien der Vorlagenwurzel aus
     * TEMPLATE_PATH der Phase build.
     */
    private function runLintCss(OutputInterface $output): int
    {
        try {
            $root = TemplateRoot::resolve(
                $this->appRoot(),
                $this->commandConfig()->get(TemplateRoot::KEY)
            );
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        return (new TemplateCssScript($this->appRoot()))
            ->run('lint', $root, $output);
    }

    /**
     * Kanonische Vorlagenwurzel nach den Regeln von TemplateRoot.
     * Ohne Wert gilt TEMPLATE_PATH der Phase build.
     */
    private function runRoot(mixed $value, OutputInterface $output): int
    {
        $configured = $value === null
            ? $this->commandConfig()->get(TemplateRoot::KEY)
            : (string) $value;
        try {
            $resolved = TemplateRoot::resolve(
                $this->appRoot(),
                $configured
            );
        } catch (\RuntimeException $e) {
            $this->errorOutput($output)->writeln(
                $e->getMessage(),
                OutputInterface::OUTPUT_RAW
            );
            return Command::FAILURE;
        }
        $output->writeln($resolved, OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }

    private function errorOutput(
        OutputInterface $output
    ): OutputInterface {
        return $output instanceof ConsoleOutputInterface
            ? $output->getErrorOutput()
            : $output;
    }
}
