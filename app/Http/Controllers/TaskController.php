<?php

namespace App\Http\Controllers;

use App\Enums\TaskStatus;
use App\Models\Task;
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
            ->through(fn (Task $task) => $this->summary($task));

        return Inertia::render('tasks/index', [
            'tasks' => $tasks,
        ]);
    }

    public function show(Task $task): Response
    {
        $task->load('server:id,name,ip_address', 'user:id,name');

        return Inertia::render('tasks/show', [
            'task' => [
                ...$this->summary($task),
                'steps' => $task->steps,
                'output' => $task->output ?? '',
                'exit_code' => $task->exit_code,
                'error' => $task->error,
                'started_by' => $task->user?->name,
                'retry_of_id' => $task->retry_of_id,
            ],
        ]);
    }

    public function retry(Request $request, Task $task): RedirectResponse
    {
        abort_unless($task->status === TaskStatus::Failed, 409, 'Only failed tasks can be retried.');

        $retry = $task->retry($request->user());

        return to_route('tasks.show', $retry);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Task $task): array
    {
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
}
