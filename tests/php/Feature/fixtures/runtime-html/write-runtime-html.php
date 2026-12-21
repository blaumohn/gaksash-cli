<?php

/**
 * Befehl-Skript für die Tests der Laufzeitseiten ohne Twig. Schreibt
 * unter BUILD_OUT_DIR aus den Dateien in argv[1] (dieser Ordner):
 * - lang-select.html (Sprachauswahl, Quelle per --lang-select wählbar),
 * - je Sprache aus BUILD_LANGS error/<lang>.html aus error.html
 *   ({lang} eingesetzt), home/<lang>/index.html sowie
 *   contact/<lang>/form.html und contact/<lang>/sent.html aus
 *   argv[2] (fixtures/contact-html).
 * Schalter:
 * --lang-select=<Datei>  Quelle der Sprachauswahl in argv[1],
 *                        Standard lang-select.html (de, es);
 *                        lang-select-de-en.html für Builds mit de
 *                        und en.
 * Schalter für die Fehlerfälle des Builds:
 * --drop=<Pfad>          schreibt die Datei (relativ zu BUILD_OUT_DIR)
 *                        nicht,
 * --replace=<alt>=><neu> ersetzt Text in Sprachauswahl und Fehlerseite,
 *                        z. B. um eine Markierung wegzulassen,
 * --all-langs=<de,es>    schreibt error-all-langs.html (Fehlerseite
 *                        ohne Sprache) mit je einem Block der genannten
 *                        Sprachen, Wiederholung ergibt doppelte Blöcke.
 * Kein Twig beteiligt.
 */

declare(strict_types=1);

$args = $_SERVER['argv'];
$sourceDir = rtrim($args[1] ?? '', '/');
$contactDir = rtrim($args[2] ?? '', '/');
if (!is_dir($sourceDir) || !is_dir($contactDir)) {
    fwrite(STDERR, "Quellordner fehlen: {$sourceDir} {$contactDir}\n");
    exit(2);
}

$drop = [];
$replace = [];
$allLangs = null;
$langSelectFile = 'lang-select.html';
foreach (array_slice($args, 3) as $option) {
    [$name, $value] = explode('=', $option, 2) + [1 => ''];
    if ($name === '--drop') {
        $drop[] = $value;
        continue;
    }
    if (
        $name === '--lang-select'
        && $value !== ''
        && basename($value) === $value
    ) {
        $langSelectFile = $value;
        continue;
    }
    if ($name === '--all-langs') {
        $allLangs = array_filter(explode(',', $value));
        continue;
    }
    if ($name === '--replace' && str_contains($value, '=>')) {
        [$from, $to] = explode('=>', $value, 2);
        $replace[$from] = $to;
        continue;
    }
    fwrite(STDERR, "Unbekannter Schalter: {$option}\n");
    exit(2);
}

$outDir = (string) getenv('BUILD_OUT_DIR');
$parts = explode(',', (string) getenv('BUILD_LANGS'));
$langs = array_values(array_filter(array_map('trim', $parts)));
$read = static fn (string $path): string =>
    (string) file_get_contents($path);
$langSelect = strtr(
    $read($sourceDir . '/' . $langSelectFile),
    $replace
);
$error = strtr($read($sourceDir . '/error.html'), $replace);
$form = $read($contactDir . '/form.html');
$sent = $read($contactDir . '/sent.html');

$files = ['lang-select.html' => $langSelect];
foreach ($langs as $lang) {
    $files["error/{$lang}.html"] = strtr($error, ['{lang}' => $lang]);
    $files["home/{$lang}/index.html"] = "<!DOCTYPE html>\n"
        . "<html lang=\"{$lang}\"><head><meta charset=\"utf-8\">"
        . "<title>Start {$lang}</title></head>"
        . "<body><h1>Start {$lang}</h1></body></html>\n";
    $files["contact/{$lang}/form.html"] = $form;
    $files["contact/{$lang}/sent.html"] = $sent;
}

if ($allLangs !== null) {
    $blocks = '';
    foreach ($allLangs as $lang) {
        $blocks .= "<section lang=\"{$lang}\" "
            . "data-error-lang=\"{$lang}\">"
            . "<h1 data-error-title>Titel</h1>"
            . "<p data-error-message>Meldung</p></section>";
    }
    $files['error-all-langs.html'] = "<!DOCTYPE html>\n"
        . '<html lang="mul"><head><meta charset="utf-8">'
        . '<title>Fehler</title>'
        . "</head><body><main>{$blocks}<p data-error-detail></p>"
        . "</main></body></html>\n";
}

foreach ($files as $relative => $html) {
    if (in_array($relative, $drop, true)) {
        continue;
    }
    $target = $outDir . '/' . $relative;
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0775, true);
    }
    file_put_contents($target, $html);
}
exit(0);
