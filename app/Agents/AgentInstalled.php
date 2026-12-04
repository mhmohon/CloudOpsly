<?php

namespace App\Agents;

use App\Enums\TaskStatus;
use App\Models\AiAgent;
use App\Models\Task;
use App\Tasks\TaskCallback;

/**
 * Marks an agent ready, with the version installed, or failed so it can be installed again.
 */
final class AgentInstalled implements TaskCallback
{
    public function handle(Task $task): void
    {
        $agent = AiAgent::query()->whereKey((int) ($task->meta['agent_id'] ?? 0))->first();

        if ($agent === null || $agent->status === AiAgent::STATUS_REMOVING) {
            return;
        }

        $succeeded = $task->status === TaskStatus::Succeeded;
        $version = $task->facts()['agent_version'] ?? null;

        $agent->update([
            'status' => $succeeded ? AiAgent::STATUS_ACTIVE : AiAgent::STATUS_FAILED,
            'version' => $succeeded && $version !== '' ? $version : $agent->version,
        ]);
    }
}
