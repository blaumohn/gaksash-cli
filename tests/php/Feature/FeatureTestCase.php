<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use App\Testing\FeatureTestCase as PackageFeatureTestCase;
use Symfony\Component\Console\Output\NullOutput;
use Testvorlage\SeitenRenderer;

require_once dirname(__DIR__, 2) . '/vorlage/autoload.php';

/**
 * Gerüst-Tests an der Testvorlage (tests/vorlage) mit Inhalten und
 * Werten der Testinstanz (tests/instanz): Vorlage unter vorlage/,
 * Inhalte unter inhalt/ und pipeline-config/dev.yaml der Instanz im
 * Test-Root.
 */
abstract class FeatureTestCase extends PackageFeatureTestCase
{
    /** Vorlagenwahl der Pipeline-Datei der Testinstanz. */
    protected const TEMPLATE_PATH = 'vorlage';
    /** Inhaltsordner der Testinstanz im Test-Root. */
    protected const CONTENT_PATH = 'inhalt';

    protected function templatePath(): string
    {
        return self::TEMPLATE_PATH;
    }

    protected function templateSource(): string
    {
        return $this->testsRoot() . '/vorlage';
    }

    /** Ordner tests/ des Repos: Testvorlage und Testinstanz. */
    protected function testsRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Vorlage, Inhalte und Pipeline-Datei dev der Testinstanz; die
     * Pipeline-Datei dev der Instanz ersetzt die des Repos.
     */
    protected function installTemplate(): void
    {
        $this->copyTemplate();
        $instance = $this->testsRoot() . '/instanz';
        $this->copyDir(
            $instance . '/inhalt',
            $this->root . '/' . self::CONTENT_PATH
        );
        $this->copyFile(
            $instance . '/dev.yaml',
            $this->pipelineFile('dev')
        );
        // Befehle der Vorlage laden vendor/autoload.php der Wurzel.
        symlink($this->projectRoot() . '/vendor', $this->vendorLink());
    }

    /** Verknüpfung zuerst lösen: removeDir folgt ihr sonst. */
    protected function tearDown(): void
    {
        if (is_link($this->vendorLink())) {
            unlink($this->vendorLink());
        }
        parent::tearDown();
    }

    private function vendorLink(): string
    {
        return $this->root . '/vendor';
    }

    protected function prepareTemplate(): void
    {
        (new SeitenRenderer(
            $this->templateConfig(),
            $this->root,
            $this->templateRoot()
        ))->render(new NullOutput());
    }

    /** Werte der Testinstanz, mit denen die Vorlage rendert. */
    protected function templateConfig(): ConfigValues
    {
        return new ConfigValues([
            'CONTENT_LANGS' => 'de,en',
            'APP_BASE_PATH' => '/',
            'CONTENT_PATH' => self::CONTENT_PATH,
            'TEMPLATE_PATH' => self::TEMPLATE_PATH,
            'SITE_NAME' => 'Testinstanz',
        ]);
    }

    /** Grundgerüst der Testvorlage: main im body, Abschnitte darin. */
    protected function assertTemplateShell(
        \DOMXPath $xpath,
        bool $template,
        int $blocks
    ): void {
        $expected = $template ? 1 : 0;
        self::assertSame(
            $expected,
            $xpath->query('/html/body/main')->length,
            'Grundgerüst der Vorlage'
        );
        self::assertSame(
            $expected * $blocks,
            $xpath->query('/html/body/main/section[@lang]')->length
        );
    }
}
