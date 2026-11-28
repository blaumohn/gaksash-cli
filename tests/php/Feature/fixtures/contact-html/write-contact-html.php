<?php

/**
 * Befehl-Skript für die Kontakt-HTML-Tests: kopiert je Sprache aus
 * BUILD_LANGS die Formularquelle (argv[1]) nach
 * BUILD_OUT_DIR/contact/<lang>/form.html und die Bestätigungsquelle
 * (argv[2]) nach BUILD_OUT_DIR/contact/<lang>/sent.html. Ohne argv[2]
 * entsteht keine Bestätigung. Kein Twig beteiligt.
 */

declare(strict_types=1);

$formSource = $argv[1] ?? '';
$sentSource = $argv[2] ?? '';
if ($formSource === '' || !is_file($formSource)) {
    fwrite(STDERR, "Formularquelle fehlt: {$formSource}\n");
    exit(2);
}

$outDir = (string) getenv('BUILD_OUT_DIR');
$parts = explode(',', (string) getenv('BUILD_LANGS'));
$langs = array_values(array_filter(array_map('trim', $parts)));
foreach ($langs as $lang) {
    $dir = $outDir . '/contact/' . $lang;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    copy($formSource, $dir . '/form.html');
    if ($sentSource !== '') {
        copy($sentSource, $dir . '/sent.html');
    }
}
exit(0);
