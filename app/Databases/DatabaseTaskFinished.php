<?php

namespace App\Databases;

use App\Enums\TaskStatus;
use App\Models\Database;
use App\Models\Task;
use App\Tasks\TaskCallback;

final class DatabaseTaskFinished implements TaskCallback
{
    public function handle(Task $task): void
    {
        $database = Database::query()->whereKey((int) ($task->meta['database_id'] ?? 0))->first();

        if ($database === null) {
            return;
        }

        $succeeded = $task->status === TaskStatus::Succeeded;

        match ($task->meta['kind'] ?? null) {
            'database-create' => $database->update(['status' => $succeeded ? Database::STATUS_ACTIVE : Database::STATUS_FAILED]),
            'database-password' => $succeeded ? $database->update(['password' => decrypt($task->meta['password'])]) : null,
            'database-delete' => $succeeded ? $database->delete() : $database->update(['status' => Database::STATUS_ACTIVE]),
            default => null,
        };
    }
}
