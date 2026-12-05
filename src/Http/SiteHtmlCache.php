<?php

namespace App\Http;

use App\Http\Storage\FileStorage;
use Symfony\Component\Filesystem\Path;

final class SiteHtmlCache
{
    private FileStorage $storage;
    private string $cacheDir;

    public function __construct(FileStorage $storage, string $cacheDir)
    {
        $this->storage = $storage;
        $this->cacheDir = $cacheDir;
        $this->storage->ensureDir($this->cacheDir);
    }

    public function getPageHtml(string $relativePath): ?string
    {
        return $this->storage->readText($this->pagePath($relativePath));
    }

    /** Schreibt ein Artefakt; Pfadprüfung wie getPageHtml. */
    public function savePageHtml(string $relativePath, string $html): void
    {
        $this->storage->writeText($this->pagePath($relativePath), $html);
    }

    /**
     * Relativer Artefaktpfad im Cache: kein Segment gleich .. (getrennt
     * an / und \) und nicht absolut. Punkte im Namen (a..b, max.) sind
     * erlaubt.
     */
    private function pagePath(string $relativePath): string
    {
        $path = Path::normalize($relativePath);
        if (
            in_array('..', preg_split('#[/\\\\]#', $path) ?: [], true)
            || Path::isAbsolute($path)
            || preg_match('/^[A-Za-z]:/', $path)
        ) {
            throw new \InvalidArgumentException(
                "Ungültiger Artefaktpfad: {$relativePath}"
            );
        }
        return Path::join($this->cacheDir, $path);
    }

    public function saveHeaderFragmentForLang(string $lang, string $html): void
    {
        $this->storage->writeText($this->headerFragmentPath($lang), $html);
    }

    public function getHeaderFragmentForLang(string $lang): ?string
    {
        return $this->storage->readText($this->headerFragmentPath($lang));
    }

    public function saveFooterFragmentForLang(string $lang, string $html): void
    {
        $this->storage->writeText($this->footerFragmentPath($lang), $html);
    }

    public function getFooterFragmentForLang(string $lang): ?string
    {
        return $this->storage->readText($this->footerFragmentPath($lang));
    }

    public function saveLangSelectMessage(string $html): void
    {
        $this->storage->writeText($this->langSelectMessagePath(), $html);
    }

    public function getLangSelectMessage(): ?string
    {
        return $this->storage->readText($this->langSelectMessagePath());
    }

    public function saveLangSelectTitle(string $title): void
    {
        $this->storage->writeText($this->langSelectTitlePath(), $title);
    }

    public function getLangSelectTitle(): ?string
    {
        return $this->storage->readText($this->langSelectTitlePath());
    }

    public function saveErrorFragmentForLang(string $key, string $lang, string $html): void
    {
        $this->storage->writeText($this->errorFragmentPath($key, $lang), $html);
    }

    public function getErrorFragmentForLang(string $key, string $lang): ?string
    {
        return $this->storage->readText($this->errorFragmentPath($key, $lang));
    }

    private function langSelectMessagePath(): string
    {
        return Path::join($this->cacheDir, 'lang-select-message.html');
    }

    private function langSelectTitlePath(): string
    {
        return Path::join($this->cacheDir, 'lang-select-title.txt');
    }

    private function errorFragmentPath(string $key, string $lang): string
    {
        return Path::join($this->cacheDir, 'error-' . $key . '.' . $this->langSuffix($lang) . '.html');
    }

    private function footerFragmentPath(string $lang): string
    {
        return Path::join($this->cacheDir, 'site-footer.' . $this->langSuffix($lang) . '.html');
    }

    private function headerFragmentPath(string $lang): string
    {
        return Path::join($this->cacheDir, 'site-header.' . $this->langSuffix($lang) . '.html');
    }

    private function langSuffix(string $lang): string
    {
        $normalized = strtolower(trim($lang));
        $normalized = preg_replace('/[^a-z0-9_-]+/', '-', $normalized);
        return trim((string) $normalized, '-');
    }
}
