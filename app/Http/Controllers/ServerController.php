<?php

namespace App\Http\Controllers;

use App\Agents\AgentManager;
use App\Enums\ServerStatus;
use App\Http\Requests\StoreServerRequest;
use App\Models\Alert;
use App\Models\Server;
use App\Models\Task;
use App\Servers\AuthorizedKeys;
use App\Servers\Provisioner;
use App\Servers\Runtimes;
use App\Servers\ServerUpdates;
use App\Servers\ServerWiper;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ServerController extends Controller
{
    public function index(): Response
    {
        $servers = Server::query()->orderBy('name')->get()->map(fn (Server $server) => [
            'id' => $server->id,
            'name' => $server->name,
            'ip_address' => $server->ip_address,
            'status' => $server->status->value,
            'os_name' => $server->os_name,
            'php' => array_keys($server->software['php'] ?? []),
            'created_at' => $server->created_at?->toIso8601String(),
        ]);

        return Inertia::render('servers/index', ['servers' => $servers]);
    }

    public function create(): Response
    {
        return Inertia::render('servers/create', [
            'phpVersions' => Provisioner::PHP_VERSIONS,
            'defaults' => Provisioner::defaultOptions(),
            'nodeVersions' => Provisioner::NODE_VERSIONS,
        ]);
    }

    /**
     * One-click connection. With a password, the panel logs in once, installs its own key,
     * and forgets the password. Without one, the server page shows a command to paste.
     */
    public function store(StoreServerRequest $request, SshConnector $ssh, Provisioner $provisioner): RedirectResponse
    {
        $server = new Server($request->safe()->only(['name', 'ip_address', 'ssh_port', 'ssh_user']));
        $server->status = ServerStatus::Connecting;
        $server->options = $request->softwareOptions();
        $server->assignNewKeyPair()->save();

        $password = $request->validated('password');

        if ($password === null) {
            return to_route('servers.show', $server);
        }

        try {
            $session = $ssh->connect($server, $password);

            try {
                AuthorizedKeys::add($session, $server);
            } finally {
                $session->disconnect();
            }
        } catch (SshException $e) {
            $server->delete();

            throw ValidationException::withMessages(
                str_contains($e->getMessage(), 'rejected the password')
                    ? ['password' => 'The server rejected this password. If the server only accepts SSH keys, leave the password blank to get a command to paste instead.']
                    : ['ip_address' => $e->getMessage()],
            );
        }

        try {
            $provisioner->check($server, $request->user());
        } catch (Throwable $e) {
            report($e);
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Connected, but the checks could not run: '.$e->getMessage()]);
        }

        return to_route('servers.show', $server);
    }

    public function show(Server $server): Response
    {
        $task = $server->provisionTask;
        $showProvisioning = $task !== null
            && in_array($server->status, [ServerStatus::Provisioning, ServerStatus::Failed], true);

        return Inertia::render('servers/show', [
            'server' => [
                'id' => $server->id,
                'name' => $server->name,
                'ip_address' => $server->ip_address,
                'ssh_port' => $server->ssh_port,
                'ssh_user' => $server->ssh_user,
                'status' => $server->status->value,
                'os_name' => $server->os_name,
                'options' => $server->options,
                'preflight' => $server->preflight,
                'software' => $server->software ?? [],
                'stats' => $server->stats,
                'stats_updated_at' => $server->stats_updated_at?->toIso8601String(),
                'provisioned_at' => $server->provisioned_at?->toIso8601String(),
                'host_key_fingerprint' => $server->host_key_fingerprint,
                'services' => $server->status === ServerStatus::Active ? $server->restartableServices() : [],
                'update_settings' => ServerUpdates::settings($server),
                'last_seen_at' => $server->last_seen_at?->toIso8601String(),
            ],
            'alerts' => $server->alerts()->open()->with('server:id,name', 'site:id,domain')->latest('opened_at')->get()
                ->map(fn (Alert $alert) => $alert->toSummary()),
            'pasteCommand' => $server->status === ServerStatus::Connecting && $server->preflight === null
                ? AuthorizedKeys::pasteCommand($server)
                : null,
            'provisioning' => $showProvisioning ? TaskController::detail($task) : null,
            // The wipe's progress, or how it ended, until the server is removed from the panel.
            'wipe' => ($wipe = $server->tasks()->where('meta->kind', 'wipe')->latest('id')->first()) !== null
                && ($server->status !== ServerStatus::Active || $wipe->created_at?->gt(now()->subHour()))
                    ? [...TaskController::detail($wipe), 'parts' => ServerWiper::normalise((array) ($wipe->meta['parts'] ?? ServerWiper::PARTS))]
                    : null,
            'runtimes' => $server->status === ServerStatus::Active ? app(Runtimes::class)->overview($server) : null,
            'agents' => $server->status === ServerStatus::Active && request()->user()?->can('admin') ? app(AgentManager::class)->overview($server) : null,
            'siteCount' => $server->sites()->count(),
            'databaseCount' => $server->databases()->count(),
            'restart' => ($restart = $server->recentRestart()) !== null ? [
                'task_id' => $restart->id,
                'status' => $restart->status->value,
                // The moment the server goes down: the task's end plus the scheduled delay.
                'at' => $restart->finished_at?->addSeconds(Server::RESTART_DELAY_SECONDS)->toIso8601String(),
            ] : null,
            'recentTasks' => $server->tasks()->latest('id')->limit(8)->get()
                ->map(fn (Task $task) => TaskController::summary($task)),
        ]);
    }

    /**
     * Removes the server from the panel. Its sites keep running. The panel's key is
     * removed from the server when it can be reached, so the panel loses its access.
     */
    public function destroy(Request $request, Server $server, SshConnector $ssh): RedirectResponse
    {
        $request->validate([
            'confirm_name' => ['required', 'string', 'in:'.$server->name],
        ], [
            'confirm_name.in' => 'Type the server\'s name exactly to confirm.',
        ]);

        $revoked = false;

        // A wiped server has already lost the panel's key, so there is nothing to take off.
        if ($server->status === ServerStatus::Wiped) {
            $server->delete();
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$server->name} was removed from the panel."]);

            return to_route('servers.index');
        }

        try {
            $session = $ssh->connect($server);

            try {
                AuthorizedKeys::remove($session, $server);
                $revoked = true;
            } finally {
                $session->disconnect();
            }
        } catch (Throwable) {
            // Unreachable or already revoked: removing it from the panel still goes ahead.
        }

        $server->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $revoked
                ? "{$server->name} was removed and the panel's key was taken off the server."
                : "{$server->name} was removed. The server couldn't be reached, so the panel's key may still be in its authorized_keys.",
        ]);

        return to_route('servers.index');
    }
}
