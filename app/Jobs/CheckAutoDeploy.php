<?php

namespace App\Jobs;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Sites\AutoDeployCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks that pushes to a newly connected site, or one that just had auto deploy turned on,
 * will reach the panel and deploy. A problem opens an alert.
 */
class CheckAutoDeploy implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $siteId) {}

    public function handle(AutoDeployCheck $check): void
    {
        $site = Site::query()->with('installation')->whereKey($this->siteId)->first();

        if ($site === null || $site->status !== SiteStatus::Active || $site->repository === null || $site->github_installation_id === null) {
            return;
        }

        $check->record($site);
    }
}
