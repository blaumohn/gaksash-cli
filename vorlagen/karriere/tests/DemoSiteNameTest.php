<?php

declare(strict_types=1);

use App\Cli\Application;
use App\Cli\CliContext;
use App\Testing\Package;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Pipeline-Dateien dev und preview des Monorepos ergeben nach dem
 * Konfigurations-Build als SITE_NAME den Kurznamen (name_kurz) der
 * Karriere-Demo-Daten.
 */
final class DemoSiteNameTest extends TestCase
{
    private const CONFIG_DIR = 'src/resources/pipeline-config';
    private const PIPELINE_DIR = 'pipeline-config';
    private const DEMO_SITE_NAME = 'Alex B.';

    /** @var list<string> */
    private array $tempRoots = [];

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tempRoots);
    }

    public function testDevAndPreviewSiteNameEqualsNameKurz(): void
    {
        $site = Yaml::parseFile(VORLAGE_ROOT . '/fixtures/site/site.yaml');
        self::assertSame(self::DEMO_SITE_NAME, $site['name_kurz']);
        $root = $this->tempRoot();
        foreach (['dev', 'preview'] as $pipeline) {
            self::assertSame(
                self::DEMO_SITE_NAME,
                $this->buildValue($root, $pipeline),
                $pipeline
            );
        }
    }

    /** SITE_NAME nach dem Merge der Build-Phase. */
    private function buildValue(string $root, string $pipeline): string
    {
        $overrides = $pipeline === 'dev' ? [] : $this->fullOverrides();
        $app = new Application(new CliContext($root));
        $tester = new CommandTester($app->find('config'));
        $tester->execute([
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

    /** @return array<string, string> Pflichtwerte von preview */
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

    /**
     * Temp-Root mit Kopie des Manifests und der Pipeline-Dateien des
     * Monorepos, ohne lokale Schichten.
     */
    private function tempRoot(): string
    {
        $root = sys_get_temp_dir() . '/demo-site-name-'
            . bin2hex(random_bytes(6));
        $this->tempRoots[] = $root;
        foreach ([self::CONFIG_DIR, self::PIPELINE_DIR] as $dir) {
            (new Filesystem())->mirror(
                Package::root() . '/' . $dir,
                $root . '/' . $dir
            );
        }
        return $root;
    }
}
