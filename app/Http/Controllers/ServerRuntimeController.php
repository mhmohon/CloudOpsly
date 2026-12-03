<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Servers\Runtimes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The PHP and Node.js versions on a server.
 */
class ServerRuntimeController extends Controller
{
    /**
     * Install or remove a version, or make it the default.
     */
    public function update(Request $request, Server $server, Runtimes $runtimes): RedirectResponse
    {
        abort_unless($server->status === ServerStatus::Active, 409, 'The server is not ready.');

        $input = $request->validate([
            'runtime' => ['required', 'string', Rule::in(Runtimes::RUNTIMES)],
            'action' => ['required', 'string', Rule::in(Runtimes::ACTIONS)],
            'version' => ['required', 'string', 'regex:/^\d{1,2}(\.\d{1,2})?$/'],
        ]);

        $refusal = $runtimes->refusal($server, $input['runtime'], $input['action'], $input['version']);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['version' => $refusal]);
        }

        $task = $runtimes->queue($server, $input['runtime'], $input['action'], $input['version'], $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$task->name} on {$server->name}. Progress is in the activity list."]);

        return back();
    }
}
