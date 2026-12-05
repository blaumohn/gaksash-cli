<?php

namespace App\Http\Task\Publish;

use App\Http\Runtime\RuntimeAtomicWriter;
use App\Http\Task\QueuedTask;
use App\Http\Task\TaskHandler;
use App\Http\Task\TaskResult;
use Symfony\Component\Filesystem\Path;

/**
 * Task publish: übernimmt den hochgeladenen Inhalt einer Vorlage ohne
 * Deploy. var/tmp/publish/html geht nach var/cache/html,
 * var/tmp/publish/public nach public. Geprüft wird vor dem ersten
 * Schreiben: Im HTML-Staging liegt mindestens eine HTML-Datei, im
 * public-Staging kein Einstieg der App (index.php, .htaccess). Das
 * Staging wird danach geleert, auch nach einem Fehler.
 */
final class PublishTaskHandler implements TaskHandler
{
    public const TYPE = 'publish';

    private const STAGING_PATH = 'var/tmp/publish';
    private const HTML_STAGING = 'html';
    private const PUBLIC_STAGING = 'public';
    private const HTML_TARGET = 'var/cache/html';
    private const PUBLIC_TARGET = 'public';

    /** Einstieg der App unter public/; das Staging darf ihn nicht ersetzen. */
    private const APP_ENTRY_FILES = ['index.php', '.htaccess'];

    public function __construct(
        private readonly RuntimeAtomicWriter $writer,
    ) {}

    /** @return list<string> */
    public function types(): array
    {
        return [self::TYPE];
    }

    public function canHandle(string $type): bool
    {
        return in_array($type, $this->types(), true);
    }

    public function handle(QueuedTask $task, string $appRoot): TaskResult
    {
        $staging = Path::join($appRoot, self::STAGING_PATH);
        try {
            return $this->publish($staging, $appRoot);
        } finally {
            $this->removeDir($staging);
        }
    }

    private function publish(string $staging, string $appRoot): TaskResult
    {
        $htmlStaging = Path::join($staging, self::HTML_STAGING);
        $publicStaging = Path::join($staging, self::PUBLIC_STAGING);
        $htmlFiles = $this->findFiles($htmlStaging);
        $publicFiles = $this->findFiles($publicStaging);
        $this->checkHtml($htmlStaging, $htmlFiles);
        $this->checkPublic($publicStaging, $publicFiles);

        $this->copyFiles($htmlStaging, $htmlFiles, Path::join($appRoot, self::HTML_TARGET));
        $this->copyFiles($publicStaging, $publicFiles, Path::join($appRoot, self::PUBLIC_TARGET));
        $html = count($htmlFiles);
        $public = count($publicFiles);
        return TaskResult::ok("Veröffentlicht: {$html} HTML-Datei(en), {$public} public-Datei(en)");
    }

    /** @param list<string> $files */
    private function checkHtml(string $staging, array $files): void
    {
        foreach ($files as $file) {
            if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'html') {
                return;
            }
        }
        throw new \RuntimeException("Keine HTML-Dateien in: {$staging}");
    }

    /** @param list<string> $files */
    private function checkPublic(string $staging, array $files): void
    {
        foreach ($files as $file) {
            if (in_array(strtolower(basename($file)), self::APP_ENTRY_FILES, true)) {
                throw new \RuntimeException(
                    'public-Staging enthält Einstieg der App: '
                        . $this->relativePath($staging, $file)
                );
            }
        }
    }

    /**
     * @param list<string> $files
     */
    private function copyFiles(string $staging, array $files, string $target): void
    {
        foreach ($files as $file) {
            $content = file_get_contents($file);
            if ($content === false) {
                throw new \RuntimeException("Datei nicht lesbar: {$file}");
            }
            $this->writer->writeText(
                Path::join($target, $this->relativePath($staging, $file)),
                $content,
                0644
            );
        }
    }

    /** @return list<string> */
    private function findFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        return $files;
    }

    private function relativePath(string $base, string $path): string
    {
        $prefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($path, $prefix)) {
            throw new \RuntimeException("Pfad liegt nicht im Staging: {$path}");
        }
        return substr($path, strlen($prefix));
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
                continue;
            }
            @unlink($entry->getPathname());
        }
        @rmdir($dir);
    }
}
