<?php

namespace App\Servers;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Ssh\SshException;
use App\Tasks\TaskCallback;

/**
 * Records what an update task changed: the saved automatic-update settings, or
 * fresh server details so the page shows the new update count and restart notice.
 */
final class UpdatesFinished implements TaskCallback
{
    public function __construct(private ServerStats $stats) {}

    public function handle(Task $task): void
    {
        $server = $task->server;

        if ($server === null || $task->status !== TaskStatus::Succeeded) {
            return;
        }

        if (($task->meta['kind'] ?? null) === 'automatic-updates') {
            $server->update(['update_settings' => $task->meta['settings'] ?? null]);

            return;
        }

        try {
            $this->stats->refresh($server);
        } catch (SshException) {
            // The facts the task printed are enough to correct the count until the next refresh.
            $facts = $task->facts();
            $stats = $server->stats ?? [];

            if (isset($facts['updates_left'])) {
                $stats['updates'] = (int) $facts['updates_left'];
                $stats['security_updates'] = $task->meta['mode'] === 'security' ? 0 : ($stats['security_updates'] ?? null);
            }
            if (isset($facts['reboot_required'])) {
                $stats['reboot_required'] = $facts['reboot_required'] === '1';
            }

            $server->update(['stats' => $stats]);
        }
    }
}
