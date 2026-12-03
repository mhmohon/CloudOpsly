<?php

namespace App\Http\Controllers;

use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Models\Alert;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Site;
use App\Models\Task;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(): Response
    {
        $servers = Server::query()->withCount('sites')->orderBy('name')->get();

        // Deploys a day over the last two weeks, oldest first, for the dashboard's trend.
        $since = now()->startOfDay()->subDays(13);
        $byDay = Deployment::query()->where('created_at', '>=', $since)->get(['created_at', 'status'])->toBase()
            ->groupBy(fn (Deployment $d) => $d->created_at->toDateString());
        $days = collect(range(0, 13))->map(fn (int $i) => $since->copy()->addDays($i)->toDateString());
        $recent = $byDay->only($days->slice(7)->all())->flatten(1);

        return Inertia::render('dashboard', [
            'counts' => [
                'servers' => $servers->count(),
                'servers_active' => $servers->where('status', ServerStatus::Active)->count(),
                'sites' => Site::count(),
                'sites_active' => Site::where('status', SiteStatus::Active)->count(),
                'databases' => Database::count(),
            ],
            'servers' => $servers->map(fn (Server $server) => [
                'id' => $server->id,
                'name' => $server->name,
                'ip_address' => $server->ip_address,
                'status' => $server->status->value,
                'sites_count' => $server->sites_count,
                'stats' => $server->stats,
            ]),
            'deployments' => Deployment::query()->with('site:id,domain', 'task', 'user:id,name')->latest('id')->limit(8)->get()
                ->map(fn (Deployment $d) => [...SiteController::deployment($d), 'site' => $d->site?->only('id', 'domain')]),
            // A failure that a later run of the same task fixed is not worth flagging.
            'failedTasks' => Task::query()->with('server:id,name,ip_address')->where('status', 'failed')
                ->where('created_at', '>=', now()->subDay())
                ->whereNotExists(fn ($query) => $query->from('tasks as later')
                    ->whereColumn('later.server_id', 'tasks.server_id')
                    ->whereColumn('later.name', 'tasks.name')
                    ->whereColumn('later.id', '>', 'tasks.id')
                    ->where('later.status', 'succeeded'))
                ->latest('id')->limit(5)->get()
                ->map(fn (Task $task) => TaskController::summary($task)),
            'trend' => [
                'deploys' => $days->map(fn (string $day) => $byDay->get($day)?->count() ?? 0)->values(),
                'week' => $recent->count(),
                'previousWeek' => $byDay->only($days->take(7)->all())->flatten(1)->count(),
                'weekFailed' => $recent->where('status', DeploymentStatus::Failed)->count(),
            ],
            'alerts' => Alert::query()->open()->latest('opened_at')->limit(4)
                ->get(['id', 'severity', 'title', 'message', 'opened_at', 'server_id', 'site_id']),
            'setup' => [
                'github' => GithubApp::current() !== null,
                'publicUrl' => Setting::publicUrl() !== null,
            ],
        ]);
    }
}
