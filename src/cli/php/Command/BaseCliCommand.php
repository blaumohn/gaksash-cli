<?php

namespace App\Cli\Command;

use App\Cli\CliContext;
use Symfony\Component\Console\Command\Command;

abstract class BaseCliCommand extends Command
{
    public function __construct(
        protected CliContext $context
    ) {
        parent::__construct();
    }

    /** Ort des Codes und der mitgelieferten Ressourcen. */
    protected function packageRoot(): string
    {
        return $this->context->packageRoot();
    }

    /** Ort der Daten des Projekts. */
    protected function projectRoot(): string
    {
        return $this->context->projectRoot();
    }
}
