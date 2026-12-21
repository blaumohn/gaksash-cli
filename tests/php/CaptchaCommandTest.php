<?php

declare(strict_types=1);

namespace Tests\Php;

use App\Cli\Application;
use App\Cli\CliContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CaptchaCommandTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = $this->makeTempRoot();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function testCleanupDeletesExpiredAndUsedFiles(): void
    {
        $dir = $this->root . '/var/tmp/captcha';
        $this->writeCaptcha($dir, 'expired', time() - 10, null);
        $this->writeCaptcha($dir, 'used', time() + 600, time() - 5);
        $this->writeCaptcha($dir, 'valid', time() + 600, null);

        $tester = $this->tester();
        $exitCode = $tester->execute(['pipeline' => 'dev']);

        self::assertSame(0, $exitCode);
        self::assertFileDoesNotExist($dir . '/expired.json');
        self::assertFileDoesNotExist($dir . '/used.json');
        self::assertFileExists($dir . '/valid.json');
        self::assertStringContainsString(
            'Deleted 2 expired CAPTCHA files.',
            $tester->getDisplay()
        );
    }

    public function testRejectsUnknownActionWithoutDeleting(): void
    {
        $dir = $this->root . '/var/tmp/captcha';
        $this->writeCaptcha($dir, 'expired', time() - 10, null);

        $tester = $this->tester();
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'action'   => 'invalid',
        ]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            'Usage: captcha',
            $tester->getDisplay()
        );
        self::assertFileExists($dir . '/expired.json');
    }

    private function tester(): CommandTester
    {
        $app = new Application(new CliContext($this->root));
        return new CommandTester($app->find('captcha'));
    }

    private function writeCaptcha(
        string $dir,
        string $id,
        int $expiresAt,
        ?int $usedAt
    ): void {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $data = [
            'captcha_id'    => $id,
            'solution_text' => 'ABC234',
            'ip_hash'       => 'hash',
            'created_at'    => $expiresAt - 600,
            'expires_at'    => $expiresAt,
            'used_at'       => $usedAt,
            'fail_count'    => 0,
        ];
        file_put_contents(
            $dir . '/' . $id . '.json',
            json_encode($data) . "\n"
        );
    }

    /**
     * Temp-Root mit Manifest des Gerüsts und Pipeline-Datei dev
     * der Testinstanz.
     */
    private function makeTempRoot(): string
    {
        $repo = dirname(__DIR__, 2);
        $root = sys_get_temp_dir() . '/captcha-cmd-'
            . bin2hex(random_bytes(4));
        $manifest = '/src/resources/pipeline-config';
        mkdir($root . $manifest, 0775, true);
        $yamls = glob($repo . $manifest . '/*.yaml') ?: [];
        foreach ($yamls as $file) {
            copy($file, $root . $manifest . '/' . basename($file));
        }
        $dirs = ['/pipeline-config', '/var/state/locks'];
        foreach ($dirs as $dir) {
            mkdir($root . $dir, 0775, true);
        }
        copy(
            $repo . '/tests/instanz/dev.yaml',
            $root . '/pipeline-config/dev.yaml'
        );
        return $root;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
