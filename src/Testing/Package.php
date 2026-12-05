<?php

declare(strict_types=1);

namespace App\Testing;

/** Wurzel des Pakets für Tests, die ein Projekt um das Paket bauen. */
final class Package
{
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
