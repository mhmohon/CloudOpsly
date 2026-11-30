<?php

namespace App\Servers;

use App\Enums\ServerStatus;
use App\Models\Database;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Sites\SiteNaming;
use App\Sites\SiteScripts;

/**
 * Removes what the panel set up on a server, as one task. See scripts/wipe.
 *
 * The parts to remove are chosen: the sites, the databases, or everything including
 * the software. Removing the software disconnects the panel, so it takes the sites
 * and databases with it. Without it, the server stays connected and ready for new sites.
 */
class ServerWiper
{
    public const SITES = 'sites';

    public const DATABASES = 'databases';

    public const SOFTWARE = 'software';

    public const PARTS = [self::SITES, self::DATABASES, self::SOFTWARE];

    /**
     * @param  list<string>  $parts
     */
    public function wipe(Server $server, array $parts, ?User $user = null): Task
    {
        $parts = self::normalise($parts);

        $task = Task::queue(
            server: $server,
            name: self::taskName($parts),
            script: self::script($server, $parts),
            onFinish: ServerWiped::class,
            meta: ['kind' => 'wipe', 'parts' => $parts],
            timeout: 1800,
            user: $user,
        );

        $server->forceFill(['status' => ServerStatus::Wiping])->save();

        return $task;
    }

    /**
     * The known parts in a fixed order. The software cannot go without the sites and
     * databases, since they run on it.
     *
     * @param  array<mixed>  $parts
     * @return list<string>
     */
    public static function normalise(array $parts): array
    {
        if (in_array(self::SOFTWARE, $parts, true)) {
            return self::PARTS;
        }

        return array_values(array_intersect(self::PARTS, $parts));
    }

    /**
     * @param  list<string>  $parts
     */
    public static function taskName(array $parts): string
    {
        return match (true) {
            in_array(self::SOFTWARE, $parts, true) => 'Wipe the server',
            $parts === [self::SITES, self::DATABASES] => 'Remove all sites and databases',
            $parts === [self::SITES] => 'Remove all sites',
            default => 'Remove all databases',
        };
    }

    /**
     * @param  list<string>  $parts
     */
    public static function script(Server $server, array $parts = self::PARTS): Script
    {
        $parts = self::normalise($parts);
        $software = in_array(self::SOFTWARE, $parts, true);
        $keyParts = preg_split('/\s+/', trim((string) $server->public_key)) ?: [];
        $removableUsers = self::siteUsers($server);

        return Script::render('scripts.wipe', [
            'removeSites' => in_array(self::SITES, $parts, true),
            'removeDatabases' => in_array(self::DATABASES, $parts, true),
            'removeSoftware' => $software,
            'sites' => $server->sites()->with('redisUser')->orderBy('id')->get()->map(fn (Site $site) => [
                'domains' => SiteScripts::pastDomains($site),
                'cert' => preg_match(SiteNaming::DOMAIN_PATTERN, $site->domain) === 1 ? $site->domain : null,
                // Null when the site runs as an account that must stay, such as the login user.
                'user' => in_array((string) $site->system_user, $removableUsers, true) ? (string) $site->system_user : null,
                'redis' => $site->redisUser !== null ? SiteScripts::redis($site->redisUser) : null,
            ])->all(),
            // Dropped one by one only while the database software stays; otherwise it is uninstalled with all its data.
            'databases' => $software ? [] : $server->databases()->orderBy('id')->get()
                ->map(fn (Database $database) => SiteScripts::database($database))->all(),
            'sshUser' => $server->ssh_user,
            // Matched by key material, as when the server is removed, so a changed comment still matches.
            'keyMaterial' => $keyParts[1] ?? trim((string) $server->public_key),
        ]);
    }

    /**
     * The Linux users of the server's sites. Never the login user or a system account:
     * the script removes each one with its home folder.
     *
     * @return list<string>
     */
    public static function siteUsers(Server $server): array
    {
        $reserved = ['root', 'ubuntu', 'daemon', 'nobody', 'www-data', 'postgres', 'mysql', 'redis', $server->ssh_user];

        return array_values(array_unique(array_filter(
            $server->sites()->pluck('system_user')->map(fn (mixed $user) => (string) $user)->all(),
            fn (string $user) => preg_match('/^[a-z][a-z0-9]{0,31}$/', $user) === 1 && ! in_array($user, $reserved, true),
        )));
    }
}
