<?php

namespace App\Cli\Util;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

/**
 * Startet scripts/template-css.mjs mit einer bereits aufgelösten
 * Vorlagenwurzel. Die Wurzel kommt vom aufrufenden Befehl
 * (Gaksash\Runtime\TemplateRoot::resolve); das Skript löst nichts
 * selbst auf.
 * Das Skript, postcss, stylelint und deren Konfiguration kommen aus
 * der Paketwurzel; der Arbeitsordner ist die Projektwurzel, gegen die
 * die CSS-Ausgaben gelten.
 */
final class TemplateCssScript
{
    private const SCRIPT = 'scripts/template-css.mjs';
    private const TASKS = ['build', 'lint'];

    public function __construct(
        private readonly string $packageRoot,
        private readonly string $projectRoot
    ) {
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
            [
                'node',
                Path::join($this->packageRoot, self::SCRIPT),
                $task,
                $templateRoot,
            ],
            $this->projectRoot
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
