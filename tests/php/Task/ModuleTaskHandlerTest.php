<?php

declare(strict_types=1);

namespace App\Tests\Task;

use App\Http\AppContext;
use App\Http\ConfigCompiled;
use App\Http\Mail\MailService;
use App\Http\Module\ModuleRegistry;
use App\Http\Module\SiteModule;
use App\Http\Runtime\RuntimeAtomicWriter;
use App\Http\SiteDefinition;
use App\Http\Task\Publish\PublishTaskHandler;
use App\Http\Task\QueuedTask;
use App\Http\Task\TaskHandler;
use App\Http\Task\TaskResult;
use App\Http\Task\TaskRunner;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\Interfaces\RouteCollectorProxyInterface;

/**
 * Task-Handler aus Modulen: Der TaskRunner wählt sie nach Task-Typ neben
 * den Kern-Handlern; ein doppelter Typ bricht den Aufbau ab.
 */
final class ModuleTaskHandlerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/module-task-'
            . bin2hex(random_bytes(4));
        foreach (['/var/config', '/var/tasks/results'] as $dir) {
            mkdir($this->root . $dir, 0775, true);
        }
        $payload = [
            'pipeline_phase' => ['pipeline' => 'dev', 'phase' => 'runtime'],
            'values' => [
                'MAIL_STDOUT' => '1',
                'SMTP_FROM_NAME' => 'Test',
                'MAIL_TO_EMAIL' => 'a@example.invalid',
            ],
        ];
        file_put_contents(
            $this->root . '/var/config/config.json',
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function testRunnerChoosesModuleHandlerForItsType(): void
    {
        $handlers = (new ModuleRegistry(['ping' => PingModule::class]))
            ->taskHandlers(new AppContext(), [
                ['module' => 'ping', 'path' => '/ping'],
            ]);
        $runner = $this->runner(array_merge(
            [new PublishTaskHandler(new RuntimeAtomicWriter())],
            $handlers
        ));
        file_put_contents(
            $this->root . '/var/tasks/20261205T000000Z-ping.ini',
            "[task]\ntype=" . PingTaskHandler::TYPE . "\ntask_id=t1\n"
        );

        ob_start();
        try {
            $count = $runner->runPending();
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $count);
        self::assertSame(
            "ok\npong",
            file_get_contents($this->root . '/var/tasks/results/t1.result')
        );
    }

    public function testKnownModulesMatchRegistry(): void
    {
        self::assertSame(
            ModuleRegistry::NAMES,
            array_keys(ModuleRegistry::MODULES)
        );
        self::assertSame(ModuleRegistry::NAMES, SiteDefinition::KNOWN_MODULES);
    }

    public function testModuleWithoutHandlersAddsNone(): void
    {
        $handlers = (new ModuleRegistry())->taskHandlers(
            new AppContext(),
            [['module' => 'contact', 'path' => '/kontakt']]
        );

        self::assertSame([], $handlers);
    }

    public function testDuplicateTypeAbortsWithType(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Task-Typ ' . PingTaskHandler::TYPE);

        $this->runner([new PingTaskHandler(), new PingTaskHandler()]);
    }

    public function testModuleHandlerCollidingWithCoreTypeAborts(): void
    {
        $handlers = (new ModuleRegistry(['dup' => PublishTypeModule::class]))
            ->taskHandlers(new AppContext(), [
                ['module' => 'dup', 'path' => '/dup'],
            ]);

        try {
            $this->runner(array_merge(
                [new PublishTaskHandler(new RuntimeAtomicWriter())],
                $handlers
            ));
            self::fail('RuntimeException erwartet');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(
                'Task-Typ ' . PublishTaskHandler::TYPE . ' doppelt',
                $e->getMessage()
            );
        }
    }

    /** @param list<TaskHandler> $handlers */
    private function runner(array $handlers): TaskRunner
    {
        return new TaskRunner(
            $handlers,
            $this->root,
            new MailService(new ConfigCompiled($this->root)),
            new NullLogger(),
            new RuntimeAtomicWriter()
        );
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

final class PingTaskHandler implements TaskHandler
{
    public const TYPE = 'ping';

    /** @param list<string> $types */
    public function __construct(private readonly array $types = [self::TYPE])
    {
    }

    public function types(): array
    {
        return $this->types;
    }

    public function canHandle(string $type): bool
    {
        return in_array($type, $this->types(), true);
    }

    public function handle(QueuedTask $task, string $appRoot): TaskResult
    {
        return TaskResult::ok('pong');
    }
}

final class PingModule implements SiteModule
{
    /**
     * @param RouteCollectorProxyInterface<ContainerInterface|null> $routes
     * @param array<string, mixed> $entry
     */
    public function register(
        RouteCollectorProxyInterface $routes,
        AppContext $context,
        array $entry
    ): void {
    }

    /** @param array<string, mixed> $entry */
    public function taskHandlers(AppContext $context, array $entry): array
    {
        return [new PingTaskHandler()];
    }
}

final class PublishTypeModule implements SiteModule
{
    /**
     * @param RouteCollectorProxyInterface<ContainerInterface|null> $routes
     * @param array<string, mixed> $entry
     */
    public function register(
        RouteCollectorProxyInterface $routes,
        AppContext $context,
        array $entry
    ): void {
    }

    /** @param array<string, mixed> $entry */
    public function taskHandlers(AppContext $context, array $entry): array
    {
        return [new PingTaskHandler([PublishTaskHandler::TYPE])];
    }
}
