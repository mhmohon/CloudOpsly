<?php

namespace App\Http\Middleware;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Alert;
use App\Models\Database;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Support\AppVersion;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
                // Owners and admins see the buttons for adding, removing and wiping servers,
                // deleting sites and databases, and the panel's settings and team.
                'isAdmin' => (bool) $request->user()?->isAdmin(),
                // Admins of the panel owner's workspace also see the queue and panel-wide settings.
                'isPanelAdmin' => (bool) $request->user()?->isPanelAdmin(),
            ],
            // The commit the panel runs, shown at the foot of the sidebar.
            'appVersion' => fn () => $request->user() !== null ? app(AppVersion::class)->toArray() : null,
            // The sidebar shows how many alerts are open.
            'openAlerts' => fn () => $request->user() !== null ? Alert::query()->open()->count() : 0,
            // The top bar's live chip: how many servers answer, and what is running now.
            'pulse' => fn () => $request->user() !== null ? [
                'servers' => Server::query()->count(),
                'online' => Server::query()->where('status', ServerStatus::Active)->count(),
                'running' => Task::query()->where('status', TaskStatus::Running)->count(),
            ] : null,
            // What the search palette can jump to. Loaded only when the palette opens.
            'palette' => Inertia::optional(fn () => $request->user() !== null ? [
                'servers' => Server::query()->orderBy('name')->get(['id', 'name', 'ip_address']),
                'sites' => Site::query()->orderBy('domain')->get(['id', 'domain']),
                'databases' => Database::query()->orderBy('name')->get(['id', 'name']),
            ] : null),
            'canRegister' => fn () => $request->user() === null && EnsureRegistrationIsOpen::isOpen(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
