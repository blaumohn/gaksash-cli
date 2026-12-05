<?php

declare(strict_types=1);

use App\Cli\ConfigValues;
use Vorlage\Karriere\Site\BlogIndexRenderer;
use Vorlage\Karriere\Site\BlogPostRenderer;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Filesystem\Path;

final class BlogFeatureTest extends FeatureTestCase
{
    public function testBlogIndexExplicitLangNotFound(): void
    {
        $app = $this->app();

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/blog?lang=de');
        $response = $app->handle($request);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testBlogIndexExplicitLangFound(): void
    {
        $app = $this->app();
        $path = $this->root . '/var/cache/html/blog/de/index.html';
        mkdir(dirname($path), 0775, true);
        file_put_contents($path, '<h1>Blog</h1>');

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/blog?lang=de');
        $response = $app->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Blog', (string) $response->getBody());
    }

    public function testBlogIndexResolvedViaHeader(): void
    {
        $app = $this->app();
        $path = $this->root . '/var/cache/html/blog/de/index.html';
        mkdir(dirname($path), 0775, true);
        file_put_contents($path, '<h1>Blog</h1>');

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/blog')
            ->withHeader('Accept-Language', 'de-AT,de;q=0.9,en;q=0.5');
        $response = $app->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Blog', (string) $response->getBody());
    }

    public function testBlogPostExplicitLangFound(): void
    {
        $app = $this->app();
        $path = $this->root . '/var/cache/html/blog/de/mein-beitrag.html';
        mkdir(dirname($path), 0775, true);
        file_put_contents($path, '<h1>Mein Beitrag</h1>');

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/blog/mein-beitrag?lang=de');
        $response = $app->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Mein Beitrag', (string) $response->getBody());
    }

    public function testBlogPostNotFound(): void
    {
        $app = $this->app();

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/blog/existiert-nicht?lang=de');
        $response = $app->handle($request);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testBlogLangSelectWhenUnresolvable(): void
    {
        $app = $this->app();

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/blog');
        $response = $app->handle($request);

        $this->assertSame(300, $response->getStatusCode());
    }

    public function testRenderedBlogLinksKeepTheirLanguage(): void
    {
        $config = $this->prepareBlog('de,es');
        $output = new NullOutput();
        $template = $this->templateRoot();
        (new BlogIndexRenderer($config, $this->root, $template))
            ->render($output);
        (new BlogPostRenderer($config, $this->root, $template))
            ->render($output);

        $indexHtml = (string) file_get_contents($this->root . '/var/cache/html/blog/de/index.html');
        self::assertStringContainsString(
            'href="/blog/beispiel-beitrag-eins?lang=de"',
            $indexHtml
        );

        $htmlDir = $this->root . '/var/cache/html/blog';
        $postFile = 'beispiel-beitrag-eins.html';
        $deHtml = (string) file_get_contents("$htmlDir/de/$postFile");
        $esHtml = (string) file_get_contents("$htmlDir/es/$postFile");
        self::assertStringContainsString(
            '<a href="/blog?lang=de">← Alle Posts</a>',
            $deHtml
        );
        self::assertStringContainsString(
            '<a href="/blog?lang=es">← Todas las publicaciones</a>',
            $esHtml
        );
        self::assertStringNotContainsString('← Alle Posts', $esHtml);
    }

    public function testRenderingFailsWithoutSpanishTranslation(): void
    {
        $config = $this->prepareBlog('es');
        $path = $this->root . '/vorlagen/karriere/build/labels.json';
        $data = json_decode((string) file_get_contents($path), true);
        unset($data['blog']['childLabels']['all_posts']['value']['es']);
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        file_put_contents($path, $json);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Übersetzung für Sprache es fehlt.'
        );
        (new BlogPostRenderer(
            $config,
            $this->root,
            $this->templateRoot()
        ))
            ->render(new NullOutput());
    }

    public function testRenderingFailsWithoutBackLinkLabel(): void
    {
        $config = $this->prepareBlog('es');
        $path = $this->root . '/vorlagen/karriere/build/labels.json';
        $labels = json_decode((string) file_get_contents($path), true);
        unset($labels['blog']['childLabels']['all_posts']);
        $json = json_encode($labels, JSON_THROW_ON_ERROR);
        file_put_contents($path, $json);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Label blog.all_posts fehlt.');
        (new BlogPostRenderer(
            $config,
            $this->root,
            $this->templateRoot()
        ))
            ->render(new NullOutput());
    }

    private function prepareBlog(string $languages): ConfigValues
    {
        $fixtures = 'vorlagen/karriere/fixtures';
        $blogDir = Path::join($this->root, $fixtures, 'blog');
        mkdir($blogDir, 0775, true);
        $post = 'blog-beispiel.yaml';
        copy(
            Path::join(
                $this->projectTemplateRoot(),
                'fixtures',
                'blog',
                $post
            ),
            Path::join($blogDir, $post)
        );

        return new ConfigValues([
            'CONTENT_LANGS' => $languages,
            'APP_BASE_PATH' => '/',
            'CONTENT_PATH' => $fixtures,
        ]);
    }
}
