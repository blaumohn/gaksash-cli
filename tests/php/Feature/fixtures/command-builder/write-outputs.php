<?php

/**
 * Testprogramm für CommandBuilderFeatureTest: liest die fünf
 * BUILD_*-Variablen und schreibt Dateien unter BUILD_OUT_DIR.
 * Modus über argv[1]: ok, fail, skip-last.
 */

declare(strict_types=1);

$mode = $argv[1] ?? 'ok';
$names = [
    'BUILD_CONTENT_PATH',
    'BUILD_LANGS',
    'BUILD_BASE_PATH',
    'BUILD_OUT_DIR',
    'BUILD_SITE_NAME',
];
$values = [];
foreach ($names as $name) {
    $values[$name] = (string) getenv($name);
}

if ($mode === 'fail') {
    fwrite(STDERR, "Fixture-Fehler: absichtlich\n");
    exit(3);
}

$dir = $values['BUILD_OUT_DIR'] . '/command-fixture';
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}

$body = '';
foreach ($values as $name => $value) {
    $body .= $name . '=' . $value . "\n";
}

$parts = explode(',', $values['BUILD_LANGS']);
$langs = array_values(array_filter(array_map('trim', $parts)));
if ($mode === 'skip-last') {
    array_pop($langs);
}
foreach ($langs as $lang) {
    file_put_contents($dir . '/' . $lang . '.txt', $body);
}
file_put_contents($dir . '/all.txt', $body);
exit(0);
