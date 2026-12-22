<?php

declare(strict_types=1);

namespace App\Testing;

use App\Cli\Command\BasePipelineCommand;
use App\Cli\RuntimePackage;
use App\Cli\Setup\ProjectPublicFiles;
use Gaksash\Runtime\Captcha\CaptchaService;
use Gaksash\Runtime\Lang\ErrorTexts;
use Gaksash\Runtime\Security\IpHashService;
use Gaksash\Runtime\Security\IpSaltService;
use Gaksash\Runtime\Security\TokenService;
use Gaksash\Runtime\Runtime\RuntimeAtomicWriter;
use Gaksash\Runtime\Runtime\RuntimeLockRunner;
use Gaksash\Runtime\Storage\FileStorage;
use PipelineConfigSpec\PipelineConfig;
use Gaksash\Runtime\AppBuilder;
use Gaksash\Runtime\ConfigCompiled;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Slim\App;

/**
 * Test-Root mit Manifest, Pipeline-Dateien, Build-Plan-Schema und
 * Assets des Pakets und einer Kopie der Vorlage. Welche Vorlage, legt
 * die Unterklasse fest: Quelle (templateSource) und Ort im Test-Root
 * (templatePath, wie TEMPLATE_PATH).
 */
abstract class FeatureTestCase extends TestCase
{
    /** Ordner der <pipeline>.yaml der Instanz im Test-Root. */
    protected const PIPELINE_DIR =
        BasePipelineCommand::INSTANCE_CONFIG_DIR;
    /** Einträge der Vorlage, die copyTemplate nie kopiert. */
    private const NOT_COPIED = ['.', '..', 'tests'];

    protected string $root;

    /** Vorlagenpfad relativ zum Test-Root, wie TEMPLATE_PATH. */
    abstract protected function templatePath(): string;

    /** Ordner der Vorlage, aus dem der Test-Root kopiert. */
    abstract protected function templateSource(): string;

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
        $this->installTemplate();
        // Schemas der Site und des Kontakt-Moduls liefert das
        // Laufzeit-Paket (runtimeRoot), nicht der Test-Root.
        $rel = '/src/resources/schemas/build-plan.schema.json';
        $this->copyFile(
            $this->projectRoot() . $rel,
            $this->root . $rel
        );
        $this->copyDir(
            $this->projectRoot() . '/src/resources/assets',
            $this->root . '/src/resources/assets'
        );
        // Quelle von public/index.php und .htaccess für build.
        $this->copyDir(
            $this->projectRoot() . '/' . ProjectPublicFiles::SOURCE_DIR,
            $this->root . '/' . ProjectPublicFiles::SOURCE_DIR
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
        $this->prepareTemplate();
    }

    /**
     * Kopiert die Vorlage in den Test-Root: ohne fixtures, nur
     * fixtures/site, falls vorhanden.
     */
    protected function installTemplate(): void
    {
        $this->copyTemplate(['fixtures']);
        $site = $this->projectTemplateRoot() . '/fixtures/site';
        if (is_dir($site)) {
            $this->copyDir(
                $site,
                $this->templateRoot() . '/fixtures/site'
            );
        }
    }

    /** Nach dem Kompilieren, z. B. Fragmente der Vorlage erzeugen. */
    protected function prepareTemplate(): void
    {
    }

    /**
     * Prüft die Fehlerseite ohne erkannte Sprache: html mit
     * lang="mul", je Sprache ein section mit lang, h1 und p in dieser
     * Reihenfolge.
     * Mit $template steht sie im Grundgerüst der Vorlage, sonst ist
     * es die Minimalseite des Gerüsts; das Grundgerüst prüft
     * assertTemplateShell der Unterklasse.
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
            $title = ErrorTexts::text($titleKey, $lang);
            $titles[] = $title;
            self::assertSame(
                $title,
                $this->childText($xpath, 'h1', $section)
            );
            self::assertSame(
                ErrorTexts::text($messageKey, $lang),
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

    /**
     * Grundgerüst der Fehlerseite: Die Unterklasse prüft das Markup
     * ihrer Vorlage ($template) oder dessen Fehlen; das Gerüst kennt
     * kein Markup einer Vorlage.
     */
    protected function assertTemplateShell(
        \DOMXPath $xpath,
        bool $template,
        int $blocks
    ): void {
    }

    private function childText(
        \DOMXPath $xpath,
        string $query,
        \DOMNode $context
    ): string {
        $node = $xpath->query($query, $context)->item(0);
        return trim($node->textContent ?? '');
    }

    protected function tearDown(): void
    {
        $this->removeDir(dirname($this->root));
    }

    protected function app(): App
    {
        $config = new ConfigCompiled($this->root);
        return AppBuilder::build(
            $config,
            $this->root,
            dirname($this->root),
            $this->runtimeRoot()
        );
    }

    /** Wurzel des Laufzeit-Pakets: Schemas der Site, des Kontakts. */
    protected function runtimeRoot(): string
    {
        return RuntimePackage::root();
    }

    /** Wurzel des Pakets: Manifest, Schemas, Assets. */
    protected function projectRoot(): string
    {
        return Package::root();
    }

    protected function projectTemplateRoot(): string
    {
        return $this->templateSource();
    }

    protected function templateRoot(): string
    {
        return $this->root . '/' . $this->templatePath();
    }

    /**
     * Kopiert die Vorlage in den Test-Root, ohne ihre Tests und ohne
     * die genannten Einträge der obersten Ebene.
     *
     * @param list<string> $exclude
     */
    protected function copyTemplate(array $exclude = []): void
    {
        $source = $this->projectTemplateRoot();
        foreach (scandir($source) ?: [] as $item) {
            $skip = array_merge(self::NOT_COPIED, $exclude);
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

    protected function buildTokenService(): TokenService
    {
        $storage = new FileStorage();
        $lockRunner = new RuntimeLockRunner(
            $this->root . '/var/state/locks'
        );
        $writer = new RuntimeAtomicWriter();
        return new TokenService(
            $storage,
            $lockRunner,
            $writer,
            $this->root . '/var/state/tokens'
        );
    }

    protected function buildCaptchaService(): CaptchaService
    {
        $storage = new FileStorage();
        $lockRunner = new RuntimeLockRunner(
            $this->root . '/var/state/locks'
        );
        $writer = new RuntimeAtomicWriter();
        return new CaptchaService(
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

        throw new RuntimeException(
            'Konnte Test-Verzeichnis nicht anlegen: ' . $base . '/app'
        );
    }

    /** @param list<string> $dirs */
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

    /** Manifest wie im Paket; <pipeline>.yaml, .local im Test-Root. */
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
        return $this->root . '/' . self::PIPELINE_DIR . '/'
            . $pipeline . '.yaml';
    }

    private function buildIpSaltService(): IpSaltService
    {
        $storage = new FileStorage();
        $lockRunner = new RuntimeLockRunner(
            $this->root . '/var/state/locks'
        );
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
