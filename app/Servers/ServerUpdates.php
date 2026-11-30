<?php

namespace App\Servers;

use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Ssh\SshConnector;
use App\Ssh\SshException;

/**
 * Operating system updates: what is waiting, installing it, and how the server
 * installs security updates by itself.
 */
class ServerUpdates
{
    public const MODES = ['security', 'all'];

    public const DEFAULT_REBOOT_TIME = '04:00';

    public function __construct(private SshConnector $ssh) {}

    /**
     * The packages with a newer version waiting, from apt's last download of the
     * package lists. Reading them takes a moment; downloading fresh lists is left
     * to the install task, which takes much longer.
     *
     * @return list<array{name: string, from: string, to: string, security: bool}>
     *
     * @throws SshException
     */
    public function packages(Server $server): array
    {
        $script = 'LC_ALL=C apt list --upgradable 2>/dev/null';
        $session = $this->ssh->connect($server);

        try {
            [, $output] = Remote::capture($session, $script, 30);
        } finally {
            $session->disconnect();
        }

        return self::parsePackages($output);
    }

    /**
     * Lines look like: `openssl/noble-updates,noble-security 3.0.13-0ubuntu3.5 amd64 [upgradable from: 3.0.13-0ubuntu3.4]`.
     *
     * @return list<array{name: string, from: string, to: string, security: bool}>
     */
    public static function parsePackages(string $output): array
    {
        $packages = [];

        foreach (explode("\n", $output) as $line) {
            if (! preg_match('#^([^/\s]+)/(\S+)\s+(\S+)\s+\S+\s+\[upgradable from:\s*([^\]]+)\]#', trim($line), $match)) {
                continue;
            }

            $packages[] = [
                'name' => $match[1],
                'from' => trim($match[4]),
                'to' => $match[3],
                'security' => str_contains($match[2], '-security'),
            ];
        }

        usort($packages, fn (array $a, array $b) => [$b['security'], $a['name']] <=> [$a['security'], $b['name']]);

        return $packages;
    }

    /**
     * The newest install task, while it runs or waits.
     */
    public function running(Server $server): ?Task
    {
        return $server->tasks()
            ->whereIn('meta->kind', ['updates', 'automatic-updates'])
            ->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])
            ->latest('id')
            ->first();
    }

    public function install(Server $server, string $mode, ?User $user = null): Task
    {
        return Task::queue(
            server: $server,
            name: $mode === 'security' ? 'Install security updates' : 'Install all updates',
            script: Script::render('scripts.updates.install', ['mode' => $mode]),
            onFinish: UpdatesFinished::class,
            meta: ['kind' => 'updates', 'mode' => $mode],
            timeout: 3600,
            user: $user,
        );
    }

    /**
     * @param  array{enabled: bool, reboot: bool, reboot_time: string}  $settings
     */
    public function configureAutomatic(Server $server, array $settings, ?User $user = null): Task
    {
        return Task::queue(
            server: $server,
            name: $settings['enabled'] ? 'Turn on automatic security updates' : 'Turn off automatic updates',
            script: Script::render('scripts.updates.automatic', [
                'enabled' => $settings['enabled'],
                'reboot' => $settings['enabled'] && $settings['reboot'],
                'rebootTime' => $settings['reboot_time'],
            ]),
            onFinish: UpdatesFinished::class,
            meta: ['kind' => 'automatic-updates', 'settings' => $settings],
            timeout: 300,
            user: $user,
        );
    }

    /**
     * The settings to show: the last ones saved from the panel, or what a server
     * the panel set up does by default (security updates daily, no restarts).
     *
     * @return array{enabled: bool, reboot: bool, reboot_time: string, saved: bool}
     */
    public static function settings(Server $server): array
    {
        $saved = $server->update_settings;

        return [
            'enabled' => (bool) ($saved['enabled'] ?? true),
            'reboot' => (bool) ($saved['reboot'] ?? false),
            'reboot_time' => (string) ($saved['reboot_time'] ?? self::DEFAULT_REBOOT_TIME),
            'saved' => $saved !== null,
        ];
    }
}
