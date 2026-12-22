<?php

namespace Vorlage\Karriere\Site;

use App\Cli\Site\BaseContentRenderer;
use App\Cli\ConfigValues;
use Gaksash\Runtime\Storage\FileStorage;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;

final class HomeContentRenderer extends BaseContentRenderer
{
    public const SCHEMA = 'home.schema.json';

    private Environment $twig;
    private FileStorage $storage;

    public function __construct(
        ConfigValues $config,
        string $rootPath,
        string $templateRoot
    ) {
        parent::__construct($config, $rootPath, $templateRoot);
        $this->twig = $this->buildTwig();
        $this->storage = new FileStorage();
    }

    public function sectionKey(): ?string
    {
        return 'home';
    }

    public function schemaNames(): array
    {
        return [self::SCHEMA];
    }

    public function validateContent(OutputInterface $output): bool
    {
        return $this->validateYamlFile($this->dataPath(), self::SCHEMA, 'Home', $output);
    }

    public function render(OutputInterface $output): void
    {
        $yamlPath = $this->dataPath();
        if (!is_file($yamlPath)) {
            $output->writeln("Home: YAML nicht gefunden ({$yamlPath}), übersprungen.");
            return;
        }
        $data = Yaml::parseFile($yamlPath);
        if (!is_array($data)) {
            throw new \RuntimeException("Ungültiges Home-YAML: {$yamlPath}");
        }
        $this->assertValid($data, self::SCHEMA, $output);
        foreach ($this->resolveLangs() as $lang) {
            $this->renderForLang($data, $lang, $output);
        }
    }

    private function renderForLang(array $data, string $lang, OutputInterface $output): void
    {
        $resolved = $this->pickLang($data, $lang);
        $resolved['beschreibung_html'] = $this->renderMarkdown(
            $this->twig,
            (string) $resolved['beschreibung'],
            $lang,
            "home.{$lang}.beschreibung"
        );
        $html = $this->twig->render('home.html.twig', $resolved + [
            'lang'        => $lang,
            'title'       => $resolved['titel'],
            'site_header' => $this->loadHeaderFragment($lang),
            'site_footer' => $this->loadFooterFragment($lang),
        ]);
        $this->storage->writeText(Path::join($this->htmlPath(), $lang, 'index.html'), $html);
        $output->writeln("Home gerendert ({$lang}).");
    }

    private function dataPath(): string
    {
        return Path::join($this->resolveContentBase(), 'home', 'home.yaml');
    }

    private function htmlPath(): string
    {
        return Path::join($this->rootPath, 'var', 'cache', 'html', 'home');
    }
}
