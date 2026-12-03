<?php

namespace App\Monitoring;

use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\Models\Alert;
use App\Models\Site;
use Illuminate\Support\Facades\Cache;

/**
 * Notices a push that never turned into a deploy: GitHub's newest commit on a site's branch
 * has had no deployment for a while, which means the panel most likely never heard of it.
 */
class MissedPushes
{
    /** Time a new commit gets to show up as a deployment before it counts as missed. */
    public const GRACE_MINUTES = 10;

    public function __construct(private GitHubClient $github, private Alerts $alerts) {}

    public static function alertKey(Site $site): string
    {
        return "site:{$site->id}:missed-push";
    }

    public function checkAll(): void
    {
        $sites = Site::query()->with('installation')
            ->where('status', SiteStatus::Active)
            ->where('auto_deploy', true)
            ->whereNotNull('repository')
            ->whereNotNull('github_installation_id')
            ->get();

        foreach ($sites as $site) {
            $this->check($site);
        }
    }

    public function check(Site $site): void
    {
        if ($site->installation === null) {
            return;
        }

        try {
            $head = $this->github->latestCommit((string) $site->repository, (string) $site->branch, $site->installation);
        } catch (GitHubException) {
            // GitHub problems are the auto-deploy check's to report, not a missed push.
            return;
        }

        $seenKey = "site:{$site->id}:branch-head";

        // A deploy in progress may not have recorded its commit yet.
        $handled = $site->deployments()
            ->where(fn ($query) => $query->where('commit_sha', $head['sha'])
                ->orWhereIn('status', [DeploymentStatus::Waiting, DeploymentStatus::Queued, DeploymentStatus::Running]))
            ->exists();

        if ($handled) {
            Cache::forget($seenKey);
            $this->alerts->resolve(self::alertKey($site));

            return;
        }

        $seen = Cache::get($seenKey);

        if (! is_array($seen) || ($seen['sha'] ?? null) !== $head['sha']) {
            Cache::put($seenKey, ['sha' => $head['sha'], 'at' => now()->getTimestamp()], now()->addDay());

            return;
        }

        if (now()->getTimestamp() - (int) $seen['at'] < self::GRACE_MINUTES * 60) {
            return;
        }

        $commit = substr($head['sha'], 0, 7);
        $message = trim((string) strtok($head['message'], "\n"));

        $this->alerts->raise(self::alertKey($site), 'missed-push', Alert::WARNING,
            "A push to {$site->domain} was not deployed",
            "GitHub's newest commit on {$site->repository}@{$site->branch}, {$commit}".($message !== '' ? " \"{$message}\"" : '')
                .', has not been deployed for over '.self::GRACE_MINUTES.' minutes, so the panel most likely never received the push.'
                .' Run the auto-deploy check in the site\'s Settings tab to see why, and deploy it with the Deploy button.',
            site: $site);
    }
}
