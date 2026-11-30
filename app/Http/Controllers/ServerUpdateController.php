<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Servers\ServerUpdates;
use App\Ssh\SshException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Operating system updates on a server.
 */
class ServerUpdateController extends Controller
{
    public function packages(Server $server, ServerUpdates $updates): JsonResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409, 'The server is not ready.');

        try {
            return response()->json(['packages' => $updates->packages($server)]);
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /**
     * Install updates now. Refused while a deploy or other task runs: updating PHP or
     * Nginx restarts them, which would cut a deploy off half-way.
     */
    public function install(Request $request, Server $server, ServerUpdates $updates): RedirectResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409, 'The server is not ready.');

        $mode = $request->validate([
            'mode' => ['required', 'string', Rule::in(ServerUpdates::MODES)],
        ])['mode'];

        $busy = $server->tasks()->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])->latest('id')->first();
        if ($busy !== null) {
            throw ValidationException::withMessages(['mode' => "Wait until \"{$busy->name}\" has finished, then install updates."]);
        }

        $task = $updates->install($server, $mode, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$task->name} on {$server->name}. Progress is in the activity list below."]);

        return back();
    }

    public function automatic(Request $request, Server $server, ServerUpdates $updates): RedirectResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409, 'The server is not ready.');

        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reboot' => ['required', 'boolean'],
            'reboot_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ], [
            'reboot_time.regex' => 'Use a 24-hour time such as 04:00.',
        ]);

        if ($updates->running($server) !== null) {
            throw ValidationException::withMessages(['enabled' => 'Wait until the update task has finished.']);
        }

        $updates->configureAutomatic($server, [
            'enabled' => (bool) $input['enabled'],
            'reboot' => (bool) $input['reboot'],
            'reboot_time' => $input['reboot_time'],
        ], $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saving the update settings on the server.']);

        return back();
    }
}
