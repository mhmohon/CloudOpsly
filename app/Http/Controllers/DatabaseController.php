<?php

namespace App\Http\Controllers;

use App\Databases\DatabaseBrowser;
use App\Databases\DatabaseManager;
use App\Databases\QueryFailed;
use App\Enums\DatabaseEngine;
use App\Enums\ServerStatus;
use App\Models\Database;
use App\Models\Server;
use App\Models\Workspace;
use App\Ssh\SshException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class DatabaseController extends Controller
{
    public function index(): Response
    {
        $databases = Database::query()->with('server:id,name,ip_address', 'site:id,domain')->orderBy('name')->get()
            ->map(fn (Database $database) => [
                'id' => $database->id,
                'name' => $database->name,
                'username' => $database->username,
                'engine' => $database->engine->value,
                'engine_label' => $database->engine->label(),
                'port' => $database->engine->port(),
                'status' => $database->status,
                'server' => $database->server->only('id', 'name', 'ip_address'),
                'site' => $database->site?->only('id', 'domain'),
            ]);

        $servers = Server::query()->where('status', ServerStatus::Active)->orderBy('name')->get()
            ->map(fn (Server $server) => [
                'id' => $server->id,
                'name' => $server->name,
                'engines' => array_values(array_filter(array_map(
                    fn (DatabaseEngine $e) => $server->hasSoftware($e->value) ? ['value' => $e->value, 'label' => $e->label()] : null,
                    DatabaseEngine::cases(),
                ))),
            ]);

        return Inertia::render('databases/index', ['databases' => $databases, 'servers' => $servers]);
    }

    public function store(Request $request, DatabaseManager $manager): RedirectResponse
    {
        $input = $request->validate([
            'server_id' => ['required', 'integer', Rule::exists('servers', 'id')->where('status', ServerStatus::Active->value)->where('workspace_id', Workspace::requireCurrentId())],
            'engine' => ['required', Rule::enum(DatabaseEngine::class)],
            'name' => [
                'required', 'string', 'regex:/^[a-z][a-z0-9_]{1,31}$/',
                Rule::unique('databases', 'name')->where('server_id', $request->input('server_id'))->where('engine', $request->input('engine')),
            ],
        ], [
            'name.regex' => 'Use 2–32 lower-case letters, numbers and underscores, starting with a letter.',
            'name.unique' => 'This server already has a database with that name.',
        ]);

        $server = Server::query()->whereKey((int) $input['server_id'])->firstOrFail();
        $engine = DatabaseEngine::from($input['engine']);

        if (! $server->hasSoftware($engine->value)) {
            return back()->withErrors(['engine' => "{$engine->label()} is not installed on {$server->name}."]);
        }

        $manager->create($server, $engine, $input['name'], $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Creating {$input['name']}."]);

        return back();
    }

    /**
     * The data browser. Tables and rows are read from the server by the page, so it opens at once.
     */
    public function show(Database $database): Response
    {
        $database->load('server:id,name,ip_address', 'site:id,domain');

        return Inertia::render('databases/show', [
            'database' => [
                'id' => $database->id,
                'name' => $database->name,
                'engine' => $database->engine->value,
                'engine_label' => $database->engine->label(),
                'status' => $database->status,
                'server' => $database->server->only('id', 'name', 'ip_address'),
                'site' => $database->site?->only('id', 'domain'),
            ],
            'pageSize' => DatabaseBrowser::PAGE_SIZE,
        ]);
    }

    public function tables(Database $database, DatabaseBrowser $browser): JsonResponse
    {
        abort_unless($database->status === Database::STATUS_ACTIVE, 409, 'The database is not ready.');

        try {
            return response()->json(['tables' => $browser->tables($database)]);
        } catch (SshException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function rows(Request $request, Database $database, string $table, DatabaseBrowser $browser): JsonResponse
    {
        abort_unless($database->status === Database::STATUS_ACTIVE, 409, 'The database is not ready.');
        abort_if(strlen($table) > 128, 404);

        try {
            $page = $browser->rows($database, $table, max(1, $request->integer('page', 1)));
        } catch (SshException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        abort_if($page === null, 404, "There is no table named {$table}.");

        return response()->json($page);
    }

    /**
     * Run SQL the user typed. It cannot change data: see DatabaseBrowser::runQuery().
     */
    public function query(Request $request, Database $database, DatabaseBrowser $browser): JsonResponse
    {
        abort_unless($database->status === Database::STATUS_ACTIVE, 409, 'The database is not ready.');

        $sql = trim((string) $request->validate(['sql' => ['required', 'string', 'max:20000']])['sql']);

        try {
            return response()->json($browser->runQuery($database, $sql));
        } catch (QueryFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function credentials(Database $database): JsonResponse
    {
        return response()->json([
            'host' => '127.0.0.1',
            'port' => $database->engine->port(),
            'database' => $database->name,
            'username' => $database->username,
            'password' => $database->password,
            'ssh' => $database->server->ip_address,
        ]);
    }

    public function resetPassword(Request $request, Database $database, DatabaseManager $manager): RedirectResponse
    {
        abort_unless($database->status === Database::STATUS_ACTIVE, 409);

        $manager->resetPassword($database, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => $database->site !== null
            ? "Changing the password and updating {$database->site->domain}."
            : 'Changing the password.']);

        return back();
    }

    public function destroy(Request $request, Database $database, DatabaseManager $manager): RedirectResponse
    {
        $request->validate(
            ['confirm_name' => ['required', 'string', 'in:'.$database->name]],
            ['confirm_name.in' => 'Type the database name exactly to confirm.'],
        );

        abort_if($database->site_id !== null, 409, 'A site uses this database. Delete the site first, or keep the database.');

        $manager->delete($database, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Deleting {$database->name}."]);

        return back();
    }
}
