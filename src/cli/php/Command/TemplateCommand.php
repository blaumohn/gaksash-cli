<?php

namespace App\Cli\Command;

use App\Cli\Site\BuildPlan;
use App\Cli\Site\SiteValidateService;
use App\Cli\Util\TemplateCssScript;
use Gaksash\Runtime\TemplateRoot;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

#[AsCommand(
    name: 'template',
    description: 'Vorlage-Operationen '
        . '(validate, lint-css, root, watch).'
)]
final class TemplateCommand extends BasePipelinePhaseCommand
{
    private const USAGE = 'Usage: template <PIPELINE> '
        . '[validate|lint-css|root [WERT]|watch]';

    protected function commandPhase(): string
    {
        return 'build';
    }

    protected function configurePipelineCommand(): void
    {
        $this->addArgument(
            'task',
            InputArgument::OPTIONAL,
            'Subtask (validate, lint-css, root, watch: '
                . 'absolute watch-Pfade des Build-Plans je Zeile)'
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
        if ($task === 'watch') {
            return $this->runWatch($output);
        }
        $output->writeln('<error>' . self::USAGE . '</error>');
        return Command::FAILURE;
    }

    private function runValidate(OutputInterface $output): int
    {
        try {
            $service = SiteValidateService::create(
                $this->commandConfig(),
                $this->packageRoot(),
                $this->projectRoot()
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
                $this->projectRoot(),
                $this->commandConfig()->get(TemplateRoot::KEY)
            );
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        return (new TemplateCssScript(
            $this->packageRoot(),
            $this->projectRoot()
        ))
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
                $this->projectRoot(),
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

    /**
     * watch-Pfade aus dem Build-Plan der Vorlagenwurzel aus
     * TEMPLATE_PATH der Phase build: je Zeile ein absoluter Pfad
     * (Ordner ohne abschließendes /) in der Reihenfolge der Einträge
     * und Pfade. Ein fehlender Pfad bricht ab, bevor etwas ausgegeben
     * wird.
     */
    private function runWatch(OutputInterface $output): int
    {
        try {
            $root = TemplateRoot::resolve(
                $this->projectRoot(),
                $this->commandConfig()->get(TemplateRoot::KEY)
            );
            $paths = $this->watchTargets(
                BuildPlan::load(
                    $this->packageRoot(),
                    $this->projectRoot(),
                    $root
                ),
                $root
            );
        } catch (\RuntimeException $e) {
            $this->errorOutput($output)->writeln(
                $e->getMessage(),
                OutputInterface::OUTPUT_RAW
            );
            return Command::FAILURE;
        }
        foreach ($paths as $path) {
            $output->writeln($path, OutputInterface::OUTPUT_RAW);
        }
        return Command::SUCCESS;
    }

    /** @return list<string> */
    private function watchTargets(BuildPlan $plan, string $root): array
    {
        $targets = [];
        foreach ($plan->watchPaths() as $watch) {
            ['number' => $number, 'path' => $path] = $watch;
            $isDir = str_ends_with($path, '/');
            $target = Path::join($root, rtrim($path, '/'));
            $exists = $isDir ? is_dir($target) : is_file($target);
            if (!$exists) {
                $kind = $isDir ? 'Ordner' : 'Datei';
                throw new \RuntimeException(
                    "Build-Plan, Eintrag {$number}: watch-Pfad {$path} "
                        . "fehlt ({$kind} {$target})"
                );
            }
            $targets[] = $target;
        }
        return $targets;
    }

    private function errorOutput(
        OutputInterface $output
    ): OutputInterface {
        return $output instanceof ConsoleOutputInterface
            ? $output->getErrorOutput()
            : $output;
    }
}
