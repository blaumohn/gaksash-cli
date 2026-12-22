<?php

namespace Testvorlage\Runtime;

use Gaksash\Runtime\Task\QueuedTask;
use Gaksash\Runtime\Task\TaskHandler;
use Gaksash\Runtime\Task\TaskResult;

/** Aufgabe angebot: Ergebnis ist der Wert des Schlüssels argument. */
final class AngebotTaskHandler implements TaskHandler
{
    public const TYPE = 'angebot';
    public const ARGUMENT = 'argument';

    public function types(): array
    {
        return [self::TYPE];
    }

    public function canHandle(string $type): bool
    {
        return $type === self::TYPE;
    }

    public function handle(
        QueuedTask $task,
        string $appRoot
    ): TaskResult {
        return TaskResult::ok($task->get(self::ARGUMENT));
    }
}
