<?php

declare(strict_types=1);

namespace App\Cli\Setup;

use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Node-Werkzeug des Gerüsts (CSS-Build, QA) aus der package.json der
 * Paketwurzel.
 *
 * Installiert wird mit npm ci in der Paketwurzel, nicht im Projekt.
 * Ein erneutes setup installiert nur, wenn node_modules fehlt oder
 * älter ist als package-lock.json.
 */
final class PackageNodeDependencies
{
    public function __construct(private readonly string $packageRoot)
    {
    }

    /**
     * @throws \RuntimeException wenn node nicht in PATH liegt
     */
    public static function requireNode(): void
    {
        if ((new ExecutableFinder())->find('node') === null) {
            throw new \RuntimeException(
                'node fehlt in PATH. Das Node-Werkzeug des Gerüsts '
                . '(CSS-Build, QA) braucht node und npm.'
            );
        }
    }

    /**
     * Befehl für die Installation; null ohne package.json der
     * Paketwurzel oder wenn node_modules aktuell ist.
     *
     * @return list<string>|null
     *
     * @throws \RuntimeException wenn package-lock.json fehlt
     */
    public function command(?string $npmCacheDir): ?array
    {
        $manifest = Path::join($this->packageRoot, 'package.json');
        if (!is_file($manifest)) {
            return null;
        }
        $lock = Path::join($this->packageRoot, 'package-lock.json');
        if (!is_file($lock)) {
            throw new \RuntimeException(
                'Lockdatei fehlt: ' . $lock . '. Die package.json '
                . 'des Gerüsts braucht eine package-lock.json.'
            );
        }
        if ($this->isCurrent($lock)) {
            return null;
        }
        $command = ['npm', 'ci', '--loglevel=error'];
        if ($npmCacheDir !== null) {
            $command[] = '--cache';
            $command[] = $npmCacheDir;
        }
        return $command;
    }

    public function workingDir(): string
    {
        return $this->packageRoot;
    }

    private function isCurrent(string $lock): bool
    {
        $modules = Path::join($this->packageRoot, 'node_modules');
        clearstatcache();
        if (!is_dir($modules)) {
            return false;
        }
        return filemtime($modules) >= filemtime($lock);
    }
}
