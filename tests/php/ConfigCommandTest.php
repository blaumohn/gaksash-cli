<?php

declare(strict_types=1);

use App\Cli\Application;
use App\Cli\CliContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

final class ConfigCommandTest extends TestCase
{
    private const CONFIG_DIR = 'src/resources/pipeline-config';
    private const MISSING_SITE_NAME =
        'Fehlende Pflicht-Variable: SITE_NAME';
    private const LOCAL_PROD = '/.local/prod.yaml';
    private const FIXTURE_SITE =
        'vorlagen/karriere/fixtures/site/site.yaml';
    private const DEMO_SITE_NAME = 'Alex B.';

    /** @var list<string> */
    private array $tempRoots = [];

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tempRoots);
    }

    public function testGetReturnsDeployValueFromManifestDefault(): void
    {
        $tester = $this->tester();
        $exitCode = $tester->execute([
            'pipeline'    => 'preview',
            'action'      => 'get',
            'arg1'        => 'SFTP_PORT',
            '--phase'     => 'deploy',
            '--overrides' => json_encode($this->fullOverrides()),
        ]);
        self::assertSame(0, $exitCode);
        self::assertSame('22', trim($tester->getDisplay()));
    }

    public function testGetReturnsCliOverrideForDeploySecret(): void
    {
        $tester = $this->tester();
        $exitCode = $tester->execute([
            'pipeline'    => 'preview',
            'action'      => 'get',
            'arg1'        => 'SFTP_HOST',
            '--phase'     => 'deploy',
            '--overrides' => json_encode(array_merge($this->fullOverrides(), ['SFTP_HOST' => 'override-host'])),
        ]);
        self::assertSame(0, $exitCode);
        self::assertSame('override-host', trim($tester->getDisplay()));
    }

    public function testGetFailsWithoutPhaseOption(): void
    {
        $tester = $this->tester();
        $exitCode = $tester->execute([
            'pipeline' => 'preview',
            'action'   => 'get',
            'arg1'     => 'SFTP_HOST',
        ]);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('--phase fehlt. Beispiel: --phase runtime', $tester->getDisplay());
    }

    public function testLintValidatesFullPipeline(): void
    {
        $tester = $this->tester();
        $exitCode = $tester->execute([
            'pipeline'    => 'preview',
            'action'      => 'lint',
            '--overrides' => json_encode($this->fullOverrides()),
        ]);
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Config OK. Pipeline: preview', $tester->getDisplay());
    }

    public function testInitFailsWhenLocalConfigAlreadyExists(): void
    {
        $root = $this->tempRoot();
        $localFile = $root . self::LOCAL_PROD;
        mkdir(dirname($localFile));
        file_put_contents($localFile, "app:\n  APP_ROOT_URL: existing\n");
        $tester = $this->runIn($root, [
            'pipeline' => 'prod',
            'action'   => 'init',
        ]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            'Config-Datei existiert bereits',
            $tester->getDisplay()
        );
    }

    public function testProdLintFailsWithoutSiteName(): void
    {
        $tester = $this->runIn($this->tempRoot(), [
            'pipeline'    => 'prod',
            'action'      => 'lint',
            '--overrides' => json_encode($this->fullOverrides()),
        ]);
        $this->assertMissingSiteName($tester);
    }

    public function testProdGetForSetupFailsWithoutSiteName(): void
    {
        $tester = $this->runIn($this->tempRoot(), [
            'pipeline'    => 'prod',
            'action'      => 'get',
            'arg1'        => 'TEMPLATE_PATH',
            '--phase'     => 'setup',
            '--overrides' => json_encode($this->fullOverrides()),
        ]);
        $this->assertMissingSiteName($tester);
    }

    public function testProdLintSucceedsWithSiteName(): void
    {
        $overrides = $this->fullOverrides();
        $overrides['SITE_NAME'] = 'Schuh-Studio Probe';
        $tester = $this->runIn($this->tempRoot(), [
            'pipeline'    => 'prod',
            'action'      => 'lint',
            '--overrides' => json_encode($overrides),
        ]);
        $display = $tester->getDisplay();
        self::assertSame(0, $tester->getStatusCode(), $display);
        self::assertStringContainsString(
            'Config OK. Pipeline: prod',
            $display
        );
    }

    public function testPreviewLintTakesSiteNameFromPipelineFile(): void
    {
        $root = $this->tempRoot();
        $tester = $this->runIn($root, [
            'pipeline'    => 'preview',
            'action'      => 'lint',
            '--overrides' => json_encode($this->fullOverrides()),
        ]);
        $display = $tester->getDisplay();
        self::assertSame(0, $tester->getStatusCode(), $display);

        $value = $this->buildValue($root, 'preview');
        self::assertSame(self::DEMO_SITE_NAME, $value);
    }

    public function testDevAndPreviewSiteNameEqualsNameKurz(): void
    {
        $root = $this->tempRoot();
        $site = Yaml::parseFile(
            $this->repoRoot() . '/' . self::FIXTURE_SITE
        );
        self::assertSame(self::DEMO_SITE_NAME, $site['name_kurz']);
        foreach (['dev', 'preview'] as $pipeline) {
            $value = $this->buildValue($root, $pipeline);
            self::assertSame(self::DEMO_SITE_NAME, $value, $pipeline);
        }
    }

    public function testProdInitWritesSiteNameWithComments(): void
    {
        $root = $this->tempRoot();
        $tester = $this->runIn($root, [
            'pipeline' => 'prod',
            'action'   => 'init',
        ]);
        $display = $tester->getDisplay();
        self::assertSame(0, $tester->getStatusCode(), $display);

        $meta = $this->siteNameMeta();
        $yaml = (string) file_get_contents($root . self::LOCAL_PROD);
        $block = $this->siteBlock($yaml);
        self::assertContains('  SITE_NAME: ""', $block);
        self::assertContains('  # ' . $meta['desc'], $block);
        $example = '  # Beispiel: ' . $meta['example'];
        self::assertContains($example, $block);
    }

    public function testInitKeepsExistingProdFileAndLintFails(): void
    {
        $root = $this->tempRoot();
        $file = $root . self::LOCAL_PROD;
        $existing = "app:\n  APP_ROOT_URL: \"https://x.invalid\"\n";
        mkdir(dirname($file));
        file_put_contents($file, $existing);

        $init = $this->runIn($root, [
            'pipeline' => 'prod',
            'action'   => 'init',
        ]);
        self::assertSame(1, $init->getStatusCode());
        self::assertStringContainsString(
            'Config-Datei existiert bereits',
            $init->getDisplay()
        );
        self::assertSame($existing, file_get_contents($file));

        $overrides = $this->fullOverrides();
        unset($overrides['APP_ROOT_URL']);
        $lint = $this->runIn($root, [
            'pipeline'    => 'prod',
            'action'      => 'lint',
            '--overrides' => json_encode($overrides),
        ]);
        $this->assertMissingSiteName($lint);
    }

    private function fullOverrides(): array
    {
        return [
            'APP_ROOT_URL'       => 'https://example.invalid',
            'MAIL_TO_EMAIL'      => 'test@example.invalid',
            'SMTP_HOST'          => 'smtp.example.invalid',
            'SMTP_USER'          => 'testuser',
            'SMTP_PASS'          => 'testpass',
            'SMTP_FROM_EMAIL'    => 'from@example.invalid',
            'SFTP_SERVER_DIR'    => '/deploy/preview',
            'SFTP_HOST'          => 'sftp.example.invalid',
            'SFTP_USER'          => 'sftpuser',
            'SFTP_PASS'          => 'sftppass',
            'SSH_KNOWN_HOST_LINE' => 'sftp.example.invalid ssh-rsa AAAA',
        ];
    }

    private function assertMissingSiteName(CommandTester $tester): void
    {
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            self::MISSING_SITE_NAME,
            $tester->getDisplay()
        );
    }

    private function buildValue(string $root, string $pipeline): string
    {
        $overrides = $pipeline === 'dev' ? [] : $this->fullOverrides();
        $tester = $this->runIn($root, [
            'pipeline'    => $pipeline,
            'action'      => 'get',
            'arg1'        => 'SITE_NAME',
            '--phase'     => 'build',
            '--overrides' => json_encode($overrides),
        ]);
        $display = $tester->getDisplay();
        self::assertSame(0, $tester->getStatusCode(), $display);
        return $display;
    }

    /** @return array{desc: string, example: string} */
    private function siteNameMeta(): array
    {
        $manifest = Yaml::parseFile(
            $this->repoRoot() . '/' . self::CONFIG_DIR
                . '/manifest.yaml'
        );
        $site = $manifest['variable-groups']['site'];
        $meta = $site['SITE_NAME']['meta'];
        return [
            'desc'    => (string) $meta['desc'],
            'example' => (string) $meta['example'],
        ];
    }

    /** @return list<string> eingerückte Zeilen unter site: */
    private function siteBlock(string $yaml): array
    {
        $block = [];
        $inside = false;
        foreach (explode("\n", $yaml) as $line) {
            $topLevel = $line !== '' && $line[0] !== ' ';
            $inside = $topLevel ? $line === 'site:' : $inside;
            if ($inside && !$topLevel) {
                $block[] = $line;
            }
        }
        return $block;
    }

    /** Temp-Root mit Kopie der Pipeline-Konfiguration. */
    private function tempRoot(): string
    {
        $root = sys_get_temp_dir() . '/config-command-'
            . bin2hex(random_bytes(6));
        $this->tempRoots[] = $root;
        (new Filesystem())->mirror(
            $this->repoRoot() . '/' . self::CONFIG_DIR,
            $root . '/' . self::CONFIG_DIR
        );
        return $root;
    }

    /** @param array<string, mixed> $input */
    private function runIn(string $root, array $input): CommandTester
    {
        $app = new Application(new CliContext($root));
        $tester = new CommandTester($app->find('config'));
        $tester->execute($input);
        return $tester;
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function tester(): CommandTester
    {
        $command = (new Application($this->context()))->find('config');
        return new CommandTester($command);
    }

    private function context(): CliContext
    {
        return new CliContext(dirname(__DIR__, 2));
    }
}
