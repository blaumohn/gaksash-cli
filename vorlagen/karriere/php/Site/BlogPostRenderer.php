<?php

namespace Vorlage\Karriere\Site;

use App\Cli\Site\LabelCatalog;
use App\Cli\ConfigValues;
use Gaksash\Runtime\Storage\FileStorage;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Path;
use Twig\Environment;

final class BlogPostRenderer extends BlogRendererBase
{
    public const SCHEMA = 'blog-post.schema.json';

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
        return 'blog';
    }

    public function schemaNames(): array
    {
        return [self::SCHEMA];
    }

    public function render(OutputInterface $output): void
    {
        $dataPath = $this->blogDir();
        if (!is_dir($dataPath)) {
            $output->writeln("Blog: Verzeichnis nicht gefunden ({$dataPath}), übersprungen.");
            return;
        }
        $posts = $this->discoverSortedPosts($dataPath);
        if ($posts === []) {
            $output->writeln("Blog: keine YAML-Dateien gefunden in {$dataPath}.");
            return;
        }
        $labelsPath = Path::join(
            $this->templateRoot,
            'build',
            'labels.json'
        );
        $catalog = LabelCatalog::fromJsonFile($labelsPath);
        foreach ($this->resolveLangs() as $lang) {
            $this->renderForLang($posts, $lang, $catalog, $output);
        }
    }

    public function validateContent(OutputInterface $output): bool
    {
        $dataPath = $this->blogDir();
        if (!is_dir($dataPath)) {
            $output->writeln("Blog: Verzeichnis fehlt ({$dataPath}) — übersprungen.");
            return true;
        }
        $valid = true;
        foreach ($this->postFiles($dataPath) as $entry) {
            $filePath = Path::join($dataPath, $entry);
            if (!$this->validateYamlFile($filePath, self::SCHEMA, "Blog: {$entry}", $output)) {
                $valid = false;
            }
        }
        return $valid;
    }

    private function renderForLang(
        array $posts,
        string $lang,
        LabelCatalog $catalog,
        OutputInterface $output
    ): void {
        $labels = $catalog->forLanguage($lang);
        $blogLabels = $labels['blog']['childLabels'] ?? [];
        $allPostsLabel = $blogLabels['all_posts']['value'] ?? null;
        if ($allPostsLabel === null) {
            throw new \RuntimeException('Label blog.all_posts fehlt.');
        }

        $base = [
            'lang'            => $lang,
            'site_header'     => $this->loadHeaderFragment($lang),
            'site_footer'     => $this->loadFooterFragment($lang),
            'all_posts_label' => $allPostsLabel,
        ];
        foreach ($posts as $post) {
            if ($post['status'] !== 'published') {
                continue;
            }
            $resolved = $this->pickLang($post, $lang);
            $slug = (string) $post['slug'];
            $resolved['inhalt_html'] = $this->renderMarkdown(
                $this->twig,
                (string) $resolved['inhalt'],
                $lang,
                "blog.{$slug}.{$lang}.inhalt"
            );
            $html = $this->twig->render('blog_post.html.twig', [
                'post'  => $resolved,
                'title' => $resolved['titel'],
            ] + $base);
            $this->storage->writeText(Path::join($this->htmlPath(), $lang, $slug . '.html'), $html);
            $output->writeln("Blog-Post gerendert: {$slug} ({$lang}).");
        }
    }

    private function postFiles(string $dataPath): array
    {
        $entries = scandir($dataPath);
        if ($entries === false) {
            return [];
        }
        return array_values(array_filter(
            $entries,
            static fn(string $entry) => str_ends_with($entry, '.yaml') && $entry !== 'blog.yaml'
        ));
    }

}
