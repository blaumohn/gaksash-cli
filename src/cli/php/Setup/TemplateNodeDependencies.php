<?php

declare(strict_types=1);

namespace App\Cli\Setup;

use Symfony\Component\Filesystem\Path;

/**
 * Node-Abhängigkeiten einer Vorlage aus deren eigener package.json.
 *
 * Installiert wird mit npm ci in der Vorlagenwurzel: npm ci übernimmt
 * genau den Stand der Lockdatei und bricht ab, wenn package.json und
 * Lockdatei auseinanderlaufen. Nur package-lock.json gilt als
 * Lockdatei.
 */
final class TemplateNodeDependencies
{
    /**
     * @param string $templateRoot aufgelöste, absolute Vorlagenwurzel
     */
    public function __construct(private readonly string $templateRoot)
    {
    }

    /**
     * Befehl für die Installation, null ohne package.json der Vorlage.
     *
     * @return list<string>|null
     *
     * @throws \RuntimeException wenn package-lock.json fehlt
     */
    public function command(?string $npmCacheDir): ?array
    {
        $manifest = Path::join($this->templateRoot, 'package.json');
        if (!is_file($manifest)) {
            return null;
        }
        $lock = Path::join($this->templateRoot, 'package-lock.json');
        if (!is_file($lock)) {
            throw new \RuntimeException(
                'Lockdatei fehlt: ' . $lock . '. Eine package.json '
                . 'der Vorlage braucht eine package-lock.json (npm '
                . 'install in der Vorlagenwurzel erzeugt sie).'
            );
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
        return $this->templateRoot;
    }
}
