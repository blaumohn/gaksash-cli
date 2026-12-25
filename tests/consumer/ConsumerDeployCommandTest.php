<?php

declare(strict_types=1);

namespace Tests\Consumer;

use ConsumerTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * vendor/bin/cli deploy im Verbraucher-Projekt: bin/cd des
 * installierten Pakets, ohne Netz und ohne echten Deploy. Das Projekt
 * ist ein Git-Repo mit Testvorlage und hat kein composer-Skript
 * install:ci.
 */
final class ConsumerDeployCommandTest extends ConsumerTestCase
{
    private const VALUES = "app:\n"
        . "  APP_ROOT_URL: \"https://example.invalid\"\n";

    public function testNoChangesWritesValuesAndDeploysNothing(): void
    {
        $this->prepareProject();
        $manifest = $this->readJson($this->consumer . '/composer.json');
        self::assertArrayNotHasKey(
            'install:ci',
            $manifest['scripts'] ?? []
        );

        $run = $this->deploy('preview', $this->head());

        $output = $this->outputOf($run);
        self::assertSame(0, $run->getExitCode(), $output);
        self::assertStringContainsString('Kein Deploy', $output);
        self::assertSame(
            self::VALUES,
            file_get_contents($this->consumer . '/.local/preview.yaml')
        );
    }

    public function testMissingLastDeployCommitIsNamed(): void
    {
        $this->prepareProject();

        $run = $this->deploy('preview', false);

        self::assertNotSame(0, $run->getExitCode());
        self::assertStringContainsString(
            'LAST_DEPLOY_COMMIT',
            $this->outputOf($run)
        );
    }

    public function testUnknownPipelineAndDevStartNothing(): void
    {
        $this->prepareProject();

        foreach (['gibtsnicht', 'dev'] as $pipeline) {
            $run = $this->deploy($pipeline, $this->head());

            $output = $this->outputOf($run);
            self::assertSame(1, $run->getExitCode(), $output);
            self::assertStringContainsString($pipeline, $output);
            self::assertFileDoesNotExist(
                $this->consumer . '/.local/' . $pipeline . '.yaml'
            );
        }
    }

    /** Projekt mit Testvorlage und Paket als Git-Repo. */
    private function prepareProject(): void
    {
        $this->createConsumer($this->repoComposerData(), true);
        (new Filesystem())->copy(
            $this->consumer . '/' . self::PIPELINE_FILE,
            $this->consumer . '/pipeline-config/preview.yaml'
        );
        $this->install();
        (new Filesystem())->dumpFile(
            $this->consumer . '/.gitignore',
            "/vendor/\n/node_modules/\n/.venv/\n/.local/\n/public/*\n"
                . "/var/*\n"
        );
        $this->git(['init', '-q']);
        $this->git(['add', '-A']);
        $this->git(
            [
                '-c',
                'user.name=Test',
                '-c',
                'user.email=test@example.invalid',
                'commit',
                '-q',
                '-m',
                'Projekt',
            ]
        );
    }

    /** @param list<string> $args */
    private function git(array $args): void
    {
        $git = $this->runProcess(['git', ...$args], $this->consumer);
        self::assertSame(0, $git->getExitCode(), $this->outputOf($git));
    }

    private function head(): string
    {
        $git = $this->runProcess(
            ['git', 'rev-parse', 'HEAD'],
            $this->consumer
        );
        self::assertSame(0, $git->getExitCode(), $this->outputOf($git));
        return trim($git->getOutput());
    }

    /**
     * vendor/bin/cli deploy mit den Werten auf stdin; Umgebung des
     * umgebenden Laufs fällt weg.
     *
     * @param string|false $lastDeployCommit false: nicht gesetzt
     */
    private function deploy(
        string $pipeline,
        string|false $lastDeployCommit
    ): Process {
        $process = new Process(
            [$this->consumer . '/vendor/bin/cli', 'deploy', $pipeline],
            $this->consumer,
            [
                'APP_PROJECT_ROOT' => false,
                'PIPELINE' => false,
                'LAST_DEPLOY_COMMIT' => $lastDeployCommit,
                'PIPELINE_RUN_ID' => false,
                'GITHUB_STEP_SUMMARY' => false,
                ...$this->offlineEnv(),
            ],
            self::VALUES,
            null
        );
        $process->run();
        return $process;
    }
}
