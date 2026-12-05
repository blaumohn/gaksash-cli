<?php

namespace App\Http\Task\Token;

use App\Http\Security\TokenIssuanceService;
use App\Http\Task\QueuedTask;
use App\Http\Task\TaskHandler;
use App\Http\Task\TaskResult;

/**
 * Task-Handler für die Token-Verwaltung: Task-Typen token_add, token_list
 * und token_revoke.
 */
final class TokenTaskHandler implements TaskHandler
{
    private const PREFIX = 'token_';

    public function __construct(
        private readonly TokenIssuanceService $issuanceService,
    ) {}

    public function canHandle(string $type): bool
    {
        return in_array($type, $this->types(), true);
    }

    public function handle(QueuedTask $task, string $appRoot): TaskResult
    {
        return match ($this->action($task->type())) {
            'add' => $this->handleAdd($task),
            'list' => $this->handleList($task),
            'revoke' => $this->handleRevoke($task),
            default => TaskResult::fail("Unbekannter Token-Task-Typ: {$task->type()}"),
        };
    }

    /** @return list<string> */
    private function types(): array
    {
        return array_map(
            fn (string $action): string => self::PREFIX . $action,
            ['add', 'list', 'revoke']
        );
    }

    private function action(string $type): string
    {
        return str_starts_with($type, self::PREFIX)
            ? substr($type, strlen(self::PREFIX))
            : '';
    }

    private function handleAdd(QueuedTask $task): TaskResult
    {
        $profile = $task->get('profile');
        $label = $task->get('label') !== '' ? $task->get('label') : null;
        $expiresAtRaw = $task->get('expires_at');
        $expiresAt = $expiresAtRaw !== '' ? (int) $expiresAtRaw : null;

        $token = $this->issuanceService->add($profile, $expiresAt, $label);
        return TaskResult::ok("Freigabe erzeugt für Profil {$profile}", $token);
    }

    private function handleList(QueuedTask $task): TaskResult
    {
        $entries = $this->issuanceService->list($task->get('profile'));
        $encoded = json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            return TaskResult::fail('Token-Liste konnte nicht serialisiert werden.');
        }
        return TaskResult::ok($encoded);
    }

    private function handleRevoke(QueuedTask $task): TaskResult
    {
        $profile = $task->get('profile');
        $identifier = $task->get('identifier');

        $removed = $this->issuanceService->revoke($profile, $identifier);
        return TaskResult::ok("{$removed} Freigabe(n) entfernt");
    }
}
