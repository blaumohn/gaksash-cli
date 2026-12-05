<?php

/**
 * Suite der Karriere-Vorlage: Autoloader des Projekts, aus dem
 * PHPUnit läuft, dazu der Namensraum der Vorlage. Die Wurzel der
 * Vorlage steht in VORLAGE_ROOT.
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once PHPUNIT_COMPOSER_INSTALL;

define('VORLAGE_ROOT', dirname(__DIR__));

require_once VORLAGE_ROOT . '/autoload.php';
require_once __DIR__ . '/Feature/FeatureTestCase.php';
