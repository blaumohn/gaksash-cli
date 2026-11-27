<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;
use Vorlage\Karriere\Site\SiteHeaderRenderer;

/**
 * Die Kopfzeile der Karriere-Vorlage zeigt SITE_NAME aus der
 * Konfiguration, nicht name_kurz aus dem Inhalt.
 */
final class SiteHeaderRendererTest extends TestCase
{
    private const SITE_NAME = 'Schuh-Studio Probe';
    private const CACHE = '/var/cache/html';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/site-header-'
            . bin2hex(random_bytes(6));
        mkdir($this->root . self::CACHE, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testHeaderShowsSiteNameInsteadOfNameKurz(): void
    {
        $nameKurz = $this->fixtureNameKurz();
        self::assertNotSame(self::SITE_NAME, $nameKurz);

        $this->renderer($this->config(['SITE_NAME' => self::SITE_NAME]))
            ->render(new NullOutput());

        foreach (['de', 'es'] as $lang) {
            $html = $this->fragment($lang);
            self::assertStringContainsString(
                'class="site-name">' . self::SITE_NAME . '</a>',
                $html
            );
            self::assertStringNotContainsString($nameKurz, $html);
        }
    }

    public function testHeaderFailsWithoutSiteName(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Config-Schlüssel fehlt: SITE_NAME'
        );

        $this->renderer($this->config([]))->render(new NullOutput());
    }

    /** @param array<string, string> $extra */
    private function config(array $extra): ConfigValues
    {
        return new ConfigValues(array_merge([
            'CONTENT_LANGS' => 'de,es',
            'APP_BASE_PATH' => '/',
            'CONTENT_PATH' => $this->templateRoot() . '/fixtures',
            'TEMPLATE_PATH' => 'vorlagen/karriere',
        ], $extra));
    }

    private function renderer(ConfigValues $config): SiteHeaderRenderer
    {
        return new SiteHeaderRenderer(
            $config,
            $this->root,
            $this->templateRoot()
        );
    }

    private function fragment(string $lang): string
    {
        $path = $this->root . self::CACHE
            . '/site-header.' . $lang . '.html';
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    private function fixtureNameKurz(): string
    {
        $site = Yaml::parseFile(
            $this->templateRoot() . '/fixtures/site/site.yaml'
        );
        return (string) $site['name_kurz'];
    }

    private function templateRoot(): string
    {
        return dirname(__DIR__, 2) . '/vorlagen/karriere';
    }
}
