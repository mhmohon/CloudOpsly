<?php

namespace App\Sites;

use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Models\Database;
use App\Models\Site;
use App\Models\Task;
use App\Tasks\TaskCallback;

final class SiteDeleted implements TaskCallback
{
    public function handle(Task $task): void
    {
        $site = Site::query()->whereKey((int) ($task->meta['site_id'] ?? 0))->first();

        if ($site === null) {
            return;
        }

        if ($task->status !== TaskStatus::Succeeded) {
            $site->update(['status' => SiteStatus::Active]);

            return;
        }

        if (($task->meta['database_id'] ?? null) !== null) {
            Database::query()->whereKey($task->meta['database_id'])->delete();
        }

        // A database that was kept stays in the panel, unlinked.
        $site->delete();
    }
}
