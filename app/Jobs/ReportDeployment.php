<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Notifications\DeploymentNotifier;
use App\Sites\GitHubDeployReporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Tells GitHub and the team about a deployment's new state, outside the request or task that changed it.
 */
class ReportDeployment implements ShouldQueue
{
    use Queueable;

    /** A notification sent twice is worse than one missed, so this is not retried. */
    public int $tries = 1;

    public function __construct(public int $deploymentId, public bool $notify = true) {}

    public function handle(GitHubDeployReporter $github, DeploymentNotifier $notifier): void
    {
        $deployment = Deployment::query()->with('site.installation', 'user')->find($this->deploymentId);

        if ($deployment === null || $deployment->site === null) {
            return;
        }

        // Reports for one deployment can be picked up by two workers at once; GitHub must get one record.
        Cache::lock('report-deployment:'.$deployment->id, 60)->block(30, fn () => $github->report($deployment->refresh()));

        if ($this->notify) {
            $notifier->notify($deployment);
        }
    }
}
