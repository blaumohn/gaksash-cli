<?php

declare(strict_types=1);

namespace Tests\Consumer;

use ConsumerTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Vorbereitung des Preview-Laufs im Verbraucher-Projekt: das Skript
 * bin/content-vorbereiten des installierten Pakets, wie es der
 * Container ausführt, nur ohne Docker und mit PIPELINE=dev. Das
 * Projekt ist ein Git-Repo (das Skript klont es), hat Inhalt (kein
 * Upload nötig) und kein composer-Skript install:ci.
 */
final class ConsumerCiPrepareTest extends ConsumerTestCase
{
    private const SCRIPT = 'vendor/' . self::PACKAGE
        . '/bin/content-vorbereiten';

    public function testPrepareOfInstalledPackageIsGreen(): void
    {
        $this->prepareProject();
        $manifest = $this->readJson($this->consumer . '/composer.json');
        self::assertArrayNotHasKey(
            'install:ci',
            $manifest['scripts'] ?? []
        );

        $run = $this->runPrepare();

        $output = $this->outputOf($run);
        self::assertSame(0, $run->getExitCode(), $output);
        foreach (
            [
                'Abhängigkeiten installieren',
                'Setup (dev)',
                'Content-Pfad',
            ] as $step
        ) {
            self::assertStringContainsString(
                "OK: {$step}",
                $output
            );
        }
        self::assertStringNotContainsString(
            'Content hochladen',
            $output
        );
    }

    /** Projekt mit Testvorlage und Paket als Git-Repo. */
    private function prepareProject(): void
    {
        $this->createConsumer($this->repoComposerData(), true);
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

    /**
     * Das Skript des Pakets im Projekt, mit eigenem Arbeitsordner.
     * Umgebung des umgebenden Laufs fällt weg.
     */
    private function runPrepare(): Process
    {
        $work = $this->base . '/arbeit';
        mkdir($work);
        return $this->runProcess(
            ['bash', self::SCRIPT],
            $this->consumer,
            [
                'PIPELINE' => 'dev',
                'CI_WORK_BASE' => $work,
                'CI_WORK_REPO_DIR' => false,
                'CI_CONTENT_PATH' => false,
                'PIPELINE_RUN_ID' => false,
                'GITHUB_STEP_SUMMARY' => false,
                ...$this->offlineEnv(),
            ]
        );
    }
}
