<?php

declare(strict_types=1);

use App\Cli\Application;
use App\Cli\CliContext;
use Gaksash\Runtime\TemplateRoot;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * cli template <PIPELINE> root [WERT] wendet die Regeln von
 * TemplateRoot an. Jeder Fehlerfall läuft einzeln, damit kein
 * gemeinsamer Fehlergrund einen anderen verdeckt.
 */
final class TemplateRootCommandTest extends TestCase
{
    private const CONFIG_DIR = 'src/resources/pipeline-config';
    private const PIPELINE_DIR = 'pipeline-config';
    private const OTHER = 'vorlagen/andere';

    private string $base;
    private string $appRoot;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/template-root-command-'
            . bin2hex(random_bytes(6));
        $this->appRoot = $this->base . '/app';
        $fs = new Filesystem();
        foreach ([self::CONFIG_DIR, self::PIPELINE_DIR] as $dir) {
            $fs->mirror(
                dirname(__DIR__, 2) . '/' . $dir,
                $this->appRoot . '/' . $dir
            );
        }
        $fs->mkdir([
            $this->appRoot . '/' . self::OTHER,
            $this->appRoot . '/public/vorlage',
            $this->base . '/aussen',
        ]);
        symlink(
            '../../aussen',
            $this->appRoot . '/vorlagen/link-aussen'
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->base);
    }

    public function testRootPrintsCanonicalPathOfValidValue(): void
    {
        $tester = $this->runTemplate(
            ['task' => 'root', 'value' => self::OTHER]
        );

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(
            realpath($this->appRoot . '/' . self::OTHER) . "\n",
            $tester->getDisplay()
        );
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testRootWithoutValueUsesPipelineConfig(): void
    {
        $tester = $this->runTemplate(
            ['task' => 'root'],
            ['TEMPLATE_PATH' => self::OTHER]
        );

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(
            realpath($this->appRoot . '/' . self::OTHER) . "\n",
            $tester->getDisplay()
        );
    }

    public function testRootRejectsEmptyValue(): void
    {
        $this->assertRejected('');
    }

    public function testRootRejectsAbsolutePathInsideAppRoot(): void
    {
        $absolute = $this->appRoot . '/' . self::OTHER;
        self::assertDirectoryExists($absolute);
        $this->assertRejected($absolute);
    }

    public function testRootRejectsDotDotSegment(): void
    {
        $this->assertRejected('vorlagen/../' . self::OTHER);
    }

    public function testRootRejectsSymlinkOutsideAppRoot(): void
    {
        self::assertDirectoryExists($this->base . '/aussen');
        $this->assertRejected('vorlagen/link-aussen');
    }

    public function testRootRejectsDirectoryBelowPublic(): void
    {
        $this->assertRejected('public/vorlage');
    }

    public function testRootRejectsMissingRelativePath(): void
    {
        $this->assertRejected('vorlagen/fehlt');
    }

    public function testUnknownTaskPrintsUsageWithBothTasks(): void
    {
        $tester = $this->runTemplate(['task' => 'unbekannt']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            'Usage: template <PIPELINE> '
                . '[validate|lint-css|root [WERT]|watch]',
            $tester->getDisplay()
        );
    }

    private function assertRejected(string $value): void
    {
        $tester = $this->runTemplate(
            ['task' => 'root', 'value' => $value]
        );

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame(
            $this->expectedMessage($value) . "\n",
            $tester->getErrorOutput()
        );
        self::assertSame('', $tester->getDisplay());
    }

    private function expectedMessage(string $value): string
    {
        try {
            TemplateRoot::resolve($this->appRoot, $value);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        self::fail('TemplateRoot nimmt den Wert an: ' . $value);
    }

    /**
     * @param array<string, string> $input
     * @param array<string, string> $overrides
     */
    private function runTemplate(
        array $input,
        array $overrides = []
    ): CommandTester {
        $app = new Application(new CliContext($this->appRoot));
        $tester = new CommandTester($app->find('template'));
        $args = ['pipeline' => 'dev'] + $input;
        if ($overrides !== []) {
            $args['--overrides'] = json_encode($overrides);
        }
        $tester->execute($args, ['capture_stderr_separately' => true]);
        return $tester;
    }
}
