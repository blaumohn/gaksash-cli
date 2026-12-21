<?php

/**
 * Testprogramm für CommandBuilderFeatureTest: schreibt Arbeitsordner,
 * eigenen Pfad und Argumente als JSON unter BUILD_OUT_DIR.
 */

declare(strict_types=1);

$dir = getenv('BUILD_OUT_DIR') . '/argv-fixture';
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}
file_put_contents(
    $dir . '/argv.json',
    json_encode(['cwd' => getcwd(), 'argv' => $_SERVER['argv']])
);
exit(0);
