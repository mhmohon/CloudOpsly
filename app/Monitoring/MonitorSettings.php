<?php

namespace App\Monitoring;

use App\Models\Setting;
use App\Models\Workspace;

/**
 * What the monitor checks and who it tells, for each workspace. Kept as one JSON setting.
 * Without a workspace: the current person's, or outside a request the primary one.
 *
 * @phpstan-type Values array{enabled: bool, disk: int, memory: int, cpu: int, ssl_days: int, notify: bool}
 */
final class MonitorSettings
{
    public const KEY = 'monitoring';

    /** @var Values */
    public const DEFAULTS = [
        'enabled' => true,
        // Percentages of the disk, memory and CPU in use that raise an alert.
        'disk' => 90,
        'memory' => 90,
        'cpu' => 90,
        // An alert once a certificate has fewer days than this left.
        'ssl_days' => 14,
        // Send alerts to the channels under Settings → Notifications.
        'notify' => true,
    ];

    /**
     * @return Values
     */
    public static function all(?int $workspaceId = null): array
    {
        $saved = json_decode((string) Setting::get(Setting::workspaceKey(self::KEY, $workspaceId)), true);

        /** @var Values */
        return [...self::DEFAULTS, ...(is_array($saved) ? array_intersect_key($saved, self::DEFAULTS) : [])];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function save(array $values, ?int $workspaceId = null): void
    {
        Setting::put(Setting::workspaceKey(self::KEY, $workspaceId), (string) json_encode([...self::all($workspaceId), ...array_intersect_key($values, self::DEFAULTS)]));
    }

    /**
     * The workspaces with monitoring turned on.
     *
     * @return list<int>
     */
    public static function watchedWorkspaces(): array
    {
        return array_values(Workspace::query()->orderBy('id')->get()
            ->filter(fn (Workspace $workspace) => (bool) self::get('enabled', $workspace->id))
            ->map(fn (Workspace $workspace) => $workspace->id)
            ->all());
    }

    public static function get(string $key, ?int $workspaceId = null): mixed
    {
        return self::all($workspaceId)[$key];
    }
}
