<?php

namespace App\Sites;

use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Jobs\ReportDeployment;
use App\Models\Deployment;
use App\Models\Task;
use App\Tasks\TaskCallback;

/**
 * Records a deploy or rollback: its commit, and which release the site now serves.
 */
final class DeploymentFinished implements TaskCallback
{
    public function handle(Task $task): void
    {
        $deployment = Deployment::query()->whereKey((int) ($task->meta['deployment_id'] ?? 0))->first();

        if ($deployment !== null) {
            self::record($deployment, $task);
        }
    }

    public static function record(Deployment $deployment, Task $task): void
    {
        $facts = $task->facts();
        $succeeded = $task->status === TaskStatus::Succeeded;

        $deployment->update([
            'status' => $succeeded ? DeploymentStatus::Succeeded : DeploymentStatus::Failed,
            'commit_sha' => ($facts['commit'] ?? '') !== '' ? $facts['commit'] : $deployment->commit_sha,
            'commit_message' => $facts['commit_message'] ?? $deployment->commit_message,
            'commit_author' => $facts['commit_author'] ?? $deployment->commit_author,
        ]);

        // The script reports the release that is live afterwards, including after switching back.
        if (isset($facts['release'])) {
            $deployment->site->update(['current_release' => $facts['release']]);
        }

        ReportDeployment::dispatch($deployment->id);
    }
}
