<?php

namespace App\Cli\Setup;

use App\Cli\RuntimePackage;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Front-Controller und .htaccess unter public/ des Projekts. Quelle ist
 * src/resources/project-public des Pakets; in index.php steht an der
 * Stelle des Laufzeit-Pakets ein Platzhalter, für den
 * RuntimePackage::NAME eingesetzt wird. Die Dateien gelten als erzeugt:
 * abweichender Inhalt wird ersetzt, gleicher Inhalt bleibt unberührt.
 */
final class ProjectPublicFiles
{
    public const SOURCE_DIR = 'src/resources/project-public';
    public const PLACEHOLDER = '{{RUNTIME_PACKAGE}}';
    /** Dateiname relativ zu public/; true: mit Platzhalter. */
    private const FILES = [
        'index.php' => true,
        '.htaccess' => false,
    ];

    public function __construct(
        private readonly string $packageRoot,
        private readonly string $projectRoot
    ) {
    }

    /**
     * Schreibt beide Dateien, soweit ihr Inhalt abweicht.
     *
     * @return list<string> geschriebene Pfade
     * @throws \RuntimeException bei fehlender Quelle, falschem
     *         Platzhalter oder nicht beschreibbarem Ziel (Meldung nennt
     *         den Pfad)
     */
    public function write(): array
    {
        $contents = $this->contents();
        $dir = $this->targetDir();
        // Auch ohne Änderung: setup und build schreiben danach hierher.
        if (is_dir($dir) && !is_writable($dir)) {
            throw new \RuntimeException(
                'public/ nicht beschreibbar: ' . $dir
            );
        }
        $written = [];
        foreach ($contents as $name => $content) {
            $target = Path::join($dir, $name);
            if (
                is_file($target)
                && file_get_contents($target) === $content
            ) {
                continue;
            }
            $this->dump($target, $content);
            $written[] = $target;
        }
        return $written;
    }

    /**
     * Erzeugter Inhalt je Dateiname.
     *
     * @return array<string, string>
     * @throws \RuntimeException bei fehlender Quelle oder falschem
     *         Platzhalter
     */
    public function contents(): array
    {
        $contents = [];
        foreach (self::FILES as $name => $hasPlaceholder) {
            $source = Path::join(
                $this->packageRoot,
                self::SOURCE_DIR,
                $name
            );
            $text = is_file($source) ? file_get_contents($source) : false;
            if ($text === false) {
                throw new \RuntimeException(
                    'Quelle für public/ fehlt: ' . $source
                );
            }
            $contents[$name] = $hasPlaceholder
                ? self::render($text, $source)
                : $text;
        }
        return $contents;
    }

    public function targetDir(): string
    {
        return Path::join($this->projectRoot, 'public');
    }

    /**
     * @throws \RuntimeException wenn der Platzhalter nicht genau einmal
     *         vorkommt
     */
    private static function render(string $text, string $source): string
    {
        $count = substr_count($text, self::PLACEHOLDER);
        if ($count !== 1) {
            throw new \RuntimeException(
                'Platzhalter ' . self::PLACEHOLDER . " {$count}× in "
                    . $source . ', erwartet genau einmal.'
            );
        }
        return str_replace(
            self::PLACEHOLDER,
            RuntimePackage::NAME,
            $text
        );
    }

    /**
     * @throws \RuntimeException wenn das Ziel nicht beschreibbar ist
     */
    private function dump(string $target, string $content): void
    {
        try {
            (new Filesystem())->dumpFile($target, $content);
        } catch (IOException $exception) {
            throw new \RuntimeException(
                'public/ nicht beschreibbar: ' . $target . ' ('
                    . $exception->getMessage() . ')',
                0,
                $exception
            );
        }
    }
}
