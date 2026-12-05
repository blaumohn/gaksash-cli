<?php

/**
 * Befehls-Builder der Testvorlage: schreibt je Notiz aus notizen.yaml
 * und Sprache aus BUILD_LANGS notizen/<lang>/<slug>.html unter
 * BUILD_OUT_DIR und ein Bild unter BUILD_PUBLIC_DIR/notizen-media/.
 * Arbeitsordner ist die Projektwurzel; YAML liest Symfony aus deren
 * vendor.
 */

declare(strict_types=1);

require getcwd() . '/vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

$write = static function (string $path, string $body): void {
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0775, true);
    }
    file_put_contents($path, $body);
};
$env = static fn (string $key): string => (string) getenv($key);

$notes = Yaml::parseFile($env('BUILD_CONTENT_PATH') . '/notizen.yaml');
$langs = array_filter(
    array_map('trim', explode(',', $env('BUILD_LANGS')))
);
$site = htmlspecialchars($env('BUILD_SITE_NAME'));
foreach ($langs as $lang) {
    foreach ($notes as $slug => $note) {
        $title = htmlspecialchars($note['titel'][$lang]);
        $write(
            $env('BUILD_OUT_DIR') . "/notizen/{$lang}/{$slug}.html",
            "<!DOCTYPE html>\n<html lang=\"{$lang}\"><head>"
                . "<meta charset=\"utf-8\">"
                . "<title>{$title}</title></head>"
                . "<body><h1>{$title}</h1><p>{$site}</p>"
                . "<img src=\"/notizen-media/punkt.svg\" alt=\"\">"
                . "</body></html>\n"
        );
    }
}
$write(
    $env('BUILD_PUBLIC_DIR') . '/notizen-media/punkt.svg',
    '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>'
        . "\n"
);
