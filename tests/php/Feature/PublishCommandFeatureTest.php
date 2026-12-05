<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\PublishCommand;
use PipelineConfigSpec\PipelineConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * publish kompiliert nach dem Build die Runtime-Konfiguration, bevor
 * scripts/publish.py läuft, und reicht die public-Ziele des Build-Plans
 * als Argumente weiter. Ein Ersatz für .venv/bin/python hält fest,
 * welche var/config/config.json publish.py vorfindet und mit welchen
 * Argumenten es läuft.
 */
final class PublishCommandFeatureTest extends FeatureTestCase
{
    private const SEEN = '/var/tmp/publish-sah-config.json';
    private const ARGS = '/var/tmp/publish-args.txt';
    private const PUBLIC_FIXTURE = 'tests/php/Feature/fixtures/'
        . 'command-builder/write-public.php';

    public function testPublishCompilesRuntimeConfigBeforeScript(): void
    {
        $this->writeCompiledConfigValue('CAPTCHA_MAX_GET', 'stale');
        $this->writeFakePython();
        $this->prepareContentRoot('inhalt');

        $tester = new CommandTester(
            new PublishCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline'    => 'dev',
            '--overrides' => json_encode(['CONTENT_PATH' => 'inhalt']),
        ]);

        $configured = (new PipelineConfig(
            $this->root,
            'src/resources/pipeline-config'
        ))->values('dev', 'runtime');

        self::assertSame(0, $exitCode, $tester->getDisplay());
        self::assertFileExists($this->root . self::SEEN);
        $seen = json_decode(
            (string) file_get_contents($this->root . self::SEEN),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        self::assertSame(
            $configured['CAPTCHA_MAX_GET'],
            $seen['values']['CAPTCHA_MAX_GET']
        );
    }

    public function testPublishCompilesMissingRuntimeConfig(): void
    {
        unlink($this->root . '/var/config/config.json');
        $this->writeFakePython();
        $this->prepareContentRoot('inhalt');

        $tester = new CommandTester(
            new PublishCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline'    => 'dev',
            '--overrides' => json_encode(['CONTENT_PATH' => 'inhalt']),
        ]);

        self::assertSame(0, $exitCode, $tester->getDisplay());
        self::assertFileExists($this->root . self::SEEN);
    }

    public function testPublishPassesPublicTargetsInPlanOrder(): void
    {
        $this->appendPublicCommand(['favicon.svg', 'assets/']);
        $this->writeFakePython();
        $this->prepareContentRoot('inhalt');

        [$exitCode, $display] = $this->runPublish();

        self::assertSame(0, $exitCode, $display);
        $args = $this->scriptArgs();
        self::assertStringEndsWith('scripts/publish.py', $args[0]);
        self::assertSame(['favicon.svg', 'assets'], array_slice($args, 1));
        self::assertFileExists($this->root . '/public/favicon.svg');
        self::assertFileExists($this->root . '/public/assets/app.css');
    }

    public function testPublishWithoutPublicTargetsPassesNoTargets(): void
    {
        $this->writeFakePython();
        $this->prepareContentRoot('inhalt');

        [$exitCode, $display] = $this->runPublish();

        self::assertSame(0, $exitCode, $display);
        self::assertSame([], array_slice($this->scriptArgs(), 1));
    }

    public function testPublishFailsWithoutPlanAndSkipsScript(): void
    {
        unlink($this->planPath());
        $this->writeFakePython();
        $this->prepareContentRoot('inhalt');

        [$exitCode, $display] = $this->runPublish();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        self::assertStringContainsString('Build-Plan fehlt', $display);
        self::assertFileDoesNotExist($this->root . self::ARGS);
    }

    public function testPublishFailsForInvalidPlanAndSkipsScript(): void
    {
        file_put_contents($this->planPath(), "other: []\n");
        $this->writeFakePython();
        $this->prepareContentRoot('inhalt');

        [$exitCode, $display] = $this->runPublish();

        self::assertSame(Command::FAILURE, $exitCode, $display);
        self::assertStringContainsString('Build-Plan ungültig', $display);
        self::assertFileDoesNotExist($this->root . self::ARGS);
    }

    /** @return array{int, string} */
    private function runPublish(): array
    {
        $tester = new CommandTester(
            new PublishCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline'    => 'dev',
            '--overrides' => json_encode(['CONTENT_PATH' => 'inhalt']),
        ]);
        return [$exitCode, $tester->getDisplay()];
    }

    /** @return list<string> Argumente des Ersatz-Pythons */
    private function scriptArgs(): array
    {
        self::assertFileExists($this->root . self::ARGS);
        $lines = file(
            $this->root . self::ARGS,
            FILE_IGNORE_NEW_LINES
        );
        return $lines === false ? [] : $lines;
    }

    private function planPath(): string
    {
        return $this->templateRoot() . '/build/build-plan.yaml';
    }

    /**
     * Hängt an den Plan der Vorlage einen Befehl mit public-Zielen an;
     * das Programm schreibt außerdem nicht erklärte Dateien.
     *
     * @param list<string> $public
     */
    private function appendPublicCommand(array $public): void
    {
        $this->copyFile(
            $this->projectRoot() . '/' . self::PUBLIC_FIXTURE,
            $this->root . '/' . self::PUBLIC_FIXTURE
        );
        $lines = [
            '  - command:',
            '      argv: ' . json_encode(
                [PHP_BINARY, self::PUBLIC_FIXTURE, 'ok'],
                JSON_UNESCAPED_SLASHES
            ),
            '      outputs: ["public-fixture/env.txt"]',
            '      public: ' . json_encode($public, JSON_UNESCAPED_SLASHES),
        ];
        file_put_contents(
            $this->planPath(),
            implode("\n", $lines) . "\n",
            FILE_APPEND
        );
    }

    /** Inhalte aus den Fixtures der Vorlage, wie im Build-Test. */
    private function prepareContentRoot(string $name): void
    {
        $fixtures = $this->projectRoot() . '/vorlagen/karriere/fixtures';
        $root = $this->root . '/' . $name;
        $files = [
            'lebenslauf/daten-demo.yaml',
            'lebenslauf/kontaktdaten.yaml',
            'home/home.yaml',
            'site/site.yaml',
        ];
        foreach ($files as $file) {
            if (!is_dir(dirname($root . '/' . $file))) {
                mkdir(dirname($root . '/' . $file), 0775, true);
            }
            copy($fixtures . '/' . $file, $root . '/' . $file);
        }
        mkdir($root . '/blog', 0775, true);
        $contact = '/vorlagen/karriere/contact/contact.yaml';
        if (!is_dir(dirname($this->root . $contact))) {
            mkdir(dirname($this->root . $contact), 0775, true);
        }
        copy($this->projectRoot() . $contact, $this->root . $contact);
    }

    /**
     * Ersatz-Python: kopiert die vorgefundene Konfiguration und hält
     * seine Argumente fest (eines je Zeile, zuerst das Skript).
     */
    private function writeFakePython(): void
    {
        $python = $this->root . '/.venv/bin/python';
        mkdir(dirname($python), 0775, true);
        file_put_contents(
            $python,
            "#!/bin/sh\n"
            . "printf '%s\\n' \"\$@\" > ." . self::ARGS . " || exit 4\n"
            . "cp var/config/config.json ." . self::SEEN . " || exit 3\n"
        );
        chmod($python, 0755);
    }

    private function writeCompiledConfigValue(string $key, mixed $value): void
    {
        $path = $this->root . '/var/config/config.json';
        $payload = json_decode(
            (string) file_get_contents($path),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $payload['values'][$key] = $value;
        file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
