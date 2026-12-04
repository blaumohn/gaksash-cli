<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Cli\Command\PublishCommand;
use PipelineConfigSpec\PipelineConfig;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * publish kompiliert nach dem Build die Runtime-Konfiguration, bevor
 * scripts/publish.py läuft. Ein Ersatz für .venv/bin/python hält fest,
 * welche var/config/config.json publish.py vorfindet.
 */
final class PublishCommandFeatureTest extends FeatureTestCase
{
    private const SEEN = '/var/tmp/publish-sah-config.json';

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

    /** Ersatz-Python: kopiert die vorgefundene Konfiguration. */
    private function writeFakePython(): void
    {
        $python = $this->root . '/.venv/bin/python';
        mkdir(dirname($python), 0775, true);
        file_put_contents(
            $python,
            "#!/bin/sh\n"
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
