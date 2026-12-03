<?php

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$autoload = __DIR__ . '/../../vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

// Mitgelieferte Karriere-Vorlage: Namensraum ihres PHP-Baums für Tests,
// die Vorlage-Klassen direkt verwenden.
require_once __DIR__ . '/../../vorlagen/karriere/autoload.php';

$deployState = __DIR__
    . '/../../src/resources/deploy-root/webroot/deploy-state.php';
if (is_file($deployState)) {
    require_once $deployState;
}

$featureTestCase = __DIR__ . '/Feature/FeatureTestCase.php';
if (is_file($featureTestCase)) {
    require_once $featureTestCase;
}

require_once __DIR__ . '/../consumer/ConsumerTestCase.php';

require_once __DIR__ . '/Support/TemplateDeps.php';

if (is_file(__DIR__ . '/Support/PageComparison.php')) {
    require_once __DIR__ . '/Support/PageComparison.php';
}
