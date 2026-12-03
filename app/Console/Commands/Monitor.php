<?php

namespace App\Console\Commands;

use App\Enums\ServerStatus;
use App\Jobs\CheckSites;
use App\Jobs\MonitorServer;
use App\Jobs\WatchPushes;
use App\Models\Alert;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Workspace;
use App\Monitoring\MonitorSettings;
use Illuminate\Console\Command;

/**
 * Runs every five minutes from the scheduler: queues a check of every server and
 * site, and removes readings and alerts too old to be useful.
 */
class Monitor extends Command
{
    protected $signature = 'panel:monitor';

    protected $description = 'Check servers and sites, record readings and raise alerts';

    /** Days of readings kept for the charts. */
    public const KEEP_METRICS_DAYS = 30;

    /** Days resolved alerts stay listed. */
    public const KEEP_ALERTS_DAYS = 90;

    public function handle(): int
    {
        ServerMetric::query()->where('created_at', '<', now()->subDays(self::KEEP_METRICS_DAYS))->delete();
        Alert::query()->whereNotNull('resolved_at')->where('resolved_at', '<', now()->subDays(self::KEEP_ALERTS_DAYS))->delete();

        $watched = MonitorSettings::watchedWorkspaces();

        if ($watched === [] && Workspace::query()->exists()) {
            $this->components->info('Monitoring is turned off in Settings.');

            return self::SUCCESS;
        }

        $servers = Server::query()->where('status', ServerStatus::Active)->whereIn('workspace_id', $watched)->get();

        foreach ($servers as $server) {
            MonitorServer::dispatch($server);
        }

        CheckSites::dispatch();
        WatchPushes::dispatch();

        $this->components->info("Queued checks for {$servers->count()} servers and their sites.");

        return self::SUCCESS;
    }
}
