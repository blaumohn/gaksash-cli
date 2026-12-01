<?php

/**
 * Testprogramm für public-Ausgaben eines Befehls: schreibt unter
 * BUILD_PUBLIC_DIR eine Datei, einen Ordner mit Unterordner, eine nicht
 * erklärte Datei und den Ordner blog-media/; unter BUILD_OUT_DIR die
 * Umgebung als Ausgabe.
 * Modus über argv[1]: ok, skip-file, skip-dir, empty-dir.
 */

declare(strict_types=1);

$mode = $argv[1] ?? 'ok';
$publicDir = (string) getenv('BUILD_PUBLIC_DIR');
$outDir = (string) getenv('BUILD_OUT_DIR');

$write = static function (string $path, string $body): void {
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($path, $body);
};

$write(
    $outDir . '/public-fixture/env.txt',
    'BUILD_PUBLIC_DIR=' . $publicDir . "\n"
);

if ($mode === 'empty-dir') {
    mkdir($publicDir . '/assets/leer', 0775, true);
} elseif ($mode !== 'skip-dir') {
    $write($publicDir . '/assets/app.css', "body { color: #123; }\n");
    $write($publicDir . '/assets/img/werk/a.svg', "<svg></svg>\n");
}
if ($mode !== 'skip-file') {
    $write($publicDir . '/favicon.svg', "<svg id=\"f\"></svg>\n");
}
$write($publicDir . '/nicht-erklaert.txt', "nicht erklärt\n");
$write($publicDir . '/blog-media/bild.svg', "<svg id=\"b\"></svg>\n");
exit(0);
