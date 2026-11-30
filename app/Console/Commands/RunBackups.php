<?php

namespace App\Console\Commands;

use App\Backups\BackupRunner;
use App\Enums\ServerStatus;
use App\Models\Alert;
use App\Models\BackupPlan;
use App\Monitoring\Alerts;
use Illuminate\Console\Command;
use Throwable;

/**
 * Runs every minute from the scheduler and starts the backups that are due.
 */
class RunBackups extends Command
{
    protected $signature = 'panel:backups';

    protected $description = 'Start the backup plans that are due';

    public function handle(BackupRunner $runner, Alerts $alerts): int
    {
        $due = BackupPlan::query()->with('server', 'storage')
            ->where('enabled', true)
            ->where('next_run_at', '<=', now())
            ->get();

        foreach ($due as $plan) {
            // Planned first, so a run that cannot start is not tried again every minute.
            $plan->scheduleNext()->save();

            if ($plan->server->status !== ServerStatus::Active) {
                continue;
            }

            try {
                $runner->run($plan);
                $this->components->info("Started {$plan->name}.");
            } catch (Throwable $e) {
                report($e);
                $alerts->raise("backup:{$plan->id}:failed", 'backup', Alert::CRITICAL,
                    "The backup \"{$plan->name}\" could not start", $e->getMessage(), server: $plan->server);
            }
        }

        return self::SUCCESS;
    }
}
