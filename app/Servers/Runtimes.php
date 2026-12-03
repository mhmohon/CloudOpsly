<?php

namespace App\Servers;

use App\Enums\SiteType;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The PHP and Node.js versions a server can run side by side: installing and
 * removing them, and choosing the one the command line uses by default.
 */
class Runtimes
{
    public const RUNTIMES = ['php', 'node'];

    public const ACTIONS = ['install', 'remove', 'default'];

    /**
     * The PHP versions offered, with the day each stops getting security fixes.
     * Packages come from Ondřej Surý's repository, which still builds the old ones.
     */
    public const PHP_VERSIONS = [
        '5.6' => '2018-12-31',
        '7.0' => '2019-01-10',
        '7.1' => '2019-12-01',
        '7.2' => '2020-11-30',
        '7.3' => '2021-12-06',
        '7.4' => '2022-11-28',
        '8.0' => '2023-11-26',
        '8.1' => '2025-12-31',
        '8.2' => '2026-12-31',
        '8.3' => '2027-12-31',
        '8.4' => '2028-12-31',
        '8.5' => '2029-12-31',
        '8.6' => '2030-12-31',
    ];

    /**
     * The Node.js release lines offered (the even, long-term ones), with the day each stops
     * getting fixes. They come from nodejs.org, each in its own folder under NODE_ROOT.
     */
    public const NODE_VERSIONS = [
        '18' => '2025-04-30',
        '20' => '2026-04-30',
        '22' => '2027-04-30',
        '24' => '2028-04-30',
        '26' => '2029-04-30',
    ];

    public const NODE_ROOT = '/opt/panel/node';

    /**
     * Each version the server could run, newest first: whether and which release is
     * installed, whether it is the default, how many sites use it, and what is under way.
     *
     * @return array{php: list<array<string, mixed>>, node: list<array<string, mixed>>}
     */
    public function overview(Server $server): array
    {
        $pending = [];
        foreach ($this->pendingTasks($server) as $task) {
            $pending[$task->meta['runtime'].':'.$task->meta['version']] ??= $task->meta['action'];
        }

        $usage = $this->siteUsage($server);

        $rows = function (string $runtime, array $catalog, array $installed, ?string $default) use ($pending, $usage) {
            // Versions installed outside the catalog (by hand, say) are listed too.
            $versions = array_unique([...array_keys($catalog), ...array_keys($installed)]);
            usort($versions, fn ($a, $b) => version_compare((string) $b, (string) $a));

            return array_map(fn ($version) => [
                'version' => (string) $version,
                'installed' => $installed[$version] ?? null,
                'default' => (string) $version === $default,
                'end_of_life' => isset($catalog[$version]) && Carbon::parse($catalog[$version])->endOfDay()->isPast(),
                'supported_until' => $catalog[$version] ?? null,
                'sites' => $usage[$runtime][(string) $version] ?? 0,
                'pending' => $pending["{$runtime}:{$version}"] ?? null,
            ], $versions);
        };

        return [
            'php' => $rows('php', self::PHP_VERSIONS, $server->software['php'] ?? [], $server->defaultPhpVersion()),
            'node' => $rows('node', self::NODE_VERSIONS, $server->nodeReleases(), $server->defaultNodeVersion()),
        ];
    }

    /**
     * Why the change can't be made now, or null when it can.
     */
    public function refusal(Server $server, string $runtime, string $action, string $version): ?string
    {
        $label = self::label($runtime, $version);
        $installed = in_array($version, $runtime === 'php' ? $server->phpVersions() : $server->nodeVersions(), true);
        $default = $runtime === 'php' ? $server->defaultPhpVersion() : $server->defaultNodeVersion();

        if (($busy = $this->pendingTasks($server)->first()) !== null) {
            return "Wait until \"{$busy->name}\" has finished.";
        }

        return match ($action) {
            'install' => match (true) {
                $installed => "{$label} is already installed.",
                ! array_key_exists($version, $runtime === 'php' ? self::PHP_VERSIONS : self::NODE_VERSIONS) => "{$label} isn't offered.",
                default => null,
            },
            'remove' => match (true) {
                ! $installed => "{$label} isn't installed.",
                $version === $default => "{$label} is the default. Make another version the default first.",
                ($count = $this->siteUsage($server)[$runtime][$version] ?? 0) > 0 => "{$count} ".($count === 1 ? 'site uses' : 'sites use')." {$label}. Move ".($count === 1 ? 'it' : 'them').' to another version first.',
                default => null,
            },
            'default' => match (true) {
                ! $installed => "{$label} isn't installed.",
                $version === $default => "{$label} is already the default.",
                default => null,
            },
            default => throw new InvalidArgumentException("Unknown action [{$action}]."),
        };
    }

    public function queue(Server $server, string $runtime, string $action, string $version, ?User $user = null): Task
    {
        if (! in_array($runtime, self::RUNTIMES, true) || ! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException("Unknown runtime change [{$runtime} {$action}].");
        }

        $label = self::label($runtime, $version);

        return Task::queue(
            server: $server,
            name: match ($action) {
                'install' => "Install {$label}",
                'remove' => "Remove {$label}",
                'default' => "Make {$label} the default",
            },
            script: Script::render("scripts.runtimes.{$runtime}", [
                'action' => $action,
                'version' => $version,
                'nodeRoot' => Script::raw(self::NODE_ROOT),
            ]),
            onFinish: RuntimesFinished::class,
            meta: ['kind' => 'runtime', 'runtime' => $runtime, 'action' => $action, 'version' => $version],
            timeout: 1800,
            user: $user,
        );
    }

    /**
     * @return Collection<int, Task>
     */
    public function pendingTasks(Server $server)
    {
        return $server->tasks()
            ->where('meta->kind', 'runtime')
            ->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])
            ->oldest('id')
            ->get();
    }

    /**
     * How many sites use each version. A Node.js site without a version of its own runs
     * the default one.
     *
     * @return array{php: array<string, int>, node: array<string, int>}
     */
    public function siteUsage(Server $server): array
    {
        $usage = ['php' => [], 'node' => []];
        $defaultNode = $server->defaultNodeVersion();

        foreach ($server->sites()->get(['id', 'type', 'php_version', 'node_version']) as $site) {
            /** @var Site $site */
            if ($site->php_version !== null && $site->type->usesPhp()) {
                $usage['php'][$site->php_version] = ($usage['php'][$site->php_version] ?? 0) + 1;
            }
            if ($site->type === SiteType::Node && ($version = $site->node_version ?? $defaultNode) !== null) {
                $usage['node'][$version] = ($usage['node'][$version] ?? 0) + 1;
            }
        }

        return $usage;
    }

    public static function label(string $runtime, string $version): string
    {
        return ($runtime === 'php' ? 'PHP ' : 'Node.js ').$version;
    }
}
