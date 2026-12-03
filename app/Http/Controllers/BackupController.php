<?php

namespace App\Http\Controllers;

use App\Backups\BackupDeleter;
use App\Backups\BackupRunner;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupStorage;
use App\Models\Database;
use App\Models\Server;
use App\Models\Site;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Backup plans: what is backed up on a server, when, and where to.
 */
class BackupController extends Controller
{
    public function index(): Response
    {
        $plans = BackupPlan::query()->with('server:id,name', 'storage:id,name')->orderBy('name')->get();
        $latest = Backup::query()->whereIn('id', Backup::query()->selectRaw('max(id)')->groupBy('backup_plan_id'))->get()->keyBy('backup_plan_id');

        return Inertia::render('backups/index', [
            'plans' => $plans->map(fn (BackupPlan $plan) => [
                ...self::plan($plan),
                'latest' => ($backup = $latest->get($plan->id)) !== null ? self::backup($backup) : null,
            ]),
            ...self::formOptions(),
        ]);
    }

    public function show(BackupPlan $plan): Response
    {
        $plan->load('server:id,name', 'storage:id,name');

        return Inertia::render('backups/show', [
            'plan' => self::plan($plan),
            'backups' => $plan->backups()->with('user:id,name')->latest('id')->limit(100)->get()
                ->map(fn (Backup $backup) => self::backup($backup)),
            ...self::formOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $plan = new BackupPlan($this->validated($request));
        $plan->scheduleNext()->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => "Saved. The first backup runs {$plan->next_run_at?->diffForHumans()}."]);

        return to_route('backups.show', $plan);
    }

    public function update(Request $request, BackupPlan $plan): RedirectResponse
    {
        $plan->fill($this->validated($request, $plan))->scheduleNext()->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backup plan saved.']);

        return back();
    }

    public function run(Request $request, BackupPlan $plan, BackupRunner $runner): RedirectResponse
    {
        abort_unless($plan->server->status === ServerStatus::Active, 409, 'The server is not ready.');

        try {
            $runner->run($plan, $request->user());
        } catch (RuntimeException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backing up now. Progress is shown below.']);

        return back();
    }

    /**
     * Remove the plan, and with it the backups it made, from the bucket too.
     */
    public function destroy(Request $request, BackupPlan $plan, BackupDeleter $deleter): RedirectResponse
    {
        $request->validate(
            ['confirm_name' => ['required', 'string', 'in:'.$plan->name]],
            ['confirm_name.in' => 'Type the plan name exactly to confirm.'],
        );

        if ($plan->backups()->where('status', Backup::RUNNING)->exists()) {
            throw ValidationException::withMessages(['confirm_name' => 'Wait until the running backup has finished.']);
        }

        foreach ($plan->backups()->with('plan.storage')->get() as $backup) {
            try {
                $deleter->delete($backup, throw: true);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['confirm_name' => 'A backup could not be removed from storage, so the plan was kept: '.$e->getMessage()]);
            }
        }

        $plan->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => "Removed {$plan->name} and its backups."]);

        return to_route('backups.index');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?BackupPlan $plan = null): array
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('backup_plans', 'name')->ignore($plan?->id)
                ->whereIn('server_id', Server::query()->pluck('id')->all())],
            'server_id' => ['required', 'integer', Rule::exists('servers', 'id')->where('workspace_id', Workspace::requireCurrentId())],
            'backup_storage_id' => ['required', 'integer', Rule::exists('backup_storages', 'id')->where('workspace_id', Workspace::requireCurrentId())],
            'databases' => ['array'],
            'databases.*' => ['integer'],
            'sites' => ['array'],
            'sites.*' => ['integer'],
            'frequency' => ['required', Rule::in(BackupPlan::FREQUENCIES)],
            'time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'weekday' => ['nullable', 'required_if:frequency,weekly', 'integer', 'between:0,6'],
            'keep' => ['required', 'integer', 'min:1', 'max:365'],
            'enabled' => ['boolean'],
        ], [
            'time.regex' => 'Use a 24-hour time such as 02:30.',
        ]);

        $server = Server::query()->whereKey((int) $input['server_id'])->firstOrFail();
        $databases = Database::query()->where('server_id', $server->id)->whereIn('id', $input['databases'] ?? [])->pluck('id')->all();
        $sites = Site::query()->where('server_id', $server->id)->whereIn('id', $input['sites'] ?? [])->pluck('id')->all();

        if ($databases === [] && $sites === []) {
            throw ValidationException::withMessages(['databases' => 'Choose at least one database or site on this server.']);
        }

        if ($plan !== null && $plan->server_id !== $server->id && $plan->backups()->exists()) {
            throw ValidationException::withMessages(['server_id' => 'A plan with backups cannot move to another server. Create a new plan instead.']);
        }

        return [
            ...$input,
            'databases' => array_values(array_map('intval', $databases)),
            'sites' => array_values(array_map('intval', $sites)),
            'weekday' => $input['frequency'] === 'weekly' ? (int) $input['weekday'] : null,
            'enabled' => $request->boolean('enabled', true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function plan(BackupPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'server' => $plan->server?->only('id', 'name'),
            'storage' => $plan->storage?->only('id', 'name'),
            'server_id' => $plan->server_id,
            'backup_storage_id' => $plan->backup_storage_id,
            'databases' => $plan->databases,
            'sites' => $plan->sites,
            'frequency' => $plan->frequency,
            'time' => $plan->time,
            'weekday' => $plan->weekday,
            'keep' => $plan->keep,
            'enabled' => $plan->enabled,
            'schedule' => $plan->describeSchedule(),
            'next_run_at' => $plan->next_run_at?->toIso8601String(),
            'last_run_at' => $plan->last_run_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function backup(Backup $backup): array
    {
        return [
            'id' => $backup->id,
            'status' => $backup->status,
            'files' => array_map(fn (array $file) => [
                'type' => $file['type'],
                'name' => $file['name'],
                'engine' => $file['engine'] ?? null,
                'size' => $file['size'],
            ], $backup->files),
            'size_bytes' => $backup->size_bytes,
            'error' => $backup->error,
            'task_id' => $backup->task_id,
            'user' => $backup->relationLoaded('user') ? $backup->user?->name : null,
            'created_at' => $backup->created_at?->toIso8601String(),
            'finished_at' => $backup->finished_at?->toIso8601String(),
        ];
    }

    /**
     * What the plan form chooses from.
     *
     * @return array<string, mixed>
     */
    private static function formOptions(): array
    {
        return [
            'storages' => BackupStorage::query()->orderBy('name')->get(['id', 'name']),
            'servers' => Server::query()->where('status', ServerStatus::Active)->orderBy('name')->get()
                ->map(fn (Server $server) => [
                    'id' => $server->id,
                    'name' => $server->name,
                    'databases' => $server->databases()->where('status', Database::STATUS_ACTIVE)->orderBy('name')->get()
                        ->map(fn (Database $database) => ['id' => $database->id, 'name' => $database->name, 'engine' => $database->engine->value]),
                    'sites' => $server->sites()->where('status', SiteStatus::Active)->orderBy('domain')->get()
                        ->map(fn (Site $site) => ['id' => $site->id, 'domain' => $site->domain]),
                ]),
            'timezone' => config('app.timezone'),
        ];
    }
}
