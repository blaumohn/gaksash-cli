<?php

declare(strict_types=1);

namespace Tests\Consumer;

use ConsumerTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Dev-Lauf der CI im Verbraucher-Projekt: das Skript bin/ci des
 * installierten Pakets, wie es der Container ausführt, nur ohne Docker.
 * Das Projekt ist ein Git-Repo (bin/ci klont es), die Vorlage hat
 * fixtures/ und das Projekt ein composer-Skript test.
 */
final class ConsumerCiDevTest extends ConsumerTestCase
{
    private const SCRIPT = 'vendor/' . self::PACKAGE . '/bin/ci';
    private const TEST_MARKER = 'PROJEKT-TEST-LIEF';

    public function testDevRunOfInstalledPackageIsGreen(): void
    {
        $this->prepareProject();

        $run = $this->runCi();

        $output = $this->outputOf($run);
        self::assertSame(0, $run->getExitCode(), $output);
        foreach (
            [
                'Abhängigkeiten installieren',
                'Setup (dev)',
                'Build (dev)',
                'Tests Projekt',
                'HTTP-Smoke lokal',
                'Link-Check lokal',
            ] as $step
        ) {
            self::assertStringContainsString(
                "OK: {$step}",
                $output
            );
        }
        self::assertStringContainsString(self::TEST_MARKER, $output);
    }

    public function testSuiteOfPackageDoesNotRun(): void
    {
        $this->prepareProject();

        $run = $this->runCi();

        $output = $this->outputOf($run);
        self::assertSame(0, $run->getExitCode(), $output);
        foreach (
            [
                'Grenzprüfung',
                'Tests Gerüst',
                'Tests Vorlagen',
                'Verbraucher-Test',
                'QA-Tooling-Selbsttest',
            ] as $step
        ) {
            self::assertStringNotContainsString($step, $output);
        }
    }

    public function testRelativePathRepositoryFromWorkCopy(): void
    {
        $this->prepareProject('../paket');
        $copy = $this->base . '/kopie';

        $run = $this->runCi($copy);

        $output = $this->outputOf($run);
        self::assertSame(0, $run->getExitCode(), $output);
        self::assertStringContainsString(
            'OK: HTTP-Smoke lokal',
            $output
        );
        // Composer hat das Paket relativ zur Arbeitskopie aufgelöst.
        $installed = $copy . '/vendor/' . self::PACKAGE;
        self::assertTrue(is_link($installed), $installed);
        self::assertSame(
            $this->package,
            realpath($installed)
        );
    }

    /**
     * Projekt mit Testvorlage, installiertem Paket und composer-Skript
     * test als Git-Repo; vendor und Erzeugtes bleiben ungetrackt.
     *
     * @param ?string $packageUrl url des path-Repositories des Pakets
     *                            statt des absoluten Pfads
     */
    private function prepareProject(?string $packageUrl = null): void
    {
        $this->createConsumer($this->repoComposerData(), true);
        $manifest = $this->consumer . '/composer.json';
        $data = $this->readJson($manifest);
        if ($packageUrl !== null) {
            $data['repositories'][0]['url'] = $packageUrl;
        }
        $data['scripts'] = [
            'test' => '@php -r "echo \'' . self::TEST_MARKER . '\';"',
        ];
        $this->writeJson($manifest, $data);
        $this->install();
        // setup dev kopiert fixtures/ der Vorlage als Beispielinhalt.
        (new Filesystem())->mirror(
            $this->repoRoot() . '/tests/instanz/inhalt',
            $this->consumer . '/' . self::TEMPLATE_PATH . '/fixtures'
        );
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
     * Umgebung des umgebenden Laufs (etwa bin/ci, das diesen Test
     * startet) fällt weg.
     *
     * @param ?string $workCopy Ort der Arbeitskopie (CI_WORK_REPO_DIR,
     *                          im Container der Pfad der Projektwurzel)
     */
    private function runCi(?string $workCopy = null): Process
    {
        $work = $this->base . '/arbeit';
        mkdir($work);
        return $this->runProcess(
            ['bash', self::SCRIPT],
            $this->consumer,
            [
                'PIPELINE' => 'dev',
                'CI_WORK_BASE' => $work,
                'CI_WORK_REPO_DIR' => $workCopy ?? false,
                'PYTEST_ADDOPTS' => false,
                'PIPELINE_RUN_ID' => false,
                'GITHUB_STEP_SUMMARY' => false,
                ...$this->offlineEnv(),
            ]
        );
    }
}
