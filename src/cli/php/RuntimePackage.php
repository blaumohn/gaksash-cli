<?php

namespace App\Cli;

use Composer\InstalledVersions;

/**
 * Paketwurzel der Laufzeit (blaumohn/gaksash-runtime). Einzige Stelle
 * der CLI, die den Ort der Laufzeit kennt; sie fragt Composer. Die
 * Laufzeit liefert die Schemas der Site, des Kontaktformulars und der
 * Meldungen sowie slot-patterns.json unter src/resources.
 */
final class RuntimePackage
{
    public const NAME = 'blaumohn/gaksash-runtime';
    private const BOOTSTRAP = 'src/Http/bootstrap.php';

    /**
     * Liest nur vendor/composer/installed.php, lädt nichts von
     * Gaksash\Runtime.
     *
     * @throws \RuntimeException ohne Paket oder ohne bootstrap.php
     */
    public static function root(): string
    {
        try {
            $path = InstalledVersions::getInstallPath(self::NAME);
        } catch (\OutOfBoundsException) {
            $path = null;
        }
        return self::checkedRoot($path);
    }

    /**
     * Normalisierte Wurzel zu einem Installpfad von Composer.
     *
     * @throws \RuntimeException ohne Ordner oder ohne bootstrap.php
     */
    public static function checkedRoot(?string $installPath): string
    {
        if ($installPath === null) {
            throw new \RuntimeException(
                'Laufzeit-Paket ' . self::NAME
                    . ' ist nicht installiert (composer install).'
            );
        }
        $root = realpath($installPath);
        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException(
                'Laufzeit-Paket ' . self::NAME . ' fehlt im vendor: '
                    . $installPath . ' (composer install).'
            );
        }
        if (!is_file($root . '/' . self::BOOTSTRAP)) {
            throw new \RuntimeException(
                'Laufzeit-Paket ' . self::NAME . ' unvollständig, '
                    . self::BOOTSTRAP . ' fehlt: ' . $root
            );
        }
        return $root;
    }
}
