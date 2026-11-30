<?php

namespace App\Sites;

use App\Enums\DeploymentStatus;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\Models\Deployment;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;

/**
 * Shows each deploy on GitHub: a commit status (the tick or cross beside the commit)
 * and a deployment record, which lists the site under the repository's environments.
 *
 * Only for sites connected through the GitHub App, since writing needs its token. An
 * installation without the permission is skipped; GitHub refusing is logged, never fatal.
 */
class GitHubDeployReporter
{
    public function __construct(private GitHubClient $github) {}

    public function report(Deployment $deployment): void
    {
        $site = $deployment->site;
        $installation = $site->installation;
        $sha = $deployment->commit_sha;

        if ($installation === null || $site->repository === null || $sha === null || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
            return;
        }

        [$state, $description] = self::state($deployment);
        $logUrl = $deployment->task_id !== null ? Setting::panelUrl().'/activity/'.$deployment->task_id : Setting::panelUrl().'/sites/'.$site->id;

        if ($installation->can('statuses', 'write')) {
            $this->attempt(fn () => $this->github->createCommitStatus(
                $site->repository, $sha, $installation, $state, self::context($deployment), $description, $logUrl,
            ));
        }

        // A deployment record is only made once the commit is really going out.
        if ($installation->can('deployments', 'write') && $deployment->status !== DeploymentStatus::Waiting
            && ! ($deployment->status === DeploymentStatus::Skipped && $deployment->github_deployment_id === null)) {
            $this->attempt(function () use ($deployment, $site, $installation, $sha, $description, $logUrl) {
                if ($deployment->github_deployment_id === null) {
                    $id = $this->github->createDeployment($site->repository, $sha, $installation, $site->domain, $description);
                    $deployment->forceFill(['github_deployment_id' => $id])->saveQuietly();
                }

                $this->github->createDeploymentStatus(
                    $site->repository, (int) $deployment->github_deployment_id, $installation,
                    self::deploymentState($deployment), $description, $logUrl,
                    $deployment->status === DeploymentStatus::Succeeded ? $site->url() : null,
                );
            });
        }
    }

    /**
     * The commit status's name. One per site, so two sites built from one repository do not overwrite each other.
     */
    public static function context(Deployment $deployment): string
    {
        return 'deploy: '.$deployment->site->domain;
    }

    /**
     * @return array{0: 'pending'|'success'|'failure'|'error', 1: string}
     */
    private static function state(Deployment $deployment): array
    {
        $rollback = $deployment->trigger === Deployment::TRIGGER_ROLLBACK;

        return match ($deployment->status) {
            DeploymentStatus::Waiting => ['pending', 'Waiting for the checks to pass before deploying'],
            DeploymentStatus::Queued, DeploymentStatus::Running => ['pending', $rollback ? 'Rolling back to this commit' : 'Deploying'],
            DeploymentStatus::Succeeded => ['success', $rollback ? 'Rolled back to this commit' : 'Deployed'],
            DeploymentStatus::Failed => ['failure', $rollback ? 'The rollback failed' : 'The deploy failed; the live site was not changed'],
            DeploymentStatus::Skipped => ['error', 'Not deployed: '.($deployment->note ?? 'skipped')],
        };
    }

    private static function deploymentState(Deployment $deployment): string
    {
        return match ($deployment->status) {
            DeploymentStatus::Waiting, DeploymentStatus::Queued => 'queued',
            DeploymentStatus::Running => 'in_progress',
            DeploymentStatus::Succeeded => 'success',
            DeploymentStatus::Failed => 'failure',
            DeploymentStatus::Skipped => 'error',
        };
    }

    private function attempt(callable $call): void
    {
        try {
            $call();
        } catch (GitHubException $e) {
            Log::info('Could not show a deploy on GitHub.', ['message' => $e->getMessage()]);
        }
    }
}
