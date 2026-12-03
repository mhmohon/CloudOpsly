<?php

namespace App\Servers;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;

/**
 * Installs the workspace's SSH keys from Settings for a server's login user and every site user.
 */
final class SshKeySync
{
    /**
     * The users that get the keys: the login user, then each site user.
     *
     * @return list<string>
     */
    public static function users(Server $server): array
    {
        return array_values(array_unique([
            $server->ssh_user,
            ...$server->sites()->orderBy('id')->pluck('system_user')->all(),
        ]));
    }

    public static function script(Server $server): Script
    {
        return Script::render('scripts.ssh-keys', [
            'sshKeys' => SshKey::lines((int) $server->workspace_id),
            'users' => self::users($server),
        ]);
    }

    public static function queue(Server $server, ?User $user = null): Task
    {
        return Task::queue(
            server: $server,
            name: 'Update SSH keys',
            script: self::script($server),
            meta: ['kind' => 'ssh-keys'],
            timeout: 120,
            user: $user,
        );
    }

    /**
     * Queue an update on every ready server in the person's workspace.
     *
     * @return int the number of servers
     */
    public static function queueAll(?User $user = null): int
    {
        $servers = Server::query()->where('status', ServerStatus::Active)
            ->when($user !== null, fn ($query) => $query->inWorkspace((int) $user->workspace_id))
            ->get();

        foreach ($servers as $server) {
            self::queue($server, $user);
        }

        return $servers->count();
    }
}
