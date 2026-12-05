<?php

declare(strict_types=1);

use App\Cli\CliContext;
use App\Testing\PageComparison;
use App\Cli\Command\BuildCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Selbsttest der Testhilfe PageComparison an echt gebauten
 * Demo-Seiten: Dieselbe Seite besteht, gezielt veränderte Fassungen
 * fallen mit benannter Abweichung durch.
 */
final class PageComparisonFeatureTest extends FeatureTestCase
{
    private const CONTENT_DIRS = ['blog', 'home', 'lebenslauf'];
    private const PAGES = [
        'blog' => 'blog/de/beispiel-beitrag-eins.html',
        'home' => 'home/de/index.html',
    ];
    private const PARAGRAPHS = [
        'blog' => [
            'einfacher zu testen',
            'einfacher zu prüfen',
            'testen',
            'prüfen',
        ],
        'home' => [
            'Kurzprofil von',
            'Kurzbiografie von',
            'Kurzprofil',
            'Kurzbiografie',
        ],
    ];
    private const H1_PATTERN = '#<h1>(.*?)</h1>#s';

    /** @var array<string, string> */
    private static array $builtPages = [];

    /**
     * @return array<string, array{string}>
     */
    public static function providePages(): array
    {
        return ['Blog-Beitrag' => ['blog'], 'Startseite' => ['home']];
    }

    #[DataProvider('providePages')]
    public function testSamePageHasNoDifferences(string $page): void
    {
        $html = $this->builtPage($page);

        self::assertSame([], PageComparison::differences($html, $html));
    }

    #[DataProvider('providePages')]
    public function testWhitespaceAndClassAreIgnored(string $page): void
    {
        $html = $this->builtPage($page);
        $count = 0;
        $changed = (string) preg_replace(
            '/>\s+</',
            ">\n\t\t<",
            $html,
            -1,
            $count
        );
        self::assertGreaterThan(0, $count);
        $changed = $this->replaceOnce(
            $changed,
            'class="site-shell"',
            'class="site-shell geaendert"'
        );
        self::assertNotSame($html, $changed);

        self::assertSame(
            [],
            PageComparison::differences($html, $changed)
        );
    }

    #[DataProvider('providePages')]
    public function testChangedLangIsReported(string $page): void
    {
        $html = $this->builtPage($page);
        $changed = $this->replaceOnce(
            $html,
            '<html lang="de"',
            '<html lang="es"'
        );

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(1, $lines, implode("\n", $lines));
        $this->assertLineNames(
            $lines[0],
            ['Sprachattribut', '„de“', '„es“']
        );
    }

    #[DataProvider('providePages')]
    public function testChangedTitleIsReportedWithUmlaut(
        string $page
    ): void {
        $html = $this->builtPage($page);
        $title = $this->titleOf($html);
        $changed = $this->replaceOnce(
            $html,
            '<title>' . $title . '</title>',
            '<title>Geänderter Titel</title>'
        );

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(1, $lines, implode("\n", $lines));
        $this->assertLineNames(
            $lines[0],
            ['Titel', '„' . $title . '“', '„Geänderter Titel“']
        );
        self::assertTrue(mb_check_encoding($lines[0], 'UTF-8'));
    }

    #[DataProvider('providePages')]
    public function testChangedHeadingLevelIsReported(
        string $page
    ): void {
        $html = $this->builtPage($page);
        $heading = $this->singleHeadingOf($html);
        $changed = $this->replaceHeading(
            $html,
            '<h2>' . $heading . '</h2>'
        );

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(1, $lines, implode("\n", $lines));
        $this->assertLineNames($lines[0], [
            'Überschrift 1',
            '„h1 ' . $heading . '“',
            '„h2 ' . $heading . '“',
        ]);
    }

    #[DataProvider('providePages')]
    public function testHeadingTurnedParagraphIsMissing(
        string $page
    ): void {
        $html = $this->builtPage($page);
        $heading = $this->singleHeadingOf($html);
        $changed = $this->replaceHeading(
            $html,
            '<p>' . $heading . '</p>'
        );

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(1, $lines, implode("\n", $lines));
        $this->assertLineNames(
            $lines[0],
            ['Überschrift 1', 'fehlt', '„h1 ' . $heading . '“']
        );
    }

    #[DataProvider('providePages')]
    public function testRemovedHeadingAlsoChangesText(
        string $page
    ): void {
        $html = $this->builtPage($page);
        $heading = $this->singleHeadingOf($html);
        $changed = $this->replaceHeading($html, '');

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(2, $lines, implode("\n", $lines));
        $this->assertLineNames(
            $lines[0],
            ['Überschrift 1', 'fehlt', '„h1 ' . $heading . '“']
        );
        self::assertStringStartsWith('Sichtbarer Text', $lines[1]);
    }

    #[DataProvider('providePages')]
    public function testAdditionalLinkIsReported(string $page): void
    {
        $html = $this->builtPage($page);
        $linkCount = count($this->linksOf($html));
        $changed = $this->replaceOnce(
            $html,
            '</body>',
            '<a href="/zusatz"></a></body>'
        );

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(1, $lines, implode("\n", $lines));
        $this->assertLineNames($lines[0], [
            'Link ' . ($linkCount + 1) . ':',
            'überzählig',
            '„/zusatz“',
        ]);
    }

    #[DataProvider('providePages')]
    public function testChangedLinkTargetIsReported(string $page): void
    {
        $html = $this->builtPage($page);
        $position = array_search(
            '/cv?lang=de',
            $this->linksOf($html),
            true
        );
        self::assertIsInt($position);
        $changed = $this->replaceOnce(
            $html,
            'href="/cv?lang=de"',
            'href="cv/../lebenslauf?lang=es"'
        );

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(1, $lines, implode("\n", $lines));
        $this->assertLineNames($lines[0], [
            'Link ' . ($position + 1) . ':',
            '„/cv?lang=de“',
            '„cv/../lebenslauf?lang=es“',
        ]);
    }

    #[DataProvider('providePages')]
    public function testChangedParagraphShowsSnippets(
        string $page
    ): void {
        $html = $this->builtPage($page);
        [$before, $after, $old, $new] = self::PARAGRAPHS[$page];
        $changed = $this->replaceOnce($html, $before, $after);

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(1, $lines, implode("\n", $lines));
        self::assertMatchesRegularExpression(
            '/^Sichtbarer Text ab Zeichen [1-9][0-9]*: '
            . 'erwartet „([^“]*)“, gefunden „([^“]*)“$/u',
            $lines[0]
        );
        $snippets = $this->quotedValues($lines[0]);
        self::assertCount(2, $snippets);
        $this->assertShortSnippet($snippets[0], $old, $html);
        $this->assertShortSnippet($snippets[1], $new, $changed);
    }

    public function testSeveralDifferencesKeepOrder(): void
    {
        $html = $this->builtPage('blog');
        $heading = $this->singleHeadingOf($html);
        $changed = $this->replaceOnce(
            $html,
            '<html lang="de"',
            '<html lang="es"'
        );
        $changed = $this->replaceOnce(
            $changed,
            '<title>' . $this->titleOf($html) . '</title>',
            '<title>Geänderter Titel</title>'
        );
        $changed = $this->replaceHeading(
            $changed,
            '<h2>' . $heading . '</h2>'
        );
        $changed = $this->replaceOnce(
            $changed,
            'href="/cv?lang=de"',
            'href="/lebenslauf?lang=de"'
        );
        [$before, $after] = self::PARAGRAPHS['blog'];
        $changed = $this->replaceOnce($changed, $before, $after);

        $lines = PageComparison::differences($html, $changed);

        self::assertCount(5, $lines, implode("\n", $lines));
        $prefixes = ['Sprachattribut:', 'Titel:', 'Überschrift 1:'];
        $prefixes[] = 'Link ';
        $prefixes[] = 'Sichtbarer Text';
        foreach ($prefixes as $index => $prefix) {
            self::assertStringStartsWith($prefix, $lines[$index]);
        }
    }

    #[DataProvider('providePages')]
    public function testScriptAndStyleContentIsIgnored(
        string $page
    ): void {
        $html = $this->builtPage($page);
        $expected = $this->replaceOnce(
            $html,
            '</body>',
            '<script>var a = 1;</script>'
            . '<style>p { color: red; }</style></body>'
        );
        $actual = $this->replaceOnce(
            $html,
            '</body>',
            '<script>var a = 2; var b = 3;</script>'
            . '<style>p { color: blue; }</style></body>'
        );
        self::assertNotSame($expected, $actual);

        self::assertSame(
            [],
            PageComparison::differences($expected, $actual)
        );
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function provideEmptyInputs(): array
    {
        return [
            'erwartet leer' => ['', 'x', 'Erwartete'],
            'erwartet Leerraum' => [" \n\t ", 'x', 'Erwartete'],
            'gefunden leer' => ['x', '', 'Gefundene'],
            'gefunden Leerraum' => ['x', " \n\t ", 'Gefundene'],
        ];
    }

    #[DataProvider('provideEmptyInputs')]
    public function testEmptyInputIsRejected(
        string $expected,
        string $actual,
        string $which
    ): void {
        $page = $this->builtPage('home');
        $expected = $expected === 'x' ? $page : $expected;
        $actual = $actual === 'x' ? $page : $actual;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($which . ' Fassung ist leer.');

        PageComparison::differences($expected, $actual);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function provideLibxmlStates(): array
    {
        return ['vorher aus' => [false], 'vorher an' => [true]];
    }

    #[DataProvider('provideLibxmlStates')]
    public function testComparisonIsSilentAndRestoresLibxml(
        bool $previous
    ): void {
        $expected = $this->builtPage('blog');
        $actual = $this->builtPage('home');
        self::assertStringContainsString('<main', $expected);
        self::assertStringContainsString('<article', $expected);
        $this->expectOutputString('');

        $errors = [];
        set_error_handler(
            static function (int $no, string $message) use (&$errors) {
                $errors[] = $message;
                return true;
            }
        );
        $before = libxml_use_internal_errors($previous);
        try {
            $lines = PageComparison::differences($expected, $actual);
            $state = libxml_use_internal_errors();
            $libxmlErrors = libxml_get_errors();
        } finally {
            libxml_use_internal_errors($before);
            restore_error_handler();
        }

        self::assertNotSame([], $lines);
        self::assertSame([], $errors);
        self::assertSame($previous, $state);
        self::assertSame([], $libxmlErrors);
    }

    private function builtPage(string $page): string
    {
        if (self::$builtPages === []) {
            self::$builtPages = $this->buildPages();
        }
        return self::$builtPages[$page];
    }

    /**
     * @return array<string, string>
     */
    private function buildPages(): array
    {
        $this->prepareDemoContent();
        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        self::assertSame(0, $exitCode, $tester->getDisplay());

        $pages = [];
        foreach (self::PAGES as $name => $path) {
            $file = $this->root . '/var/cache/html/' . $path;
            self::assertFileExists($file);
            $pages[$name] = (string) file_get_contents($file);
        }
        return $pages;
    }

    private function replaceOnce(
        string $html,
        string $search,
        string $replace
    ): string {
        self::assertSame(
            1,
            substr_count($html, $search),
            'Ersetzung muss genau einmal greifen: ' . $search
        );
        $changed = str_replace($search, $replace, $html);
        self::assertNotSame($html, $changed);
        return $changed;
    }

    private function replaceHeading(
        string $html,
        string $replace
    ): string {
        $count = 0;
        $changed = (string) preg_replace(
            self::H1_PATTERN,
            $replace,
            $html,
            -1,
            $count
        );
        self::assertSame(1, $count, 'h1 muss genau einmal greifen');
        self::assertNotSame($html, $changed);
        return $changed;
    }

    private function singleHeadingOf(string $html): string
    {
        self::assertSame(1, substr_count($html, '<h1'));
        self::assertDoesNotMatchRegularExpression('/<h[2-6]/', $html);
        self::assertSame(
            1,
            preg_match(self::H1_PATTERN, $html, $match)
        );
        self::assertStringNotContainsString('<', $match[1]);
        return trim($match[1]);
    }

    private function titleOf(string $html): string
    {
        self::assertSame(
            1,
            preg_match('#<title>([^<]+)</title>#', $html, $match)
        );
        return $match[1];
    }

    /**
     * @return list<string>
     */
    private function linksOf(string $html): array
    {
        preg_match_all(
            '/<a\b[^>]*\bhref="([^"]*)"/',
            $html,
            $matches
        );
        return $matches[1];
    }

    /**
     * @return list<string>
     */
    private function quotedValues(string $line): array
    {
        preg_match_all('/„([^“]*)“/u', $line, $matches);
        return $matches[1];
    }

    /**
     * @param list<string> $parts
     */
    private function assertLineNames(string $line, array $parts): void
    {
        foreach ($parts as $part) {
            self::assertStringContainsString($part, $line);
        }
    }

    private function assertShortSnippet(
        string $snippet,
        string $word,
        string $html
    ): void {
        $text = trim(strip_tags($html));
        self::assertStringContainsString($word, $snippet);
        self::assertLessThanOrEqual(42, mb_strlen($snippet));
        self::assertLessThan(mb_strlen($text), mb_strlen($snippet));
    }

    private function prepareDemoContent(): void
    {
        $fixtures = $this->projectTemplateRoot() . '/fixtures';
        foreach (self::CONTENT_DIRS as $dir) {
            $this->copyTree(
                $fixtures . '/' . $dir,
                $this->root . '/vorlagen/karriere/fixtures/' . $dir
            );
        }
        $this->copyTree(
            $this->projectTemplateRoot() . '/contact',
            $this->root . '/vorlagen/karriere/contact'
        );
    }

    private function copyTree(string $source, string $dest): void
    {
        if (!is_dir($dest)) {
            mkdir($dest, 0775, true);
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $source,
                FilesystemIterator::SKIP_DOTS
            ),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $target = $dest . '/'
                . substr($item->getPathname(), strlen($source) + 1);
            if ($item->isDir()) {
                $this->ensureDir($target);
                continue;
            }
            copy($item->getPathname(), $target);
        }
    }

    private function ensureDir(string $path): void
    {
        if (!is_dir($path)) {
            mkdir($path, 0775, true);
        }
    }
}
