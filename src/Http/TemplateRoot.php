<?php

namespace App\Http;

use RuntimeException;

/**
 * Löst den konfigurierten Wurzelordner der Vorlage (TEMPLATE_PATH) auf.
 *
 * Zulässig ist ein nichtleerer relativer Verzeichnispfad im App-Root
 * ohne eigenes ..-Segment, der kanonisch im App-Root und außerhalb von
 * public/ liegt.
 */
final class TemplateRoot
{
    public const KEY = 'TEMPLATE_PATH';

    public static function resolve(
        string $appRoot,
        string $configuredPath
    ): string {
        self::assertSyntax($configuredPath);

        $root = self::canonical($appRoot);
        if ($root === null) {
            throw new RuntimeException(
                self::KEY . ': App-Root nicht gefunden: ' . $appRoot
            );
        }

        $joined = $root . '/' . $configuredPath;
        $resolved = self::canonical($joined);
        if ($resolved === null || !is_dir($resolved)) {
            throw new RuntimeException(
                self::KEY . ': Vorlagenwurzel fehlt: ' . $joined
                    . " (Wert: {$configuredPath})"
            );
        }

        if (!self::isInside($resolved, $root) || $resolved === $root) {
            throw new RuntimeException(
                self::KEY . ': Vorlagenwurzel liegt außerhalb des '
                    . 'App-Roots: '
                    . "{$configuredPath} -> {$resolved}"
            );
        }

        $public = self::canonical($root . '/public')
            ?? $root . '/public';
        if (self::isInside($resolved, $public)) {
            throw new RuntimeException(
                self::KEY . ': Vorlagenwurzel liegt in der '
                    . 'öffentlichen Ablage public/: '
                    . "{$configuredPath} -> {$resolved}"
            );
        }

        return $resolved;
    }

    private static function assertSyntax(string $configuredPath): void
    {
        if (trim($configuredPath) === '') {
            throw new RuntimeException(
                self::KEY . ': Wert ist leer; erwartet wird ein '
                    . 'relativer Verzeichnispfad im App-Root.'
            );
        }
        if (
            str_starts_with($configuredPath, '/')
            || str_starts_with($configuredPath, '\\')
            || preg_match('#^[A-Za-z]:#', $configuredPath) === 1
        ) {
            throw new RuntimeException(
                self::KEY . ': absoluter Pfad nicht erlaubt: '
                    . $configuredPath
            );
        }
        $segments = preg_split('#[/\\\\]#', $configuredPath) ?: [];
        if (in_array('..', $segments, true)) {
            throw new RuntimeException(
                self::KEY . ': Pfad mit ..-Segment nicht erlaubt: '
                    . $configuredPath
            );
        }
    }

    private static function canonical(string $path): ?string
    {
        $real = realpath($path);
        return $real === false ? null : rtrim($real, '/');
    }

    private static function isInside(string $path, string $dir): bool
    {
        return $path === $dir || str_starts_with($path, $dir . '/');
    }
}
