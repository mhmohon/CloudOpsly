<?php

namespace App\Console\Commands;

use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Models\Site;
use App\Sites\SiteManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Rewrites the Nginx config of live sites from the current template,
 * for when the template itself changed and no site setting did.
 */
#[Signature('panel:update-nginx {domains?* : Only these sites (by domain). Every live site when left out.}')]
#[Description('Queue an Nginx config rewrite for live sites')]
class UpdateNginx extends Command
{
    public function handle(SiteManager $manager): int
    {
        $domains = (array) $this->argument('domains');

        $sites = Site::query()->with('server')
            ->where('status', SiteStatus::Active)
            ->whereHas('server', fn ($query) => $query->where('status', ServerStatus::Active))
            ->when($domains !== [], fn ($query) => $query->whereIn('domain', $domains))
            ->get();

        foreach ($sites as $site) {
            $manager->updateNginx($site);
            $this->components->task($site->domain);
        }

        $this->components->info("Queued an Nginx update for {$sites->count()} site(s).");

        return self::SUCCESS;
    }
}
