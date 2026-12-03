<?php

namespace App\Monitoring;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Alert;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Servers\ServerStats;
use App\Ssh\SshException;

/**
 * Reads a server's details, keeps a reading for the charts, and raises or resolves
 * its alerts: unreachable, disk, memory, CPU and stopped services.
 */
class ServerMonitor
{
    /** Failed connections in a row before the server counts as down, so one dropped packet is not an alert. */
    public const FAILURES_BEFORE_ALERT = 2;

    /** Readings in a row above the limit before memory or CPU alerts, so a short peak is not one. */
    public const SUSTAINED_READINGS = 3;

    public function __construct(private ServerStats $stats, private Alerts $alerts) {}

    public function check(Server $server): void
    {
        if ($server->status !== ServerStatus::Active || $this->restarting($server)) {
            return;
        }

        $key = "server:{$server->id}:";

        try {
            $stats = $this->stats->refresh($server);
        } catch (SshException $e) {
            $server->increment('monitor_failures');

            if ($server->monitor_failures >= self::FAILURES_BEFORE_ALERT) {
                $this->alerts->raise($key.'unreachable', 'unreachable', Alert::CRITICAL,
                    "{$server->name} can't be reached",
                    'The panel could not connect over SSH '.$server->monitor_failures.' times in a row. The last error: '.$e->getMessage(),
                    server: $server);
            }

            return;
        }

        $server->forceFill(['monitor_failures' => 0, 'last_seen_at' => now()])->save();
        $this->alerts->resolve($key.'unreachable');

        $metric = self::record($server, $stats);
        $settings = MonitorSettings::all($server->workspace_id);

        $this->checkDisk($server, $stats, $settings['disk']);
        $this->checkSustained($server, 'memory', $metric->memory, $settings['memory'], 'Memory is almost full',
            fn (float $value) => "{$value}% of the memory has been in use for the last ".self::SUSTAINED_READINGS.' checks. Processes may be killed when it runs out.');
        $this->checkSustained($server, 'cpu', $metric->cpu, $settings['cpu'], 'The CPU is busy',
            fn (float $value) => "The CPU has been {$value}% busy for the last ".self::SUSTAINED_READINGS.' checks. Sites may answer slowly.');

        // Services restart for a moment during deploys and updates; a check then would raise a false alert.
        if (! $server->tasks()->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])->exists()) {
            $this->checkServices($server, $stats);
        }
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    public static function record(Server $server, array $stats): ServerMetric
    {
        $memoryTotal = (int) ($stats['memory_total_mb'] ?? 0);

        return ServerMetric::create([
            'server_id' => $server->id,
            'cpu' => isset($stats['cpu']['busy']) ? (float) $stats['cpu']['busy'] : null,
            'memory' => $memoryTotal > 0 ? round(100 * (int) $stats['memory_used_mb'] / $memoryTotal, 1) : 0,
            'disk' => self::fullestDisk($stats)['percent'] ?? 0,
            'load' => (float) ($stats['load'][0] ?? 0),
        ]);
    }

    /**
     * @param  array<string, mixed>  $stats
     * @return array{mount: string, percent: float}|null
     */
    public static function fullestDisk(array $stats): ?array
    {
        $disks = array_map(fn (array $d) => [
            'mount' => (string) $d['mount'],
            'percent' => $d['total_bytes'] > 0 ? round(100 * $d['used_bytes'] / $d['total_bytes'], 1) : 0.0,
        ], $stats['disks'] ?? []);

        if ($disks === [] && ($stats['disk_total_gb'] ?? 0) > 0) {
            $disks[] = ['mount' => '/', 'percent' => round(100 * $stats['disk_used_gb'] / $stats['disk_total_gb'], 1)];
        }

        usort($disks, fn (array $a, array $b) => $b['percent'] <=> $a['percent']);

        return $disks[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function checkDisk(Server $server, array $stats, int $limit): void
    {
        $disk = self::fullestDisk($stats);
        $key = "server:{$server->id}:disk";

        if ($disk === null || $disk['percent'] < $limit) {
            $this->alerts->resolve($key);

            return;
        }

        $this->alerts->raise($key, 'disk', $disk['percent'] >= 98 ? Alert::CRITICAL : Alert::WARNING,
            'The disk is almost full',
            "{$disk['mount']} is {$disk['percent']}% full. Databases and deploys fail once it is full. Storage on the server page shows what takes the space.",
            server: $server);
    }

    /**
     * @param  callable(float): string  $message
     */
    private function checkSustained(Server $server, string $column, ?float $value, int $limit, string $title, callable $message): void
    {
        $key = "server:{$server->id}:{$column}";

        if ($value === null || $value < $limit) {
            $this->alerts->resolve($key);

            return;
        }

        $readings = ServerMetric::query()->where('server_id', $server->id)
            ->latest('id')->limit(self::SUSTAINED_READINGS)->pluck($column);

        if ($readings->count() === self::SUSTAINED_READINGS && $readings->every(fn ($reading) => $reading !== null && $reading >= $limit)) {
            $this->alerts->raise($key, $column, Alert::WARNING, $title, $message($value), server: $server);
        }
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function checkServices(Server $server, array $stats): void
    {
        $state = [];
        foreach ((array) ($stats['services'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['name'], $entry['active'])) {
                $state[(string) $entry['name']] = $entry;
            }
        }
        $stopped = [];

        foreach ($server->restartableServices() as $service) {
            $found = $state[$service] ?? null;

            if ($found !== null && $found['active'] !== 'active') {
                $key = "server:{$server->id}:service:{$service}";
                $stopped[] = $key;
                $this->alerts->raise($key, 'service', Alert::CRITICAL, "{$service} is not running",
                    "{$service} is {$found['active']} on {$server->name}. Restart it from the server page; its log is in the restart task's output if it fails again.",
                    server: $server);
            }
        }

        $this->alerts->resolvePrefix("server:{$server->id}:service:", $stopped);
    }

    /** A restart asked for in the last ten minutes: the server is expected to be down. */
    private function restarting(Server $server): bool
    {
        $restart = $server->recentRestart();

        return $restart !== null && $restart->created_at?->gt(now()->subMinutes(10));
    }
}
