<?php

namespace App\Servers;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Tasks\TaskCallback;

/**
 * Records the outcome of a wipe. After a failure part of the server may already be
 * gone, so the server stays reachable as before and the wipe can be run again.
 */
final class ServerWiped implements TaskCallback
{
    public function handle(Task $task): void
    {
        $server = Server::query()->whereKey($task->server_id)->first();

        if ($server === null) {
            return;
        }

        if ($task->status !== TaskStatus::Succeeded) {
            $server->forceFill(['status' => ServerStatus::Active])->save();

            return;
        }

        // Wipes queued before the parts could be chosen removed everything.
        $parts = ServerWiper::normalise((array) ($task->meta['parts'] ?? ServerWiper::PARTS));

        if (in_array(ServerWiper::DATABASES, $parts, true)) {
            $server->databases()->delete();
        }

        if (in_array(ServerWiper::SITES, $parts, true)) {
            // Databases that stay on the server are kept, no longer tied to a site.
            $server->databases()->update(['site_id' => null]);
            $server->sites()->each(fn (Site $site) => $site->delete());
        }

        if (! in_array(ServerWiper::SOFTWARE, $parts, true)) {
            $server->forceFill(['status' => ServerStatus::Active])->save();

            return;
        }

        $server->forceFill([
            'status' => ServerStatus::Wiped,
            'software' => [],
            'stats' => null,
            'stats_updated_at' => null,
        ])->save();
    }
}
