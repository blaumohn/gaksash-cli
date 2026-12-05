<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;

/**
 * Pipeline-Werte beim Verbraucher: Das Paket liefert Manifest und
 * Standardwerte, die Werte der Site stehen im Projekt unter
 * pipeline-config/<pipeline>.yaml, Geheimnisse unter .local/.
 */
final class ConsumerConfigTest extends ConsumerTestCase
{
    /** Werte ohne Standard, die tests/instanz/dev.yaml nennt. */
    private const INSTANCE_VALUES = [
        'TEMPLATE_PATH' => self::TEMPLATE_PATH,
        'SITE_NAME' => 'Testinstanz',
        'CONTENT_PATH' => self::CONTENT_PATH,
        'CONTENT_LANGS' => 'de,en',
    ];
    /** Standardwerte des Manifests. */
    private const DEFAULTS = [
        'CAPTCHA_TTL_SECONDS' => '600',
        'CAPTCHA_MAX_GET' => '10',
        'CONTACT_MAX_POST' => '5',
        'RATE_LIMIT_WINDOW_SECONDS' => '600',
    ];

    public function testValuesComeFromProjectAndPackageDefaults(): void
    {
        $this->createConsumer($this->repoComposerData(), false);
        $this->install();
        $pipelineFile = $this->consumer . '/' . self::PIPELINE_FILE;

        $build = $this->show('build');
        self::assertSame(['- ' . $pipelineFile], $build['files']);
        $this->assertValues(self::INSTANCE_VALUES, $build['values']);

        $runtime = $this->show('runtime');
        $this->assertValues(self::DEFAULTS, $runtime['values']);

        $this->assertProjectOverridesDefault($pipelineFile);
        $this->assertLocalOverridesPipelineFile($pipelineFile);
        $this->assertBuildFailsWithoutValues($pipelineFile);
    }

    /** Ein Wert in pipeline-config/dev.yaml gilt statt des Standards. */
    private function assertProjectOverridesDefault(string $file): void
    {
        file_put_contents(
            $file,
            "captcha:\n  CAPTCHA_MAX_GET: 7\n",
            FILE_APPEND
        );

        $runtime = $this->show('runtime');

        $this->assertValues(
            ['CAPTCHA_MAX_GET' => '7'] + self::DEFAULTS,
            $runtime['values']
        );
    }

    private function assertLocalOverridesPipelineFile(string $file): void
    {
        $local = $this->consumer . '/.local/dev.yaml';
        (new Filesystem())->dumpFile(
            $local,
            "site:\n  SITE_NAME: Lokal\n"
        );

        $build = $this->show('build');

        self::assertSame(
            ['- ' . $file, '- ' . $local],
            $build['files']
        );
        $this->assertValues(
            ['SITE_NAME' => 'Lokal'] + self::INSTANCE_VALUES,
            $build['values']
        );
    }

    /**
     * Ohne pipeline-config/dev.yaml und .local/dev.yaml bricht build
     * ab und nennt die fehlenden Werte, nicht aber die Standardwerte.
     */
    private function assertBuildFailsWithoutValues(string $file): void
    {
        $fs = new Filesystem();
        $fs->remove([$file, $this->consumer . '/.local/dev.yaml']);

        $build = $this->vendorCli(['build', 'dev'], $this->consumer);

        self::assertNotSame(0, $build->getExitCode());
        $output = $this->outputOf($build);
        foreach (array_keys(self::INSTANCE_VALUES) as $key) {
            self::assertStringContainsString(
                'Fehlende Pflicht-Variable: ' . $key,
                $output
            );
        }
        foreach (array_keys(self::DEFAULTS) as $key) {
            self::assertStringNotContainsString($key, $output);
        }
    }

    /**
     * Ausgabe von config dev show.
     *
     * @return array{files: list<string>, values: array<string, string>}
     */
    private function show(string $phase): array
    {
        $show = $this->vendorCli(
            ['config', 'dev', 'show', '--phase', $phase],
            $this->consumer
        );
        $output = $this->outputOf($show);
        self::assertSame(0, $show->getExitCode(), $output);
        $section = '';
        $result = ['files' => [], 'values' => []];
        foreach (explode("\n", trim($show->getOutput())) as $line) {
            if ($line === 'Config-Dateien:' || $line === 'Werte:') {
                $section = $line;
                continue;
            }
            if ($section === 'Config-Dateien:') {
                $result['files'][] = $line;
            }
            if ($section === 'Werte:') {
                [$key, $value] = explode('=', $line, 2);
                $result['values'][$key] = $value;
            }
        }
        return $result;
    }

    /**
     * @param array<string, string> $expected
     * @param array<string, string> $actual
     */
    private function assertValues(array $expected, array $actual): void
    {
        ksort($expected);
        $subset = array_intersect_key($actual, $expected);
        ksort($subset);
        self::assertSame($expected, $subset);
    }
}
