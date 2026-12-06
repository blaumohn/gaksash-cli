<?php

namespace App\Cli\Command;

use App\Cli\RuntimePackage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Auskunft über das Laufzeit-Paket für Shell und Python. stdout von
 * "runtime path" ist genau der Pfad, maschinenlesbar.
 */
#[AsCommand(
    name: 'runtime',
    description: 'Laufzeit-Paket (path: Paketwurzel ausgeben).'
)]
final class RuntimeCommand extends BaseCliCommand
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'path');
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $action = (string) $input->getArgument('action');
        if ($action !== 'path') {
            $output->writeln(
                "<error>Unbekannte Aktion: {$action}"
                    . ' (erlaubt: path)</error>'
            );
            return Command::INVALID;
        }
        try {
            $root = $this->runtimeRoot();
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln($root, OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
