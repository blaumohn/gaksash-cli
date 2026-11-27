<?php

/**
 * Einstieg der Karriere-Vorlage: registriert den Namensraum
 * ihres PHP-Baums. Der Build-Plan bindet ihn vor der Prüfung
 * der Renderer-Klassen ein.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Vorlage\\Karriere\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $path = __DIR__ . '/php/' . $relative . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});
