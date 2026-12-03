<?php

namespace App\Servers;

use App\Models\Task;
use App\Tasks\TaskCallback;

/**
 * Records the PHP and Node.js versions on the server after a runtime change. The script
 * ends by listing everything installed, so the record also catches versions added by hand.
 * A failed change may have got half-way, so its list is recorded too when it got that far.
 */
final class RuntimesFinished implements TaskCallback
{
    /** The software keys the runtime list replaces. */
    public const KEYS = ['php', 'node', 'node_versions', 'defaults'];

    public function handle(Task $task): void
    {
        $server = $task->server;
        $facts = $task->facts();

        if ($server === null || ($facts['runtimes'] ?? null) !== 'listed') {
            return;
        }

        $listed = ProvisioningFinished::software($facts);
        $software = array_diff_key($server->software ?? [], array_flip(self::KEYS));

        foreach (self::KEYS as $key) {
            if (isset($listed[$key])) {
                $software[$key] = $listed[$key];
            }
        }

        $server->update(['software' => $software]);
    }
}
