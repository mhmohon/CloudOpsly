<?php

namespace App\Databases;

use App\Enums\TaskStatus;
use App\Models\RedisUser;
use App\Models\Task;
use App\Tasks\TaskCallback;

final class RedisTaskFinished implements TaskCallback
{
    public function handle(Task $task): void
    {
        $redis = RedisUser::query()->whereKey((int) ($task->meta['redis_user_id'] ?? 0))->first();

        if ($redis === null) {
            return;
        }

        $succeeded = $task->status === TaskStatus::Succeeded;

        match ($task->meta['kind'] ?? null) {
            'redis-create' => $redis->update(['status' => $succeeded ? RedisUser::STATUS_ACTIVE : RedisUser::STATUS_FAILED]),
            'redis-password' => $succeeded ? $redis->update(['password' => decrypt($task->meta['password'])]) : null,
            // A failed removal may have left the site half-switched, so it is shown as failed to retry.
            'redis-remove' => $succeeded ? $redis->delete() : $redis->update(['status' => RedisUser::STATUS_FAILED]),
            default => null,
        };
    }
}
