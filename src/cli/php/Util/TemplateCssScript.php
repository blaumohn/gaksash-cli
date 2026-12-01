<?php

namespace App\Cli\Util;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Startet scripts/template-css.mjs mit einer bereits aufgelösten
 * Vorlagenwurzel. Die Wurzel kommt vom aufrufenden Befehl
 * (App\Http\TemplateRoot::resolve); das Skript löst nichts selbst auf.
 */
final class TemplateCssScript
{
    private const SCRIPT = 'scripts/template-css.mjs';
    private const TASKS = ['build', 'lint'];

    public function __construct(private readonly string $appRoot)
    {
    }

    public function run(
        string $task,
        string $templateRoot,
        OutputInterface $output
    ): int {
        if (!in_array($task, self::TASKS, true)) {
            throw new \InvalidArgumentException(
                'template-css: unbekannte Aufgabe: ' . $task
                . ' (erlaubt: ' . implode(', ', self::TASKS) . ')'
            );
        }
        $process = new Process(
            ['node', self::SCRIPT, $task, $templateRoot],
            $this->appRoot
        );
        $forward = static function (
            string $type,
            string $buffer
        ) use ($output): void {
            $output->write($buffer);
        };
        $process->run($forward);
        return $process->getExitCode() ?? 1;
    }
}
