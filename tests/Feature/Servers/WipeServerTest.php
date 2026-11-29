<?php

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Database;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Servers\ServerWiped;
use App\Servers\ServerWiper;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->actingAs(User::factory()->create());
    $this->server = Server::factory()->create(['status' => ServerStatus::Active, 'ssh_user' => 'root']);
});

function wipeForm(Server $server, array $overrides = []): array
{
    return ['parts' => ['software'], 'confirm_name' => $server->name, 'understood' => true, ...$overrides];
}

it('wipes the server as one task once the name is typed and the data loss is confirmed', function () {
    Site::factory()->create(['server_id' => $this->server->id, 'system_user' => 'shoptest']);

    $this->post(route('servers.wipe', $this->server), wipeForm($this->server))->assertRedirect();

    $task = Task::sole();
    expect($task->meta)->toBe(['kind' => 'wipe', 'parts' => ['sites', 'databases', 'software']])
        ->and($task->name)->toBe('Wipe the server')
        ->and($task->on_finish)->toBe(ServerWiped::class)
        ->and($this->server->fresh()->status)->toBe(ServerStatus::Wiping)
        ->and(array_column($task->steps, 'name'))->toBe([
            'Stopping and removing sites',
            'Removing databases and their data',
            'Uninstalling software',
            'Removing package sources',
            'Removing swap and firewall rules',
            "Removing the panel's access",
        ])
        ->and($task->script)->toContain("userdel --remove 'shoptest'")
        ->and($task->script)->not->toContain('systemctl reload nginx')
        ->and($task->script)->toContain('rm -rf "/home/"\'shoptest\'');
});

it('needs a choice, the name and the tick, and waits for running work', function () {
    $this->post(route('servers.wipe', $this->server), wipeForm($this->server, ['parts' => []]))->assertSessionHasErrors('parts');
    $this->post(route('servers.wipe', $this->server), wipeForm($this->server, ['parts' => ['everything']]))->assertSessionHasErrors('parts.0');
    $this->post(route('servers.wipe', $this->server), wipeForm($this->server, ['understood' => false]))->assertSessionHasErrors('understood');
    $this->post(route('servers.wipe', $this->server), wipeForm($this->server, ['confirm_name' => 'nope']))->assertSessionHasErrors('confirm_name');

    Task::factory()->create(['server_id' => $this->server->id, 'name' => 'Deploy shop.test', 'status' => TaskStatus::Running]);
    $this->post(route('servers.wipe', $this->server), wipeForm($this->server))
        ->assertSessionHasErrors(['confirm_name' => 'Wait until "Deploy shop.test" has finished, then wipe.']);

    expect(Task::where('meta->kind', 'wipe')->count())->toBe(0)
        ->and($this->server->fresh()->status)->toBe(ServerStatus::Active);
});

it('never removes the login user or a system account, nor odd names', function () {
    $this->server->update(['ssh_user' => 'deploy']);
    foreach (['shoptest', 'deploy', 'root', 'www-data', 'mysql', 'bad;name', 'Upper'] as $user) {
        Site::factory()->create(['server_id' => $this->server->id, 'system_user' => $user]);
    }

    expect(ServerWiper::siteUsers($this->server))->toBe(['shoptest']);

    $script = ServerWiper::script($this->server)->contents;
    expect($script)->not->toContain("userdel --remove 'deploy'")
        ->and($script)->not->toContain("'root'")
        ->and($script)->toContain('[ "$(id -u \'shoptest\')" -ge 1000 ]')
        ->and($script)->toContain("getent passwd 'deploy'");
});

it('removes only the panel key, matched by its key material', function () {
    $this->server->update(['public_key' => 'ssh-ed25519 AAAAC3NzaPanelKey panel@example']);

    expect(ServerWiper::script($this->server)->contents)->toContain("grep -vF -- 'AAAAC3NzaPanelKey' \"\$f\"");
});

it('renders a wipe script that is valid bash', function () {
    Site::factory()->create(['server_id' => $this->server->id, 'system_user' => 'shoptest']);
    $path = tempnam(sys_get_temp_dir(), 'wipe');
    file_put_contents($path, ServerWiper::script($this->server)->contents);

    exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code)->toBe(0, implode("\n", $output));
});

it('forgets the sites and databases once the wipe succeeds, and keeps the server for its record', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id]);
    Database::factory()->create(['server_id' => $this->server->id, 'site_id' => $site->id]);
    $this->server->update(['status' => ServerStatus::Wiping, 'software' => ['nginx' => '1.24'], 'stats' => ['cpus' => 2]]);
    $task = Task::factory()->create(['server_id' => $this->server->id, 'status' => TaskStatus::Succeeded, 'meta' => ['kind' => 'wipe']]);

    (new ServerWiped)->handle($task);

    $server = $this->server->fresh();
    expect($server->status)->toBe(ServerStatus::Wiped)
        ->and($server->software)->toBe([])
        ->and($server->stats)->toBeNull()
        ->and(Site::count())->toBe(0)
        ->and(Database::count())->toBe(0)
        ->and(Task::find($task->id))->not->toBeNull();

    $this->get(route('servers.show', $server))->assertInertia(fn (Assert $page) => $page
        ->where('server.status', 'wiped')
        ->where('wipe.id', $task->id));
});

it('leaves the server usable after a failed wipe, so it can be wiped again', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id]);
    $this->server->update(['status' => ServerStatus::Wiping]);
    $task = Task::factory()->create(['server_id' => $this->server->id, 'status' => TaskStatus::Failed, 'meta' => ['kind' => 'wipe']]);

    (new ServerWiped)->handle($task);

    expect($this->server->fresh()->status)->toBe(ServerStatus::Active)
        ->and($site->fresh())->not->toBeNull();
    $this->post(route('servers.wipe', $this->server), wipeForm($this->server))->assertRedirect();
});

it('removes a wiped server from the panel without trying to log in', function () {
    $this->server->update(['status' => ServerStatus::Wiped]);

    $this->delete(route('servers.destroy', $this->server), ['confirm_name' => $this->server->name])->assertRedirect(route('servers.index'));

    expect(Server::find($this->server->id))->toBeNull()
        ->and($this->ssh->commands)->toBe([]);
});

it('cannot wipe while provisioning or already wiping', function (ServerStatus $status) {
    $this->server->update(['status' => $status]);

    $this->post(route('servers.wipe', $this->server), wipeForm($this->server))->assertStatus(409);
})->with([ServerStatus::Provisioning, ServerStatus::Wiping, ServerStatus::Wiped, ServerStatus::Connecting]);

it('removes only the sites, keeping the software and the panel connected', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id, 'system_user' => 'shoptest', 'domain' => 'shop.test']);
    $database = Database::factory()->create(['server_id' => $this->server->id, 'site_id' => $site->id]);

    $this->post(route('servers.wipe', $this->server), wipeForm($this->server, ['parts' => ['sites']]))->assertRedirect();

    $task = Task::sole();
    expect($task->name)->toBe('Remove all sites')
        ->and($task->meta['parts'])->toBe(['sites'])
        ->and(array_column($task->steps, 'name'))->toBe(['Stopping and removing sites'])
        ->and($task->script)->toContain("rm -f /etc/nginx/sites-enabled/'shop.test'")
        ->and($task->script)->toContain("rm -f /etc/php/*/fpm/pool.d/'shoptest'.conf")
        ->and($task->script)->toContain("certbot delete --cert-name 'shop.test'")
        ->and($task->script)->toContain('systemctl reload nginx')
        ->and($task->script)->not->toContain('purge')
        ->and($task->script)->not->toContain('authorized_keys');

    $task->update(['status' => TaskStatus::Succeeded]);
    (new ServerWiped)->handle($task);

    expect($this->server->fresh()->status)->toBe(ServerStatus::Active)
        ->and(Site::count())->toBe(0)
        ->and($database->fresh()->site_id)->toBeNull();
});

it('removes only the panel\'s databases, one by one, keeping the database software', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id]);
    Database::factory()->create(['server_id' => $this->server->id, 'name' => 'shop_db', 'username' => 'shop_user']);
    $this->server->update(['software' => ['mysql' => '8.4']]);

    $this->post(route('servers.wipe', $this->server), wipeForm($this->server, ['parts' => ['databases']]))->assertRedirect();

    $task = Task::sole();
    expect($task->name)->toBe('Remove all databases')
        ->and(array_column($task->steps, 'name'))->toBe(['Deleting the databases'])
        ->and($task->script)->toContain('DROP DATABASE IF EXISTS `shop_db`;')
        ->and($task->script)->not->toContain('purge')
        ->and($task->script)->not->toContain('userdel');

    $task->update(['status' => TaskStatus::Succeeded]);
    (new ServerWiped)->handle($task);

    $server = $this->server->fresh();
    expect($server->status)->toBe(ServerStatus::Active)
        ->and($server->software)->toBe(['mysql' => '8.4'])
        ->and(Database::count())->toBe(0)
        ->and($site->fresh())->not->toBeNull();
});

it('names the sites-and-databases choice and keeps the server connected', function () {
    expect(ServerWiper::normalise(['databases', 'sites']))->toBe(['sites', 'databases'])
        ->and(ServerWiper::normalise(['software']))->toBe(['sites', 'databases', 'software'])
        ->and(ServerWiper::taskName(['sites', 'databases']))->toBe('Remove all sites and databases');

    $steps = ServerWiper::script($this->server, ['sites', 'databases'])->plannedSteps();
    expect($steps)->toBe(['Stopping and removing sites', 'Deleting the databases']);
});

it('renders valid bash for every choice', function (array $parts) {
    $site = Site::factory()->create(['server_id' => $this->server->id, 'system_user' => 'shoptest']);
    Database::factory()->create(['server_id' => $this->server->id, 'site_id' => $site->id]);
    Database::factory()->create(['server_id' => $this->server->id, 'engine' => 'postgresql']);
    $path = tempnam(sys_get_temp_dir(), 'wipe');
    file_put_contents($path, ServerWiper::script($this->server, $parts)->contents);

    exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code)->toBe(0, implode("\n", $output));
})->with([[['sites']], [['databases']], [['sites', 'databases']], [['software']]]);
