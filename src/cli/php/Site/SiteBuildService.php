<?php

namespace App\Cli\Site;

use App\Cli\ConfigValues;
use Symfony\Component\Console\Output\OutputInterface;

final class SiteBuildService
{
    /** @param ContentRendererInterface[] $renderers */
    public function __construct(private readonly array $renderers) {}

    public static function create(ConfigValues $config, string $rootPath): self
    {
        return new self(BuildPlan::load($rootPath)->renderers($config));
    }

    public function build(OutputInterface $output): void
    {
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
