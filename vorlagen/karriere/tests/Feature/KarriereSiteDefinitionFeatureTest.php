<?php

declare(strict_types=1);

use Gaksash\Runtime\SiteDefinition;

/** Seiten und Module der Karriere-Vorlage (build/site.yaml). */
final class KarriereSiteDefinitionFeatureTest extends FeatureTestCase
{
    public function testKarriereDeclaresTokenPage(): void
    {
        $site = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->runtimeRoot()
        );

        self::assertSame(
            [[
                'private_artifact' => 'cv-private-{profile}.{lang}.html',
                'path' => '/cv',
                'artifact' => 'cv-public.{lang}.html',
            ]],
            $site->tokenPages()
        );
        $private = array_column($site->pages(), 'private_artifact', 'path');
        self::assertNull($private['/']);
        self::assertSame(
            'cv-private-{profile}.{lang}.html',
            $private['/cv']
        );
    }

    public function testKarriereDeclaresContactPath(): void
    {
        $site = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->runtimeRoot()
        );

        self::assertSame('/contact', $site->modulePath('contact'));
    }

    public function testKarriereKeepsContactInTwig(): void
    {
        $site = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->runtimeRoot()
        );

        self::assertNull($site->moduleHtml('contact'));
    }

    public function testKarriereDeclaresNoViews(): void
    {
        $site = SiteDefinition::load(
            $this->projectTemplateRoot(),
            $this->runtimeRoot()
        );

        self::assertNull($site->views());
    }
}
