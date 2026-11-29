<?php

namespace App\Sites;

use App\Models\Site;
use App\Models\Task;
use App\Tasks\TaskCallback;

final class SslFinished implements TaskCallback
{
    public function handle(Task $task): void
    {
        $site = Site::query()->whereKey((int) ($task->meta['site_id'] ?? 0))->first();

        if ($site === null) {
            return;
        }

        $attributes = self::attributes($task->facts());

        $site->update($attributes !== [] ? $attributes : [
            'ssl_status' => 'failed',
            'ssl_error' => $task->error,
        ]);
    }

    /**
     * @param  array<string, string>  $facts
     * @return array<string, string|null>
     */
    public static function attributes(array $facts): array
    {
        return match ($facts['ssl'] ?? null) {
            'issued' => ['ssl_status' => 'issued', 'ssl_error' => null],
            'failed' => ['ssl_status' => 'failed', 'ssl_error' => 'Let\'s Encrypt could not verify the domain. Check that its DNS points to this server.'],
            default => [],
        };
    }
}
