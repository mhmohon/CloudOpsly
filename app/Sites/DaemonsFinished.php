<?php

namespace App\Sites;

use App\Enums\TaskStatus;
use App\Models\Daemon;
use App\Models\Task;
use App\Tasks\TaskCallback;

final class DaemonsFinished implements TaskCallback
{
    public function handle(Task $task): void
    {
        Daemon::query()
            ->where('site_id', $task->meta['site_id'] ?? null)
            ->update(['status' => $task->status === TaskStatus::Succeeded ? 'running' : 'failed']);
    }
}
