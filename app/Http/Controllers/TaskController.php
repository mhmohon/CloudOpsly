<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\Task;
use App\Servers\Provisioner;
use App\Sites\Deployer;
use App\Sites\SiteCreator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TaskController extends Controller
{
    public function index(): Response
    {
        $tasks = Task::query()
            ->with('server:id,name,ip_address')
            ->latest('id')
            ->paginate(25)
            ->through(fn (Task $task) => self::summary($task));

        return Inertia::render('tasks/index', [
            'tasks' => $tasks,
        ]);
    }

    public function show(Task $task): Response
    {
        return Inertia::render('tasks/show', [
            'task' => self::detail($task),
        ]);
    }

    /**
     * A task's steps and output, for pages that show a log without leaving the page.
     */
    public function log(Task $task): JsonResponse
    {
        return response()->json(self::detail($task));
    }

    public function retry(Request $request, Task $task, Provisioner $provisioner): RedirectResponse
    {
        abort_unless($task->status === TaskStatus::Failed, 409, 'Only failed tasks can be retried.');

        // Provisioning is retried through the server, so its status follows the new run.
        if (($task->meta['kind'] ?? null) === 'provision') {
            $server = $task->server;

            abort_unless(
                $server->status === ServerStatus::Failed && $server->provision_task_id === $task->id,
                409,
                'A newer provisioning run exists for this server.',
            );

            $retry = $provisioner->provision($server, $request->user(), Provisioner::retryIsFresh($task));
            abort_if($retry === null, 409, 'This server is already being provisioned.');

            return to_route('tasks.show', $retry);
        }

        // Deploys and site setups are queued afresh, with a new GitHub token. They continue from
        // the step that failed when the release that run left on the server can still be used.
        if (in_array($task->meta['kind'] ?? null, ['deploy', 'site-setup'], true)) {
            $site = Site::query()->whereKey((int) ($task->meta['site_id'] ?? 0))->first();
            abort_if($site === null, 409, 'The site no longer exists.');

            if ($task->meta['kind'] === 'site-setup') {
                abort_unless($site->status === SiteStatus::Failed && $site->setup_task_id === $task->id, 409, 'A newer setup run exists for this site.');

                return to_route('tasks.show', app(SiteCreator::class)->setup($site, $request->user(), resume: true));
            }

            abort_unless($site->status === SiteStatus::Active, 409, 'The site is not active.');
            $deployment = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL, $request->user(), retryOf: $task);

            return to_route('tasks.show', $deployment->task_id);
        }

        return to_route('tasks.show', $task->retry($request->user()));
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(Task $task): array
    {
        $task->loadMissing('server:id,name,ip_address');

        return [
            'id' => $task->id,
            'name' => $task->name,
            'status' => $task->status->value,
            'server' => $task->server?->only('id', 'name', 'ip_address'),
            'created_at' => $task->created_at?->toIso8601String(),
            'started_at' => $task->started_at?->toIso8601String(),
            'finished_at' => $task->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Task $task): array
    {
        $task->loadMissing('user:id,name');

        return [
            ...self::summary($task),
            'steps' => $task->steps,
            'output' => $task->output ?? '',
            'exit_code' => $task->exit_code,
            'error' => $task->error,
            'started_by' => $task->user?->name,
            'retry_of_id' => $task->retry_of_id,
        ];
    }
}
