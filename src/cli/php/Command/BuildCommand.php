<?php

namespace App\Cli\Command;

use App\Cli\Setup\ProjectPublicFiles;
use App\Cli\Site\SiteBuildService;
use App\Cli\Site\SiteValidateService;
use App\Cli\Util\TemplateCssScript;
use Gaksash\Runtime\TemplateRoot;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'build', description: 'Erstellt CSS und Site-HTML.')]
final class BuildCommand extends BasePipelinePhaseCommand
{
    protected function commandPhase(): string
    {
        return 'build';
    }

    protected function configurePipelineCommand(): void
    {
        $this->addArgument('task', InputArgument::OPTIONAL, 'Subtask (config, site, css, all)');
    }

    protected function runPipelineCommand(InputInterface $input, OutputInterface $output): int
    {
        $task = strtolower(trim((string) $input->getArgument('task')));
        if ($task === 'config') {
            return $this->runConfigOnly($output);
        }
        if (!in_array($task, ['', 'all', 'css', 'site'], true)) {
            $output->writeln('<error>Usage: build <PIPELINE> [config|site|css|all]</error>');
            return Command::FAILURE;
        }
        // Vor CSS und Site: beide schreiben nach public/.
        if (!$this->writeProjectPublic($output)) {
            return Command::FAILURE;
        }
        if ($task === 'css') {
            return $this->runCssBuild($output);
        }
        if ($task === 'site') {
            return $this->runSiteOnly($output);
        }
        return $this->runAll($output);
    }

    /** Front-Controller und .htaccess nach public/ des Projekts. */
    private function writeProjectPublic(OutputInterface $output): bool
    {
        try {
            (new ProjectPublicFiles(
                $this->packageRoot(),
                $this->projectRoot()
            ))->write();
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return false;
        }
        return true;
    }

    private function runAll(OutputInterface $output): int
    {
        $exitCode = $this->runCssBuild($output);
        if ($exitCode !== 0) {
            return $exitCode;
        }
        return $this->runSiteOnly($output);
    }

    private function runSiteOnly(OutputInterface $output): int
    {
        if (!$this->compileRuntimeConfig($output)) {
            return Command::FAILURE;
        }
        try {
            $validator = SiteValidateService::create(
                $this->commandConfig(),
                $this->packageRoot(),
                $this->projectRoot()
            );
            if (!$validator->validate($output)) {
                $output->writeln('<error>Site-Inhalte ungültig — Build abgebrochen.</error>');
                return Command::FAILURE;
            }
            $service = SiteBuildService::create(
                $this->commandConfig(),
                $this->packageRoot(),
                $this->projectRoot()
            );
            $service->build($output);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        return Command::SUCCESS;
    }

    private function runConfigOnly(OutputInterface $output): int
    {
        return $this->compileRuntimeConfig($output)
            ? Command::SUCCESS
            : Command::FAILURE;
    }

    private function compileRuntimeConfig(OutputInterface $output): bool
    {
        try {
            $this->pipelineCompile('runtime');
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return false;
        }
        return true;
    }

    private function runCssBuild(OutputInterface $output): int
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
        $exitCode = (new TemplateCssScript(
            $this->packageRoot(),
            $this->projectRoot()
        ))
            ->run('build', $root, $output);
        if ($exitCode === 0) {
            return Command::SUCCESS;
        }
        $output->writeln('<error>CSS build failed.</error>');
        return $exitCode;
    }
}
