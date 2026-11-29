<?php

namespace App\Sites;

use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use InvalidArgumentException;

/**
 * Queues deploys and rollbacks. Deploys for one site run one at a time.
 */
class Deployer
{
    public function __construct(private SiteCreator $creator) {}

    /**
     * Deploy the latest commit on the site's branch.
     *
     * When a deploy is already waiting to start, no second one is queued: the
     * waiting one fetches the branch's newest commit when it runs anyway.
     *
     * A retry of a failed deploy ($retryOf) continues from the step that failed, in the
     * release folder that run left behind, as long as no other deploy has run since.
     *
     * @param  array{sha?: string, message?: string, author?: string}  $commit
     */
    public function deploy(Site $site, string $trigger, ?User $user = null, array $commit = [], ?Task $retryOf = null): Deployment
    {
        if ($site->repository === null) {
            throw new InvalidArgumentException('This site is not connected to a repository.');
        }

        $waiting = $site->deployments()
            ->where('status', DeploymentStatus::Queued)
            ->whereHas('task', fn ($query) => $query->where('status', 'pending'))
            ->latest('id')
            ->first();

        if ($waiting !== null) {
            if ($commit !== []) {
                $waiting->update([
                    'commit_sha' => $commit['sha'] ?? null,
                    'commit_message' => $commit['message'] ?? null,
                    'commit_author' => $commit['author'] ?? null,
                ]);
            }

            return $waiting;
        }

        $site->loadMissing('server', 'installation', 'daemons');

        // WordPress themes and plugins are copied into place rather than released, so they always deploy in full.
        $failed = $retryOf !== null && $site->type->usesReleases() ? $this->creator->resumableDeployment($site, $retryOf) : null;
        $resumeFrom = $failed !== null ? SiteScripts::resumeStep($site, $retryOf) : null;

        $deployment = $resumeFrom !== null
            ? $this->creator->continueDeployment($failed, $trigger, $user)
            : $this->creator->newDeployment($site, $trigger, $user, $commit);

        $task = Task::queue(
            server: $site->server,
            name: 'Deploy '.$site->domain,
            script: SiteScripts::deploy($site, $deployment, $this->creator->token($site), $resumeFrom),
            lockKey: $site->lockKey(),
            onFinish: DeploymentFinished::class,
            meta: ['kind' => 'deploy', 'site_id' => $site->id, 'deployment_id' => $deployment->id],
            timeout: 1800,
            user: $user,
            resumeFrom: $resumeFrom,
        );

        $deployment->update(['task_id' => $task->id]);

        return $deployment;
    }

    /**
     * Switch back to the release an earlier successful deployment produced.
     */
    public function rollback(Deployment $target, ?User $user = null): Deployment
    {
        $site = $target->site;

        if ($target->status !== DeploymentStatus::Succeeded || ! $site->type->usesReleases() || $site->status !== SiteStatus::Active) {
            throw new InvalidArgumentException('Only a successful deployment of an active site can be rolled back to.');
        }

        $site->loadMissing('server', 'daemons');

        $deployment = Deployment::create([
            'site_id' => $site->id,
            'user_id' => $user?->id,
            'rollback_of_id' => $target->id,
            'trigger' => Deployment::TRIGGER_ROLLBACK,
            'status' => DeploymentStatus::Queued,
            'release' => $target->release,
            'commit_sha' => $target->commit_sha,
            'commit_message' => $target->commit_message,
            'commit_author' => $target->commit_author,
        ]);

        $task = Task::queue(
            server: $site->server,
            name: 'Roll back '.$site->domain,
            script: SiteScripts::rollback($site, $target->release),
            lockKey: $site->lockKey(),
            onFinish: DeploymentFinished::class,
            meta: ['kind' => 'rollback', 'site_id' => $site->id, 'deployment_id' => $deployment->id],
            timeout: 300,
            user: $user,
        );

        $deployment->update(['task_id' => $task->id]);

        return $deployment;
    }

    /**
     * Releases still on the server, newest first: the ones a rollback can switch to.
     *
     * @return list<string>
     */
    public static function retainedReleases(Site $site): array
    {
        return array_values($site->deployments()
            ->where('status', DeploymentStatus::Succeeded)
            ->whereNull('rollback_of_id')
            ->latest('id')
            ->limit(Site::KEEP_RELEASES)
            ->pluck('release')
            ->map(fn (mixed $release) => (string) $release)
            ->all());
    }
}
