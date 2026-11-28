<?php

namespace App\Console\Commands;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Tasks\TaskCallback;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Marks tasks as failed when their worker died without recording a result,
 * for example when the panel's machine restarted mid-task.
 */
#[Signature('panel:reap-tasks')]
#[Description('Fail tasks that have been running far longer than their timeout')]
class ReapStaleTasks extends Command
{
    /** Extra minutes allowed beyond a task's own timeout. */
    private const GRACE_MINUTES = 10;

    public function handle(): int
    {
        $reaped = 0;

        Task::query()
            ->where('status', TaskStatus::Running)
            ->get()
            ->filter(fn (Task $task) => $task->started_at !== null
                && $task->started_at->addSeconds($task->timeout)->addMinutes(self::GRACE_MINUTES)->isPast())
            ->each(function (Task $task) use (&$reaped) {
                $task->settleSteps(false);
                $task->forceFill([
                    'status' => TaskStatus::Failed,
                    'error' => 'The task stopped responding. The panel lost track of it, possibly because the queue worker restarted.',
                    'finished_at' => now(),
                ])->save();

                if ($task->on_finish !== null && is_subclass_of($task->on_finish, TaskCallback::class)) {
                    try {
                        app($task->on_finish)->handle($task);
                    } catch (Throwable $e) {
                        Log::error("Callback for reaped task {$task->id} failed.", ['exception' => $e]);
                    }
                }

                $reaped++;
            });

        $this->components->info("Marked {$reaped} stale task(s) as failed.");

        return self::SUCCESS;
    }
}
