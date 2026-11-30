<?php

namespace App\Sites;

use App\Enums\DeploymentStatus;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\Models\Deployment;
use Illuminate\Support\Facades\Cache;

/**
 * Holds a pushed commit back until its GitHub checks pass, for sites set to wait for CI.
 *
 * Looks at both kinds of CI result GitHub has: check runs (GitHub Actions and most CI
 * apps) and commit statuses (older CI services). The panel's own "deploy: …" statuses
 * are left out. Called every minute by the scheduler, and sooner when GitHub reports
 * that a check suite finished.
 */
class ChecksGate
{
    /** A commit with no checks at all after this long is treated as having no CI. */
    public const NO_CHECKS_GRACE_SECONDS = 120;

    /** Checks still running after this long are given up on. */
    public const TIMEOUT_MINUTES = 60;

    private const FAILED_CONCLUSIONS = ['failure', 'cancelled', 'timed_out', 'action_required', 'startup_failure', 'stale'];

    public function __construct(private GitHubClient $github, private Deployer $deployer) {}

    public function evaluate(Deployment $deployment): void
    {
        Cache::lock('checks-gate:'.$deployment->id, 120)->get(function () use ($deployment) {
            $deployment->refresh();

            if ($deployment->status === DeploymentStatus::Waiting) {
                $this->decide($deployment);
            }
        });
    }

    private function decide(Deployment $deployment): void
    {
        $site = $deployment->site;
        $site->loadMissing('installation');
        $waited = (int) $deployment->created_at?->diffInSeconds(now(), true);
        $timedOut = $waited > self::TIMEOUT_MINUTES * 60;

        try {
            $runs = $this->github->checkRuns((string) $site->repository, (string) $deployment->commit_sha, $site->installation);
            $statuses = array_values(array_filter(
                $this->github->commitStatuses((string) $site->repository, (string) $deployment->commit_sha, $site->installation),
                fn (array $status) => ! str_starts_with($status['context'], 'deploy: '),
            ));
        } catch (GitHubException $e) {
            if ($timedOut) {
                $this->deployer->skip($deployment, 'The checks could not be read from GitHub: '.$e->getMessage());
            }

            return;
        }

        $failed = [
            ...array_column(array_filter($runs, fn (array $run) => $run['status'] === 'completed'
                && in_array($run['conclusion'], self::FAILED_CONCLUSIONS, true)), 'name'),
            ...array_column(array_filter($statuses, fn (array $status) => in_array($status['state'], ['failure', 'error'], true)), 'context'),
        ];

        if ($failed !== []) {
            $this->deployer->skip($deployment, 'Checks failed: '.implode(', ', array_unique($failed)).'.');

            return;
        }

        $pending = array_filter($runs, fn (array $run) => $run['status'] !== 'completed') !== []
            || array_filter($statuses, fn (array $status) => $status['state'] === 'pending') !== [];

        if ($pending) {
            if ($timedOut) {
                $this->deployer->skip($deployment, 'The checks did not finish within '.self::TIMEOUT_MINUTES.' minutes.');
            }

            return;
        }

        // CI takes a moment to register its checks after a push.
        if ($runs === [] && $statuses === [] && $waited < self::NO_CHECKS_GRACE_SECONDS) {
            return;
        }

        $this->deployer->release($deployment);
    }
}
