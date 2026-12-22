<?php

namespace App\Cli\Command;

use App\Cli\ConfigValues;
use App\Cli\Site\BuildPlan;
use App\Cli\Site\PublicOutput;
use App\Cli\Site\SiteBuildService;
use Gaksash\Runtime\TemplateRoot;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Baut die Site und veröffentlicht sie ohne Deploy: scripts/publish.py
 * lädt var/cache/html und die public-Ziele des Build-Plans (als
 * Argumente, relativ zu public/) hoch und sendet den Task publish.
 */
#[AsCommand(name: 'publish', description: 'Baut die Site lokal und veröffentlicht HTML und public-Ausgaben auf dem Server.')]
final class PublishCommand extends BasePipelineCommand
{
    use PythonRunnerAware;

    private const PUBLISH_SCRIPT = 'scripts/publish.py';

    protected function configure(): void
    {
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $buildConfig = $this->resolvePipelineConfig('build', $output);
        if ($buildConfig === null) {
            return Command::FAILURE;
        }
        if (!$this->runBuild($buildConfig, $output)) {
            return Command::FAILURE;
        }
        $publicTargets = $this->publicTargets($buildConfig, $output);
        if ($publicTargets === null) {
            return Command::FAILURE;
        }
        if (!$this->compileRuntimeConfig($output)) {
            return Command::FAILURE;
        }
        $deployValues = $this->getValuesByPhase(['deploy', 'runtime'], $output);
        if ($deployValues === null) {
            return Command::FAILURE;
        }
        return $this->pythonRunner()->runScript(
            self::PUBLISH_SCRIPT,
            $deployValues,
            $publicTargets
        );
    }

    /**
     * public-Ziele des Build-Plans relativ zu public/, in
     * Dateireihenfolge; null bei Fehler.
     *
     * @return list<string>|null
     */
    private function publicTargets(ConfigValues $config, OutputInterface $output): ?array
    {
        try {
            $templateRoot = TemplateRoot::resolve(
                $this->projectRoot(),
                $config->get(TemplateRoot::KEY)
            );
            $plan = BuildPlan::load(
                $this->packageRoot(),
                $this->projectRoot(),
                $templateRoot
            );
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return null;
        }
        return array_map(
            static fn (PublicOutput $public): string => $public->relative(),
            $plan->publicOutputs()
        );
    }

    /**
     * var/config/config.json aus derselben Pipeline wie das gebaute
     * HTML; publish.py liest daraus die Wege der Site (SMOKE_SITE).
     */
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

    private function runBuild(ConfigValues $config, OutputInterface $output): bool
    {
        try {
            $service = SiteBuildService::create(
                $config,
                $this->packageRoot(),
                $this->projectRoot()
            );
            $service->build($output);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return false;
        }
        return true;
    }
}
