<?php

namespace App\Cli\Command;

use App\Cli\ConfigValues;
use Gaksash\Runtime\Captcha\CaptchaService;
use Gaksash\Runtime\Runtime\RuntimeAtomicWriter;
use Gaksash\Runtime\Runtime\RuntimeLockRunner;
use Gaksash\Runtime\Storage\FileStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;

#[AsCommand(name: 'captcha', description: 'CAPTCHA-Tools (cleanup).')]
final class CaptchaCommand extends BasePipelinePhaseCommand
{
    protected function commandPhase(): string
    {
        return 'runtime';
    }

    protected function configurePipelineCommand(): void
    {
        $this->addArgument('action', InputArgument::OPTIONAL, 'cleanup', 'cleanup');
    }

    protected function runPipelineCommand(InputInterface $input, OutputInterface $output): int
    {
        $action = strtolower(trim((string) $input->getArgument('action')));
        if ($action !== 'cleanup') {
            $output->writeln('<error>Usage: captcha <PIPELINE> [cleanup]</error>');
            return Command::FAILURE;
        }

        $service = $this->buildCaptchaService($this->commandConfig());
        $deleted = $service->cleanupExpired();
        $output->writeln("Deleted {$deleted} expired CAPTCHA files.");
        return Command::SUCCESS;
    }

    private function buildCaptchaService(ConfigValues $config): CaptchaService
    {
        $rootPath = $this->projectRoot();
        $storage = new FileStorage();
        $lockRunner = new RuntimeLockRunner(Path::join($rootPath, 'var', 'state', 'locks'));
        $writer = new RuntimeAtomicWriter();
        $ttl = (int) $config->get('CAPTCHA_TTL_SECONDS');
        return new CaptchaService(
            $storage,
            $lockRunner,
            $writer,
            Path::join($rootPath, 'var', 'tmp', 'captcha'),
            $ttl
        );
    }
}
