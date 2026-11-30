<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Task;
use App\Scripts\Script;
use App\Servers\Provisioner;
use App\Servers\RemovalFailed;
use App\Servers\ServerStats;
use App\Servers\ServerWiper;
use App\Servers\StorageManager;
use App\Ssh\SshException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Actions on a server after it has been added: connection checks,
 * provisioning, stats and service restarts.
 */
class ServerActionController extends Controller
{
    /**
     * Try the panel's key. The server page calls this every few seconds while
     * waiting for the user to paste the command, and on "Check now".
     */
    public function check(Request $request, Server $server, Provisioner $provisioner): RedirectResponse
    {
        if ($server->status !== ServerStatus::Connecting) {
            return back();
        }

        $manual = $request->boolean('manual');

        try {
            $connected = $provisioner->check($server, $request->user());
        } catch (SshException $e) {
            if ($manual) {
                Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);
            }

            return back();
        }

        if (! $connected && $manual) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'The server doesn\'t accept the panel\'s key yet. Paste the command, then check again.']);
        }

        return back();
    }

    /**
     * Provision after the user accepted a preflight warning, or retry after a failure.
     *
     * With "fresh", the software already on the server is removed first, with all its
     * data, so it needs the same confirmation as a wipe.
     */
    public function provision(Request $request, Server $server, Provisioner $provisioner): RedirectResponse
    {
        $allowed = match ($server->status) {
            ServerStatus::Failed => true,
            ServerStatus::Connecting => ($server->preflight['passed'] ?? false) === true,
            default => false,
        };

        abort_unless($allowed, 409, 'This server cannot be provisioned right now.');

        $fresh = $request->boolean('fresh');

        if ($fresh) {
            abort_unless($server->status === ServerStatus::Connecting, 409, 'Only a server that has not been set up yet can be wiped this way.');

            $request->validate([
                'confirm_name' => ['required', 'string', 'in:'.$server->name],
                'understood' => ['accepted'],
            ], [
                'confirm_name.in' => 'Type the server name exactly to confirm.',
                'understood.accepted' => 'Tick the box to confirm that the data is deleted for good.',
            ]);
        }

        // A retry repeats the removal only when the last fresh setup stopped before it finished.
        if ($server->status === ServerStatus::Failed) {
            $fresh = Provisioner::retryIsFresh($server->provisionTask);
        }

        $provisioner->provision($server, $request->user(), $fresh);

        return back();
    }

    public function refreshStats(Request $request, Server $server, ServerStats $stats): RedirectResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409);

        try {
            $stats->refresh($server);
        } catch (SshException $e) {
            // While a restart is awaited, the page asks repeatedly and expects failures.
            if (! $request->boolean('quiet')) {
                Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);
            }
        }

        return back();
    }

    /**
     * Restart the server. Refused while any task runs or waits on it, such as a deploy,
     * which uses its site's lock rather than the server's and would be cut off half-way.
     */
    public function restart(Request $request, Server $server): RedirectResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409, 'The server is not ready.');

        $request->validate(
            ['confirm_name' => ['required', 'string', 'in:'.$server->name]],
            ['confirm_name.in' => 'Type the server name exactly to confirm.'],
        );

        $busy = $server->tasks()->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])->latest('id')->first();
        if ($busy !== null) {
            // Shown in the dialog, which stays open.
            throw ValidationException::withMessages(['confirm_name' => "Wait until \"{$busy->name}\" has finished, then restart."]);
        }

        Task::queue(
            server: $server,
            name: 'Restart the server',
            script: Script::render('scripts.reboot', ['delay' => Server::RESTART_DELAY_SECONDS]),
            meta: ['kind' => 'reboot'],
            timeout: 60,
            user: $request->user(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => "Restarting {$server->name}. Its sites are back once it has started, usually within two minutes."]);

        return back();
    }

    /**
     * Remove everything the panel set up on the server. Like a restart, it waits for
     * running work, since it would pull the software out from under a deploy.
     */
    public function wipe(Request $request, Server $server, ServerWiper $wiper): RedirectResponse
    {
        abort_unless(in_array($server->status, [ServerStatus::Active, ServerStatus::Failed], true), 409, 'This server cannot be wiped now.');

        $request->validate([
            'parts' => ['required', 'array', 'min:1'],
            'parts.*' => ['string', 'in:'.implode(',', ServerWiper::PARTS)],
            'confirm_name' => ['required', 'string', 'in:'.$server->name],
            'understood' => ['accepted'],
        ], [
            'parts.required' => 'Choose what to remove.',
            'parts.min' => 'Choose what to remove.',
            'confirm_name.in' => 'Type the server name exactly to confirm.',
            'understood.accepted' => 'Tick the box to confirm that the data is deleted for good.',
        ]);

        $busy = $server->tasks()->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])->latest('id')->first();
        if ($busy !== null) {
            throw ValidationException::withMessages(['confirm_name' => "Wait until \"{$busy->name}\" has finished, then wipe."]);
        }

        $task = $wiper->wipe($server, array_values($request->array('parts')), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$task->name} on {$server->name}. Progress is shown on this page."]);

        return back();
    }

    public function storage(Server $server, StorageManager $storage): JsonResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409, 'The server is not ready.');

        try {
            return response()->json([
                ...$storage->scan($server),
                // Home folders are named after site users, so the page can say which site each belongs to.
                'site_users' => $server->sites()->pluck('domain', 'system_user'),
            ]);
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function removeFile(Request $request, Server $server, StorageManager $storage): JsonResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409, 'The server is not ready.');

        $input = $request->validate([
            'path' => ['required', 'string', 'max:4096'],
            'empty' => ['boolean'],
        ]);

        try {
            return response()->json($storage->removeFile($server, $input['path'], $request->boolean('empty'), $request->user()));
        } catch (InvalidArgumentException|RemovalFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function clean(Request $request, Server $server, StorageManager $storage): JsonResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409, 'The server is not ready.');

        $key = $request->validate([
            'cleanup' => ['required', 'string', Rule::in(array_keys(StorageManager::CLEANUPS))],
        ])['cleanup'];

        try {
            return response()->json($storage->clean($server, $key, $request->user()));
        } catch (RemovalFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function restartService(Request $request, Server $server): RedirectResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409);

        $service = $request->validate([
            'service' => ['required', 'string', Rule::in($server->restartableServices())],
        ])['service'];

        Task::queue(
            server: $server,
            name: "Restart {$service}",
            script: Script::render('scripts.restart-service', ['service' => $service]),
            meta: ['kind' => 'restart-service'],
            timeout: 120,
            user: $request->user(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => "Restarting {$service}. Progress is in the activity list below."]);

        return back();
    }
}
