<?php

declare(strict_types=1);

use App\Cli\Command\BasePipelineCommand;
use App\Cli\ConfigValues;
use Vorlage\Karriere\Site\ErrorRenderer;
use Vorlage\Karriere\Site\LangSelectRenderer;
use Vorlage\Karriere\Site\SiteFooterRenderer;
use Vorlage\Karriere\Site\SiteHeaderRenderer;
use App\Http\Security\IpHashService;
use App\Http\Security\IpSaltService;
use App\Http\Runtime\RuntimeAtomicWriter;
use App\Http\Runtime\RuntimeLockRunner;
use App\Http\Storage\FileStorage;
use PipelineConfigSpec\PipelineConfig;
use App\Http\AppBuilder;
use App\Http\ConfigCompiled;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Symfony\Component\Console\Output\NullOutput;

abstract class FeatureTestCase extends TestCase
{
    /** Vorlagenwahl der versionierten Pipeline-Dateien. */
    protected const TEMPLATE_PATH = 'vorlagen/karriere';
    /** Ordner der <pipeline>.yaml der Instanz im Test-Root. */
    protected const PIPELINE_DIR = BasePipelineCommand::INSTANCE_CONFIG_DIR;

    protected string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTestRoot();
        $this->copyDir(
            $this->configSourceDir(),
            $this->root . '/src/resources/pipeline-config'
        );
        $this->copyDir(
            $this->projectRoot() . '/' . self::PIPELINE_DIR,
            $this->root . '/' . self::PIPELINE_DIR
        );
        $this->copyTemplate(['fixtures']);
        $this->copyDir(
            $this->projectTemplateRoot() . '/fixtures/site',
            $this->templateRoot() . '/fixtures/site'
        );
        $schemas = [
            'build-plan.schema.json',
            'site.schema.json',
            'contact-form.schema.json',
            'contact-messages.schema.json',
        ];
        foreach ($schemas as $schema) {
            $rel = '/src/resources/schemas/' . $schema;
            $this->copyFile(
                $this->projectRoot() . $rel,
                $this->root . $rel
            );
        }
        $this->copyDir(
            $this->projectRoot() . '/src/resources/assets',
            $this->root . '/src/resources/assets'
        );
        $this->ensureDirs([
            $this->root . '/var/tmp/captcha',
            $this->root . '/var/tmp/ratelimit',
            $this->root . '/var/cache/html',
            $this->root . '/var/state/tokens',
            $this->root . '/var/config',
            $this->root . '/var/state/locks',
        ]);
        $this->compileConfig();
        $this->generateSiteFragments();
    }

    private function generateSiteFragments(): void
    {
        $config = new ConfigValues([
            'CONTENT_LANGS' => 'de,es',
            'APP_BASE_PATH' => '/',
            'CONTENT_PATH' => self::TEMPLATE_PATH . '/fixtures',
            'TEMPLATE_PATH' => self::TEMPLATE_PATH,
            'SITE_NAME' => 'Alex B.',
        ]);
        $output = new NullOutput();
        $template = $this->templateRoot();
        (new LangSelectRenderer($config, $this->root, $template))
            ->render($output);
        (new SiteHeaderRenderer($config, $this->root, $template))
            ->render($output);
        (new SiteFooterRenderer($config, $this->root, $template))
            ->render($output);
        (new ErrorRenderer($config, $this->root, $template))
            ->render($output);
    }

    /**
     * Prüft die Fehlerseite ohne erkannte Sprache: html mit lang="mul", je
     * Sprache ein section mit lang, h1 und p in dieser Reihenfolge.
     * Mit $template steht sie im Grundgerüst der Karriere-Vorlage,
     * sonst ist es die Minimalseite des Gerüsts.
     *
     * @param list<string> $langs
     */
    protected function assertAllLangsErrorPage(
        \Psr\Http\Message\ResponseInterface $response,
        int $status,
        array $langs,
        string $titleKey,
        string $messageKey,
        bool $template
    ): \DOMXPath {
        self::assertSame($status, $response->getStatusCode());
        $xpath = $this->htmlXpath((string) $response->getBody());
        $html = $xpath->query('/html')->item(0);
        self::assertInstanceOf(\DOMElement::class, $html);
        self::assertSame('mul', $html->getAttribute('lang'));
        $this->assertTemplateShell($xpath, $template, count($langs));

        $titles = [];
        $sections = $xpath->query('//section');
        self::assertSame(count($langs), $sections->length);
        foreach ($langs as $i => $lang) {
            $section = $sections->item($i);
            self::assertInstanceOf(\DOMElement::class, $section);
            self::assertSame($lang, $section->getAttribute('lang'));
            $title = \App\Http\Lang\ErrorTexts::text($titleKey, $lang);
            $titles[] = $title;
            self::assertSame(
                $title,
                $this->childText($xpath, 'h1', $section)
            );
            self::assertSame(
                \App\Http\Lang\ErrorTexts::text($messageKey, $lang),
                $this->childText($xpath, 'p', $section)
            );
        }
        self::assertSame(
            implode(' / ', $titles),
            $this->childText($xpath, '//title', $html)
        );
        return $xpath;
    }

    private function htmlXpath(string $body): \DOMXPath
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $body);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new \DOMXPath($doc);
    }

    /** Grundgerüst der Vorlage: site-shell mit main und Stylesheet. */
    private function assertTemplateShell(
        \DOMXPath $xpath,
        bool $template,
        int $blocks
    ): void {
        $shell = '//div[@class="site-shell"]/main[@class="site-main"]';
        $css = '//head/link[@rel="stylesheet"]'
            . '[substring(@href, string-length(@href) - 11)'
            . ' = "css/site.css"]';
        $expected = $template ? 1 : 0;
        self::assertSame(
            $expected,
            $xpath->query($shell)->length,
            'Grundgerüst der Vorlage'
        );
        self::assertSame($expected, $xpath->query($css)->length);
        self::assertSame(
            $expected * $blocks,
            $xpath->query($shell . '//section[@lang]')->length
        );
    }

    private function childText(
        \DOMXPath $xpath,
        string $query,
        \DOMNode $context
    ): string {
        $node = $xpath->query($query, $context)->item(0);
        return trim($node?->textContent ?? '');
    }

    protected function tearDown(): void
    {
        $this->removeDir(dirname($this->root));
    }

    protected function app(): App
    {
        $config = new ConfigCompiled($this->root);
        return AppBuilder::build($config, $this->root, dirname($this->root));
    }

    protected function projectRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    protected function projectTemplateRoot(): string
    {
        return $this->projectRoot() . '/' . self::TEMPLATE_PATH;
    }

    protected function templateRoot(): string
    {
        return $this->root . '/' . self::TEMPLATE_PATH;
    }

    /**
     * Kopiert die mitgelieferte Vorlage in den Test-Root, ohne die
     * genannten Einträge der obersten Ebene.
     *
     * @param list<string> $exclude
     */
    protected function copyTemplate(array $exclude = []): void
    {
        $source = $this->projectTemplateRoot();
        foreach (scandir($source) ?: [] as $item) {
            $skip = array_merge(['.', '..'], $exclude);
            if (in_array($item, $skip, true)) {
                continue;
            }
            $path = $source . '/' . $item;
            $target = $this->templateRoot() . '/' . $item;
            is_dir($path)
                ? $this->copyDir($path, $target)
                : $this->copyFile($path, $target);
        }
    }

    protected function ipHashFor(string $ip): string
    {
        $ipSaltService = $this->buildIpSaltService();
        $salt = $ipSaltService->resolveSalt();
        $ipHashService = new IpHashService($salt);
        return $ipHashService->hashIp($ip);
    }

    protected function buildTokenService(): \App\Http\Security\TokenService
    {
        $storage = new FileStorage();
        $lockRunner = new RuntimeLockRunner($this->root . '/var/state/locks');
        $writer = new RuntimeAtomicWriter();
        return new \App\Http\Security\TokenService(
            $storage,
            $lockRunner,
            $writer,
            $this->root . '/var/state/tokens'
        );
    }

    protected function buildCaptchaService(): \App\Http\Captcha\CaptchaService
    {
        $storage = new FileStorage();
        $lockRunner = new RuntimeLockRunner($this->root . '/var/state/locks');
        $writer = new RuntimeAtomicWriter();
        return new \App\Http\Captcha\CaptchaService(
            $storage,
            $lockRunner,
            $writer,
            $this->root . '/var/tmp/captcha',
            600
        );
    }

    private function configSourceDir(): string
    {
        return $this->projectRoot() . '/src/resources/pipeline-config';
    }

    private function createTestRoot(): string
    {
        $suffix = '/php-mvp-app-' . bin2hex(random_bytes(6));
        $baseDir = sys_get_temp_dir();
        $base = $baseDir . $suffix;
        if (@mkdir($base . '/app', 0775, true)) {
            return $base . '/app';
        }

        $fallback = $this->projectRoot() . '/var/tmp';
        $base = $fallback . $suffix;
        if (@mkdir($base . '/app', 0775, true)) {
            return $base . '/app';
        }

        throw new RuntimeException('Konnte Test-Verzeichnis nicht anlegen: ' . $base . '/app');
    }

    private function ensureDirs(array $dirs): void
    {
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }
    }

    private function compileConfig(): void
    {
        $this->pipelineConfig()->compile('dev', 'runtime');
    }

    /** Manifest wie im Paket, <pipeline>.yaml und .local im Test-Root. */
    protected function pipelineConfig(): PipelineConfig
    {
        return new PipelineConfig(
            $this->root,
            'src/resources/pipeline-config',
            self::PIPELINE_DIR
        );
    }

    /** Versionierte Pipeline-Datei im Test-Root. */
    protected function pipelineFile(string $pipeline): string
    {
        return $this->root . '/' . self::PIPELINE_DIR . '/' . $pipeline . '.yaml';
    }

    private function buildIpSaltService(): IpSaltService
    {
        $storage = new FileStorage();
        $lockRunner = new RuntimeLockRunner($this->root . '/var/state/locks');
        $writer = new RuntimeAtomicWriter();
        return new IpSaltService(
            $storage,
            $lockRunner,
            $writer,
            $this->root . '/var/state',
            $this->root . '/var/tmp/captcha',
            $this->root . '/var/tmp/ratelimit'
        );
    }

    protected function copyDir(string $source, string $dest): void
    {
        if (!is_dir($dest)) {
            mkdir($dest, 0775, true);
        }

        $items = scandir($source);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $srcPath = $source . DIRECTORY_SEPARATOR . $item;
            $destPath = $dest . DIRECTORY_SEPARATOR . $item;

            if (is_dir($srcPath)) {
                $this->copyDir($srcPath, $destPath);
            } else {
                copy($srcPath, $destPath);
            }
        }
    }

    protected function copyFile(string $source, string $dest): void
    {
        $dir = dirname($dest);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        copy($source, $dest);
    }

    protected function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
