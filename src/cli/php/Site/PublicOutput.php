<?php

namespace App\Cli\Site;

/**
 * Erklärte public-Ausgabe eines Befehls (Schlüssel public im
 * Build-Plan): Datei oder Ordner (abschließendes /) relativ zu
 * BUILD_PUBLIC_DIR und zum selben Pfad unter public/. Form,
 * Reservierung und Überschneidung arbeiten mit denselben, einmal
 * geprüften Segmenten.
 */
final class PublicOutput
{
    /**
     * @param int $number Eintragsnummer im Build-Plan
     * @param string $path Wert wie im Build-Plan
     * @param list<string> $segments geprüfte Segmente ohne leere,
     *     . und ..
     */
    private function __construct(
        public readonly int $number,
        public readonly string $path,
        public readonly array $segments,
        public readonly bool $isDir
    ) {
    }

    /**
     * Prüft die Form; null bei Erfolg, sonst der Grund.
     */
    public static function invalidReason(string $path): ?string
    {
        if (self::isAbsolute($path)) {
            return 'absolut';
        }
        $rest = str_ends_with($path, '/')
            ? substr($path, 0, -1)
            : $path;
        if ($rest === '') {
            return 'leer';
        }
        $segments = preg_split('#[/\\\\]#', $rest) ?: [];
        foreach ($segments as $segment) {
            if ($segment === '') {
                return 'leeres Segment';
            }
            if ($segment === '.' || $segment === '..') {
                return "Segment {$segment}";
            }
        }
        return null;
    }

    /**
     * Nur nach invalidReason() === null aufrufen.
     */
    public static function fromValid(int $number, string $path): self
    {
        $isDir = str_ends_with($path, '/');
        $rest = $isDir ? substr($path, 0, -1) : $path;
        $segments = preg_split('#[/\\\\]#', $rest) ?: [];
        return new self($number, $path, $segments, $isDir);
    }

    /** Pfad relativ zu public/ bzw. BUILD_PUBLIC_DIR, mit /. */
    public function relative(): string
    {
        return implode('/', $this->segments);
    }

    /**
     * Ein Weg ist verdeckt, wenn die Segmente des Ziels ein Anfang des
     * Wegs sind oder ihm gleichen; ein Segment {name} des Wegs passt
     * auf jedes Segment. Vergleich ohne Groß- und Kleinschreibung.
     */
    public function coversRoute(string $route): bool
    {
        $way = self::routeSegments($route);
        if (count($this->segments) > count($way)) {
            return false;
        }
        foreach ($this->segments as $i => $segment) {
            $part = $way[$i];
            if (preg_match('/^\{[^}]*\}$/', $part) === 1) {
                continue;
            }
            if (self::lower($segment) !== self::lower($part)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Gleiches oder ineinander liegendes Ziel, ohne Rücksicht auf Groß-
     * und Kleinschreibung.
     *
     * @param list<string> $other Segmente eines anderen Ziels
     */
    public function overlapsSegments(array $other): bool
    {
        $length = min(count($this->segments), count($other));
        for ($i = 0; $i < $length; $i++) {
            $mine = self::lower($this->segments[$i]);
            if ($mine !== self::lower($other[$i])) {
                return false;
            }
        }
        return true;
    }

    public function overlaps(self $other): bool
    {
        return $this->overlapsSegments($other->segments);
    }

    /** @return list<string> Segmente eines Wegs ohne führendes / */
    public static function routeSegments(string $route): array
    {
        $trimmed = trim($route, '/');
        return $trimmed === '' ? [] : explode('/', $trimmed);
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:/', $path) === 1
            || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://#', $path) === 1;
    }

    private static function lower(string $segment): string
    {
        return mb_strtolower($segment, 'UTF-8');
    }
}
