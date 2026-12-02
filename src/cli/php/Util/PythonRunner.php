<?php

namespace App\Cli\Util;

use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

/**
 * Startet ein Python-Skript des Pakets mit dem Python aus .venv der
 * Projektwurzel. Skriptpfad und PYTHONPATH kommen aus der Paketwurzel,
 * Arbeitsordner und APP_PROJECT_ROOT sind die Projektwurzel.
 */
final class PythonRunner
{
    public function __construct(
        private readonly string $packageRoot,
        private readonly string $projectRoot
    ) {
    }

    public function runScript(
        string $script,
        array $pipelineValues = [],
        array $args = []
    ): int {
        $command = $this->resolveCommand();
        if ($command === null) {
            fwrite(STDERR, "Python-Venv fehlt. Bitte zuerst setup ausführen.\n");
            return 1;
        }
        $scriptPath = Path::join($this->packageRoot, $script);
        $cmd = array_merge($command, [$scriptPath], $args);
        $env = $this->buildEnv($pipelineValues);
        $process = new Process($cmd, $this->projectRoot, $env);
        $process->setTimeout(null);
        if (Process::isTtySupported()) {
            $process->setTty(true);
            $process->run();
        } else {
            $process->run(fn ($type, $buffer) => fwrite(
                $type === Process::ERR ? STDERR : STDOUT,
                $buffer
            ));
        }
        return (int) $process->getExitCode();
    }

    private function resolveCommand(): ?array
    {
        $venv = Path::join($this->projectRoot, '.venv', 'bin', 'python');
        return is_file($venv) ? [$venv] : null;
    }

    private function buildEnv(array $pipelineValues): array
    {
        $extras = [
            'PIPELINE_CFG_JSON' => $this->configJson($pipelineValues),
            'APP_PROJECT_ROOT' => $this->projectRoot,
        ];
        $pythonPath = $this->buildPythonPath();
        if ($pythonPath !== '') {
            $extras['PYTHONPATH'] = $pythonPath;
        }
        return array_merge($_ENV, $extras);
    }

    private function buildPythonPath(): string
    {
        $src = Path::join($this->packageRoot, 'src');
        $scripts = Path::join($this->packageRoot, 'scripts');
        $base = $src . PATH_SEPARATOR . $scripts;
        $existing = getenv('PYTHONPATH');
        if ($existing === false || $existing === '') {
            return $base;
        }
        return $base . PATH_SEPARATOR . $existing;
    }

    private function configJson(array $values): string
    {
        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
