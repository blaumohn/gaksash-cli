<?php

declare(strict_types=1);

namespace App\Testing;

use PHPUnit\Framework\Assert;

/**
 * Node-Abhängigkeiten einer Vorlage für Tests mit echtem Build.
 *
 * Fehlt der Ordner, überspringt der Test mit Grund. Mit
 * CI_REQUIRE_TEMPLATE_DEPS=1 (Dev-Lauf der CI nach dem Einrichten
 * der Demo-Sites) schlägt er stattdessen fehl; die Meldung nennt den
 * Ordner.
 */
final class TemplateDeps
{
    public const ENV = 'CI_REQUIRE_TEMPLATE_DEPS';

    public static function require(
        string $dir,
        string $label,
        string $hint
    ): void {
        if (is_dir($dir)) {
            return;
        }
        $message = $label . ' fehlt; ' . $hint;
        if (getenv(self::ENV) === '1') {
            Assert::fail(self::ENV . '=1: ' . $message);
        }
        Assert::markTestSkipped($message);
    }
}
