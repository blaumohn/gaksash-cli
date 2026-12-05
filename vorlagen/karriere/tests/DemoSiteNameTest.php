<?php

declare(strict_types=1);

use App\Testing\Package;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Pipeline-Dateien dev und preview des Monorepos nennen als SITE_NAME
 * den Kurznamen (name_kurz) der Karriere-Demo-Daten.
 */
final class DemoSiteNameTest extends TestCase
{
    private const DEMO_SITE_NAME = 'Alex B.';

    public function testDevAndPreviewSiteNameEqualsNameKurz(): void
    {
        $site = Yaml::parseFile(VORLAGE_ROOT . '/fixtures/site/site.yaml');
        self::assertSame(self::DEMO_SITE_NAME, $site['name_kurz']);
        foreach (['dev', 'preview'] as $pipeline) {
            $config = Yaml::parseFile(
                Package::root() . "/pipeline-config/{$pipeline}.yaml"
            );
            self::assertSame(
                self::DEMO_SITE_NAME,
                $config['site']['SITE_NAME'] ?? null,
                $pipeline
            );
        }
    }
}
