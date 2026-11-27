<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use App\Http\TemplateRoot;
use Symfony\Component\Console\Output\OutputInterface;

final class SiteBuildService
{
    /** @param ContentRendererInterface[] $renderers */
    public function __construct(
        private readonly array $renderers,
        private readonly ?StaticAssetCopier $staticAssets = null
    ) {
    }

    public static function create(ConfigValues $config, string $rootPath): self
    {
        $templateRoot = TemplateRoot::resolve(
            $rootPath,
            $config->get(TemplateRoot::KEY)
        );
        return new self(
            BuildPlan::load($rootPath, $templateRoot)->renderers($config),
            new StaticAssetCopier($rootPath, $templateRoot)
        );
    }

    public function build(OutputInterface $output): void
    {
        $this->staticAssets?->copy($output);
        foreach ($this->renderers as $renderer) {
            $renderer->render($output);
        }
    }

    public function contentSections(): array
    {
        $keys = [];
        foreach ($this->renderers as $renderer) {
            $key = $renderer->sectionKey();
            if ($key !== null) {
                $keys[] = $key;
            }
        }
        return $keys;
    }
}
