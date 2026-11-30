<?php

namespace App\Backups;

use App\Enums\TaskStatus;
use App\Models\Alert;
use App\Models\Backup;
use App\Models\Task;
use App\Monitoring\Alerts;
use App\Tasks\TaskCallback;

/**
 * Records how a backup run ended, removes backups beyond what the plan keeps, and
 * raises an alert when a run fails, resolved by the next one that works.
 */
final class BackupFinished implements TaskCallback
{
    public function __construct(private Alerts $alerts) {}

    public function handle(Task $task): void
    {
        $backup = Backup::query()->with('plan.storage', 'plan.server')->find((int) ($task->meta['backup_id'] ?? 0));

        if ($backup === null || $backup->plan === null) {
            return;
        }

        $succeeded = $task->status === TaskStatus::Succeeded;
        $facts = $task->facts();
        $files = $backup->files;

        foreach ($files as $index => $file) {
            $files[$index]['size'] = isset($facts["size.{$index}"]) ? (int) $facts["size.{$index}"] : null;
        }

        $backup->update([
            'status' => $succeeded ? Backup::SUCCEEDED : Backup::FAILED,
            'files' => $files,
            'size_bytes' => array_sum(array_map(fn (array $file) => (int) $file['size'], $files)) ?: null,
            'error' => $succeeded ? null : ($task->error ?? 'The backup failed.'),
            'finished_at' => now(),
        ]);

        $plan = $backup->plan;
        $key = "backup:{$plan->id}:failed";

        if (! $succeeded) {
            $this->alerts->raise($key, 'backup', Alert::CRITICAL, "The backup \"{$plan->name}\" failed",
                ($task->error ?? 'The backup task failed.').' Its output is in the activity list. Until a backup works, the newest copy is from '
                    .($plan->backups()->where('status', Backup::SUCCEEDED)->latest('id')->first()?->created_at?->toDayDateTimeString() ?? 'no earlier run').'.',
                server: $plan->server);

            return;
        }

        $this->alerts->resolve($key);
        $this->prune($backup);
    }

    /**
     * Keep the plan's newest successful backups; remove older ones from the bucket.
     * Failed runs are removed once a newer run has worked.
     */
    private function prune(Backup $latest): void
    {
        $plan = $latest->plan;
        $keepIds = $plan->backups()->where('status', Backup::SUCCEEDED)->latest('id')->limit($plan->keep)->pluck('id');

        $old = $plan->backups()
            ->whereNotIn('id', $keepIds)
            ->where('status', '!=', Backup::RUNNING)
            ->where('id', '<', $latest->id)
            ->get();

        foreach ($old as $backup) {
            app(BackupDeleter::class)->delete($backup);
        }
    }
}
