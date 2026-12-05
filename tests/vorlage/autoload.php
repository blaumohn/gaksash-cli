<?php

/**
 * Einstieg der Testvorlage des Gerüsts: registriert den Namensraum
 * Testvorlage für den PHP-Baum unter php/.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Testvorlage\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $path = __DIR__ . '/php/' . $relative . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});
