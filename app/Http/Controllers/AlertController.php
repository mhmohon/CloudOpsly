<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Monitoring\MonitorSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the monitor found: open and recent alerts, and a server's readings over time.
 */
class AlertController extends Controller
{
    /** Readings per chart range, and how many minutes each point covers. */
    public const RANGES = [
        '1h' => ['hours' => 1, 'bucket' => 0],
        '24h' => ['hours' => 24, 'bucket' => 0],
        '7d' => ['hours' => 24 * 7, 'bucket' => 30],
        '30d' => ['hours' => 24 * 30, 'bucket' => 120],
    ];

    public function index(): Response
    {
        $with = ['server:id,name', 'site:id,domain'];

        return Inertia::render('alerts/index', [
            'open' => Alert::query()->open()->with($with)
                ->orderByRaw("case severity when 'critical' then 0 else 1 end")->latest('opened_at')->get()
                ->map(fn (Alert $alert) => $alert->toSummary()),
            'resolved' => Alert::query()->whereNotNull('resolved_at')->with($with)
                ->latest('resolved_at')->limit(50)->get()
                ->map(fn (Alert $alert) => $alert->toSummary()),
            'monitoring' => MonitorSettings::get('enabled'),
        ]);
    }

    public function metrics(Request $request, Server $server): JsonResponse
    {
        $range = $request->validate(['range' => ['nullable', 'in:'.implode(',', array_keys(self::RANGES))]])['range'] ?? '24h';
        ['hours' => $hours, 'bucket' => $bucket] = self::RANGES[$range];

        $readings = ServerMetric::query()->where('server_id', $server->id)
            ->where('created_at', '>=', now()->subHours($hours))
            ->orderBy('created_at')
            ->get(['cpu', 'memory', 'disk', 'load', 'created_at']);

        return response()->json([
            'range' => $range,
            'from' => now()->subHours($hours)->toIso8601String(),
            'to' => now()->toIso8601String(),
            'points' => self::points($readings->all(), $bucket),
            'thresholds' => array_intersect_key(MonitorSettings::all(), array_flip(['cpu', 'memory', 'disk'])),
        ]);
    }

    /**
     * Averages readings into buckets of $minutes, so a month of readings stays a few hundred points.
     *
     * @param  array<int, ServerMetric>  $readings
     * @return list<array{t: string, cpu: float|null, memory: float, disk: float, load: float}>
     */
    public static function points(array $readings, int $minutes): array
    {
        if ($minutes === 0) {
            return array_values(array_map(fn (ServerMetric $m) => [
                't' => $m->created_at->toIso8601String(),
                'cpu' => $m->cpu,
                'memory' => $m->memory,
                'disk' => $m->disk,
                'load' => $m->load,
            ], $readings));
        }

        $buckets = [];
        foreach ($readings as $reading) {
            $start = intdiv($reading->created_at->getTimestamp(), $minutes * 60) * $minutes * 60;
            $buckets[$start][] = $reading;
        }

        $average = function (array $group, string $column): ?float {
            $values = array_filter(array_map(fn (ServerMetric $m) => $m->{$column}, $group), fn ($v) => $v !== null);

            return $values === [] ? null : round(array_sum($values) / count($values), 2);
        };

        $points = [];
        foreach ($buckets as $start => $group) {
            $points[] = [
                't' => now()->setTimestamp($start)->toIso8601String(),
                'cpu' => $average($group, 'cpu'),
                'memory' => (float) $average($group, 'memory'),
                // The fullest the disk got, since a disk filling up is what matters.
                'disk' => (float) max(array_map(fn (ServerMetric $m) => $m->disk, $group)),
                'load' => (float) $average($group, 'load'),
            ];
        }

        return $points;
    }
}
