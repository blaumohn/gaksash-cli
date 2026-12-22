<?php

namespace App\Cli\Command;

use App\Cli\PythonResolver;
use App\Cli\Setup\PackageNodeDependencies;
use App\Cli\Setup\ProjectPublicFiles;
use App\Cli\Setup\SampleContentCopier;
use App\Cli\Setup\TemplateNodeDependencies;
use Gaksash\Runtime\TemplateRoot;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'setup', description: 'Richtet die Entwicklungsumgebung ein.')]
final class SetupCommand extends BasePipelinePhaseCommand
{
    private const A11Y_BROWSER_SCRIPT = 'qa:a11y:ensure-browser';
    private const ACTION_SAMPLE_CONTENT = 'sample-content';

    protected function commandPhase(): string
    {
        return 'setup';
    }

    protected function configurePipelineCommand(): void
    {
        $this->addArgument('action', InputArgument::OPTIONAL, 'Einzelne Setup-Aktion, z. B. sample-content')
            ->addOption('with-sample-content', null, InputOption::VALUE_NONE, 'Sample-Inhalt zusätzlich nach .local kopieren')
            ->addOption('python-cache-dir', null, InputOption::VALUE_REQUIRED, 'Cache-Verzeichnis fuer Pip')
            ->addOption('npm-cache-dir', null, InputOption::VALUE_REQUIRED, 'Cache-Verzeichnis fuer NPM');
    }

    protected function runPipelineCommand(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');

        if ($action === self::ACTION_SAMPLE_CONTENT) {
            return $this->copySampleContent($output)
                ? Command::SUCCESS
                : Command::FAILURE;
        }
        if ($input->getOption('with-sample-content')) {
            if (!$this->copySampleContent($output)) {
                return Command::FAILURE;
            }
        }
        if (!$this->runSetupSteps($input, $output)) {
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function runSetupSteps(InputInterface $input, OutputInterface $output): bool
    {
        try {
            (new ProjectPublicFiles(
                $this->packageRoot(),
                $this->projectRoot()
            ))->write();
            PackageNodeDependencies::requireNode();
            $package = new PackageNodeDependencies(
                $this->packageRoot()
            );
            $packageCommand = $package->command(
                $this->npmCacheDir($input)
            );
            $template = new TemplateNodeDependencies(
                $this->templateRoot()
            );
            $templateCommand = $template->command(
                $this->npmCacheDir($input)
            );
            $hasA11yScript = $this->hasA11yBrowserScript();
        } catch (\RuntimeException $exception) {
            $output->writeln(
                '<error>' . $exception->getMessage() . '</error>'
            );
            return false;
        }
        $resolver = new PythonResolver($this->projectRoot());
        if (!$this->ensureVenv($resolver, $input, $output)) {
            return false;
        }
        if (!$this->installPythonDeps($input, $output)) {
            return false;
        }
        if ($packageCommand !== null) {
            $installed = $this->runCommand(
                $packageCommand,
                $output,
                $input->isInteractive(),
                $package->workingDir()
            );
            if (!$installed) {
                return false;
            }
        }
        if ($templateCommand !== null) {
            $installed = $this->runCommand(
                $templateCommand,
                $output,
                $input->isInteractive(),
                $template->workingDir()
            );
            if (!$installed) {
                return false;
            }
        }
        if (!$hasA11yScript) {
            $output->writeln(
                'Hinweis: Skript ' . self::A11Y_BROWSER_SCRIPT
                    . ' fehlt in der package.json der Paketwurzel; '
                    . 'Schritt übersprungen.'
            );
            return true;
        }
        return $this->ensureA11yBrowser($input, $output);
    }

    private function copySampleContent(OutputInterface $output): bool
    {
        try {
            $target = $this->sampleContentCopier()->copy();
        } catch (\RuntimeException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');
            return false;
        }
        $output->writeln('<info>Sample-Inhalt kopiert: ' . $target . '</info>');
        return true;
    }

    private function ensureVenv(PythonResolver $resolver, InputInterface $input, OutputInterface $output): bool
    {
        if ($resolver->createVenv('.venv', $input->isInteractive())) {
            return true;
        }
        $output->writeln('<error>Python 3 fehlt. Bitte installieren.</error>');
        return false;
    }

    private function sampleContentCopier(): SampleContentCopier
    {
        return new SampleContentCopier(
            $this->projectRoot(),
            $this->templateRoot()
        );
    }

    private function templateRoot(): string
    {
        return TemplateRoot::resolve(
            $this->projectRoot(),
            $this->commandConfig()->get(TemplateRoot::KEY)
        );
    }

    private function installPythonDeps(InputInterface $input, OutputInterface $output): bool
    {
        $requirements = $this->requirementsPath();
        if (!is_file($requirements)) {
            return true;
        }
        $python = $this->venvPythonPath();
        if ($python === null) {
            $output->writeln('<error>Python-Venv fehlt. Bitte setup erneut ausfuehren.</error>');
            return false;
        }
        $command = [$python, '-m', 'pip', 'install', '-q', '-r', $requirements];
        $cacheDir = $this->pythonCacheDir($input);
        if ($cacheDir !== null) {
            $command[] = '--cache-dir';
            $command[] = $cacheDir;
        }
        return $this->runCommand($command, $output, $input->isInteractive());
    }

    private function requirementsPath(): string
    {
        return Path::join($this->packageRoot(), 'requirements.txt');
    }

    private function venvPythonPath(): ?string
    {
        $venv = Path::join($this->projectRoot(), '.venv');
        if (PHP_OS_FAMILY === 'Windows') {
            $candidates = [
                Path::join($venv, 'Scripts', 'python.exe'),
                Path::join($venv, 'Scripts', 'python3.exe'),
            ];
        } else {
            $candidates = [
                Path::join($venv, 'bin', 'python3'),
                Path::join($venv, 'bin', 'python'),
            ];
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function ensureA11yBrowser(InputInterface $input, OutputInterface $output): bool
    {
        return $this->runCommand(
            [
                'npm',
                '--prefix',
                $this->packageRoot(),
                'run',
                self::A11Y_BROWSER_SCRIPT,
            ],
            $output,
            $input->isInteractive()
        );
    }

    /**
     * Nennt die package.json der Paketwurzel das QA-Skript?
     *
     * @throws \RuntimeException wenn sie kein gültiges JSON ist
     */
    private function hasA11yBrowserScript(): bool
    {
        $manifest = Path::join($this->packageRoot(), 'package.json');
        if (!is_file($manifest)) {
            return false;
        }
        try {
            $data = json_decode(
                (string) file_get_contents($manifest),
                true,
                flags: JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $exception) {
            throw new \RuntimeException(
                'Kein gültiges JSON: ' . $manifest . ' ('
                    . $exception->getMessage() . ')',
                0,
                $exception
            );
        }
        $scripts = is_array($data) ? ($data['scripts'] ?? null) : null;
        return is_array($scripts)
            && isset($scripts[self::A11Y_BROWSER_SCRIPT]);
    }

    private function pythonCacheDir(InputInterface $input): ?string
    {
        $value = trim((string) $input->getOption('python-cache-dir'));
        return $value !== '' ? $value : null;
    }

    private function npmCacheDir(InputInterface $input): ?string
    {
        $value = trim((string) $input->getOption('npm-cache-dir'));
        return $value !== '' ? $value : null;
    }

    private function runCommand(
        array $command,
        OutputInterface $output,
        bool $interactive,
        ?string $workingDir = null
    ): bool {
        $process = new Process(
            $command,
            $workingDir ?? $this->projectRoot()
        );
        $process->setTimeout(null);
        if ($interactive && Process::isTtySupported()) {
            $process->setTty(true);
        }
        $process->run(function (string $type, string $buffer) use ($output): void {
            $output->write($buffer);
        });
        if (!$process->isSuccessful()) {
            $output->write($process->getErrorOutput());
        }
        return $process->isSuccessful();
    }
}
