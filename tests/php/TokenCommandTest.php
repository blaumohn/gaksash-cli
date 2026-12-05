<?php

declare(strict_types=1);

use App\Cli\Application;
use App\Cli\CliContext;
use App\Cli\Command\TokenCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

final class TokenCommandTest extends TestCase
{
    public function testCommandDefinition(): void
    {
        $definition = (new TokenCommand($this->context()))->getDefinition();

        self::assertTrue($definition->hasArgument('pipeline'));
        self::assertTrue($definition->hasArgument('action'));
        self::assertTrue($definition->hasArgument('profile'));
        self::assertTrue($definition->hasArgument('value'));
        self::assertTrue($definition->hasOption('label'));
        self::assertTrue($definition->hasOption('ttl-days'));
        self::assertTrue($definition->hasOption('no-expiry'));
    }

    public function testRejectsUnknownAction(): void
    {
        $tester = $this->tester();
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'action'   => 'invalid',
        ]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Usage:', $tester->getDisplay());
    }

    public function testRejectsMissingProfile(): void
    {
        $root = $this->makeTempRoot();
        $tester = $this->testerForRoot($root);
        $exitCode = $tester->execute(['pipeline' => 'dev', 'action' => 'add']);
        $this->removeDir($root);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Profil', $tester->getDisplay());
    }

    public function testAddsTokensLocallyForDevPipeline(): void
    {
        $root = $this->makeTempRoot();
        file_put_contents($root . '/var/cache/html/privat-default.de.html', '<html/>');

        $tester = $this->testerForRoot($root);
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'action'   => 'add',
            'profile'  => 'default',
        ]);
        $this->removeDir($root);

        self::assertSame(0, $exitCode);
        self::assertNotEmpty(trim($tester->getDisplay()), 'Kein Token ausgegeben');
    }

    public function testAddRejectsUnknownProfile(): void
    {
        $root = $this->makeTempRoot();
        $tester = $this->testerForRoot($root);
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'action'   => 'add',
            'profile'  => 'nichtvorhanden',
        ]);
        $this->removeDir($root);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            "Profil 'nichtvorhanden' hat keine Seite.",
            $tester->getDisplay()
        );
    }

    public function testAddIsAdditiveAcrossInvocations(): void
    {
        $root = $this->makeTempRoot();
        file_put_contents($root . '/var/cache/html/privat-default.de.html', '<html/>');
        $tester = $this->testerForRoot($root);

        $tester->execute(['pipeline' => 'dev', 'action' => 'add', 'profile' => 'default']);
        $tester->execute(['pipeline' => 'dev', 'action' => 'add', 'profile' => 'default']);

        $listTester = $this->testerForRoot($root);
        $listTester->execute(['pipeline' => 'dev', 'action' => 'list', 'profile' => 'default']);
        $output = $listTester->getDisplay();
        $this->removeDir($root);

        self::assertSame(2, substr_count($output, 'label='));
    }

    public function testListReportsNoSharesForUnknownProfile(): void
    {
        $root = $this->makeTempRoot();
        $tester = $this->testerForRoot($root);
        $exitCode = $tester->execute(['pipeline' => 'dev', 'action' => 'list', 'profile' => 'unbekannt']);
        $this->removeDir($root);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Keine Freigaben', $tester->getDisplay());
    }

    public function testListAndRevokeRunWithoutTemplate(): void
    {
        $root = $this->makeTempRoot();
        $this->removeDir($root . '/vorlagen');

        $list = $this->testerForRoot($root);
        $listCode = $list->execute(['pipeline' => 'dev', 'action' => 'list', 'profile' => 'default']);
        $revoke = $this->testerForRoot($root);
        $revokeCode = $revoke->execute([
            'pipeline' => 'dev',
            'action'   => 'revoke',
            'profile'  => 'default',
            'value'    => 'firma-x',
        ]);
        $this->removeDir($root);

        self::assertSame(0, $listCode, $list->getDisplay());
        self::assertStringContainsString('Keine Freigaben', $list->getDisplay());
        self::assertSame(1, $revokeCode);
        self::assertStringContainsString('Keine passende Freigabe', $revoke->getDisplay());
    }

    public function testRevokeByLabelRemovesShare(): void
    {
        $root = $this->makeTempRoot();
        file_put_contents($root . '/var/cache/html/privat-default.de.html', '<html/>');
        $addTester = $this->testerForRoot($root);
        $addTester->execute([
            'pipeline' => 'dev',
            'action'   => 'add',
            'profile'  => 'default',
            '--label'  => 'firma-x',
        ]);

        $revokeTester = $this->testerForRoot($root);
        $exitCode = $revokeTester->execute([
            'pipeline' => 'dev',
            'action'   => 'revoke',
            'profile'  => 'default',
            'value'    => 'firma-x',
        ]);
        $this->removeDir($root);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('1 Freigabe(n) entfernt', $revokeTester->getDisplay());
    }

    public function testRevokeWithoutMatchFails(): void
    {
        $root = $this->makeTempRoot();
        file_put_contents($root . '/var/cache/html/privat-default.de.html', '<html/>');
        $addTester = $this->testerForRoot($root);
        $addTester->execute(['pipeline' => 'dev', 'action' => 'add', 'profile' => 'default']);

        $revokeTester = $this->testerForRoot($root);
        $exitCode = $revokeTester->execute([
            'pipeline' => 'dev',
            'action'   => 'revoke',
            'profile'  => 'default',
            'value'    => 'nichtvorhanden',
        ]);
        $this->removeDir($root);

        self::assertSame(1, $exitCode);
    }

    public function testRemoteTaskArgsUseTokenTaskTypes(): void
    {
        $command = new TokenCommand($this->context());
        $build = new \ReflectionMethod($command, 'buildTaskArgs');
        $output = new BufferedOutput();
        $input = static fn (array $values): ArrayInput => new ArrayInput(
            ['pipeline' => 'prod', 'action' => 'add', 'profile' => 'demo'] + $values,
            $command->getDefinition()
        );

        self::assertSame(
            ['token_add', '--profile', 'demo', '--label', 'firma-x'],
            $build->invoke($command, 'add', 'demo', $input(['--label' => 'firma-x', '--no-expiry' => true]), $output)
        );
        self::assertSame(
            ['token_list', '--profile', 'demo'],
            $build->invoke($command, 'list', 'demo', $input([]), $output)
        );
        self::assertSame(
            ['token_revoke', '--profile', 'demo', '--identifier', 'firma-x'],
            $build->invoke($command, 'revoke', 'demo', $input(['value' => 'firma-x']), $output)
        );
    }

    private function tester(): CommandTester
    {
        $command = (new Application($this->context()))->find('token');
        return new CommandTester($command);
    }

    private function testerForRoot(string $root): CommandTester
    {
        $command = (new Application(new CliContext($root)))->find('token');
        return new CommandTester($command);
    }

    /**
     * Temp-Root mit Manifest des Gerüsts, Pipeline-Datei dev der
     * Testinstanz und Site-Definition der Testvorlage unter vorlage/.
     */
    private function makeTempRoot(): string
    {
        $repo = dirname(__DIR__, 2);
        $root = sys_get_temp_dir() . '/token-cmd-'
            . bin2hex(random_bytes(4));
        $manifest = '/src/resources/pipeline-config';
        mkdir($root . $manifest, 0775, true);
        $yamls = glob($repo . $manifest . '/*.yaml') ?: [];
        foreach ($yamls as $file) {
            copy($file, $root . $manifest . '/' . basename($file));
        }
        $dirs = [
            '/pipeline-config',
            '/vorlage/build',
            '/src/resources/schemas',
            '/var/cache/html',
            '/var/state/tokens',
            '/var/state/locks',
        ];
        foreach ($dirs as $dir) {
            mkdir($root . $dir, 0775, true);
        }
        $schema = '/src/resources/schemas/site.schema.json';
        $files = [
            '/tests/instanz/dev.yaml' => '/pipeline-config/dev.yaml',
            '/tests/vorlage/build/site.yaml' => '/vorlage/build/site.yaml',
            $schema => $schema,
        ];
        foreach ($files as $source => $target) {
            copy($repo . $source, $root . $target);
        }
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

    private function context(): CliContext
    {
        return new CliContext(dirname(__DIR__, 2));
    }
}
