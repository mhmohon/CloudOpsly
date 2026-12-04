<?php

namespace App\Agents;

use App\Enums\TaskStatus;
use App\Models\AiAgent;
use App\Models\Task;
use App\Tasks\TaskCallback;

/**
 * Forgets an agent once it is gone from the server. A failed removal leaves it listed as
 * failed, so it can be removed again.
 */
final class AgentRemoved implements TaskCallback
{
    public function handle(Task $task): void
    {
        $agent = AiAgent::query()->whereKey((int) ($task->meta['agent_id'] ?? 0))->first();

        if ($agent === null) {
            return;
        }

        if ($task->status === TaskStatus::Succeeded) {
            $agent->delete();
        } else {
            $agent->update(['status' => AiAgent::STATUS_FAILED]);
        }
    }
}
