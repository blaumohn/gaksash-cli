<?php

declare(strict_types=1);

use App\Cli\Site\BuildPlan;
use App\Testing\Package;
use PHPUnit\Framework\TestCase;

/** Build-Plan der Handwerk-Vorlage: watch-Pfade des Astro-Befehls. */
final class HandwerkBuildPlanTest extends TestCase
{
    public function testRealHandwerkPlanDeclaresWatchPaths(): void
    {
        $plan = BuildPlan::load(
            Package::root(),
            Package::root(),
            VORLAGE_ROOT
        );

        self::assertSame(
            ['src/', 'build/', 'build.mjs', 'astro.config.mjs'],
            array_column($plan->watchPaths(), 'path')
        );
    }
}
