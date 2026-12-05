<?php

namespace App\Http\Task;

interface TaskHandler
{
    /**
     * Task-Typen, die der Handler bearbeitet. Ein Typ gehört genau einem
     * Handler; der TaskRunner bricht beim Aufbau sonst ab.
     *
     * @return list<string>
     */
    public function types(): array;

    /** Aus types() abgeleitet. */
    public function canHandle(string $type): bool;

    public function handle(QueuedTask $task, string $appRoot): TaskResult;
}
