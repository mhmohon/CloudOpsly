<?php

namespace App\Sites;

use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Enums\TaskStatus;
use App\Jobs\CheckAutoDeploy;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\RedisUser;
use App\Models\Site;
use App\Models\Task;
use App\Tasks\TaskCallback;

/**
 * Records the outcome of a site's first setup.
 */
final class SiteSetupFinished implements TaskCallback
{
    public function handle(Task $task): void
    {
        $site = Site::query()->whereKey((int) ($task->meta['site_id'] ?? 0))->first();

        if ($site === null || $site->setup_task_id !== $task->id) {
            return;
        }

        $succeeded = $task->status === TaskStatus::Succeeded;
        $facts = $task->facts();

        $database = $site->database;
        if ($database !== null && $database->status === Database::STATUS_CREATING) {
            $created = $task->stepStatus('Creating the database') === Task::STEP_DONE;
            $database->update(['status' => $created ? Database::STATUS_ACTIVE : Database::STATUS_FAILED]);
        }

        $redis = $site->redisUser;
        if ($redis !== null && $redis->status === RedisUser::STATUS_CREATING) {
            $created = $task->stepStatus('Creating the Redis user') === Task::STEP_DONE;
            $redis->update(['status' => $created ? RedisUser::STATUS_ACTIVE : RedisUser::STATUS_FAILED]);
        }

        $deployment = Deployment::query()->whereKey((int) ($task->meta['deployment_id'] ?? 0))->first();
        if ($deployment !== null) {
            DeploymentFinished::record($deployment, $task);
        }

        $site->update([
            'status' => $succeeded ? SiteStatus::Active : SiteStatus::Failed,
            ...SslFinished::attributes($facts),
        ]);

        // A newly connected repository: make sure its pushes will reach the panel and deploy.
        if ($succeeded && $site->auto_deploy && $site->repository !== null && $site->github_installation_id !== null) {
            CheckAutoDeploy::dispatch($site->id);
        }

        // A WordPress theme or plugin in GitHub is deployed once WordPress itself is installed.
        if ($succeeded && $site->type === SiteType::WordPress && $site->repository !== null) {
            app(Deployer::class)->deploy($site, Deployment::TRIGGER_CREATE, $task->user);
        }
    }
}
