<?php

use App\Enums\ServerStatus;
use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

/** Preflight output for a fresh, supported server. */
const FRESH_UBUNTU = "os_id=ubuntu\nos_version=24.04\nos_name=Ubuntu 24.04.3 LTS\narch=amd64\nuid=0\nsudo=yes\nmemory_mb=3900\ndisk_free_gb=70\n";

beforeEach(function () {
    Queue::fake();
    $this->ssh = (new FakeSshConnector)->respond('os-release', FRESH_UBUNTU);
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->actingAs(User::factory()->create());
});

function serverForm(array $overrides = []): array
{
    return [
        'name' => 'production-1',
        'ip_address' => '203.0.113.10',
        'password' => 'hunter2-root-password',
        'ssh_port' => '22',
        'ssh_user' => 'root',
        'php' => ['8.4', '8.5'],
        'node' => ['22', '24'],
        'mysql' => true,
        'postgresql' => false,
        'redis' => true,
        ...$overrides,
    ];
}

it('connects with one click: installs the key, checks, and starts provisioning', function () {
    $response = $this->post(route('servers.store'), serverForm());

    $server = Server::sole();
    $response->assertRedirect(route('servers.show', $server));

    expect($server->status)->toBe(ServerStatus::Provisioning)
        ->and($server->options)->toBe(['php' => ['8.4', '8.5'], 'node' => ['22', '24'], 'mysql' => true, 'postgresql' => false, 'redis' => true])
        ->and($server->os_name)->toBe('Ubuntu 24.04.3 LTS')
        ->and($server->preflight['passed'])->toBeTrue()
        ->and($server->provision_task_id)->not->toBeNull();

    // First login with the password adds the key; every later login uses the key.
    expect($this->ssh->logins)->toBe(['hunter2-root-password', null])
        ->and($this->ssh->ranCommandContaining(explode(' ', $server->public_key)[1]))->toBeTrue()
        ->and($this->ssh->ranCommandContaining('authorized_keys'))->toBeTrue();

    $task = Task::find($server->provision_task_id);
    expect($task->name)->toBe('Provision server')
        ->and($task->script)->toContain("PHP_VERSION='8.4'")
        ->and($task->script)->toContain("install_node '22'")
        ->and($task->script)->toContain("link_default_node '24'")
        ->and($task->script)->not->toContain('Installing PostgreSQL');
    Queue::assertPushed(RunTask::class);
});

it('never stores the password', function () {
    $this->post(route('servers.store'), serverForm());

    $everything = json_encode([
        DB::table('servers')->get(),
        DB::table('tasks')->get(),
        DB::table('jobs')->get(),
    ]);

    expect($everything)->not->toContain('hunter2-root-password');
});

it('explains a rejected password and keeps nothing', function () {
    $this->ssh->rejectPassword = true;

    $this->post(route('servers.store'), serverForm())
        ->assertSessionHasErrors(['password' => 'The server rejected this password. If the server only accepts SSH keys, leave the password blank to get a command to paste instead.']);

    expect(Server::count())->toBe(0);
});

it('explains an unreachable server and keeps nothing', function () {
    $this->ssh->connectError = SshException::unreachable('203.0.113.10', 22, 'Connection timed out');

    $this->post(route('servers.store'), serverForm())
        ->assertSessionHasErrors(['ip_address']);

    expect(Server::count())->toBe(0);
});

it('shows a command to paste when no password is given', function () {
    $this->post(route('servers.store'), serverForm(['password' => '']));

    $server = Server::sole();
    expect($server->status)->toBe(ServerStatus::Connecting)
        ->and($this->ssh->logins)->toBe([]);

    $this->get(route('servers.show', $server))->assertInertia(fn (Assert $page) => $page
        ->component('servers/show')
        ->where('pasteCommand', fn (string $command) => str_contains($command, trim($server->public_key))
            && str_contains($command, '>> ~/.ssh/authorized_keys'))
        ->where('server.status', 'connecting'));
});

it('waits quietly until the pasted key works, then provisions', function () {
    $this->post(route('servers.store'), serverForm(['password' => '']));
    $server = Server::sole();

    $this->ssh->rejectKey = true;
    $this->post(route('servers.check', $server))->assertRedirect();
    expect($server->fresh()->status)->toBe(ServerStatus::Connecting)
        ->and($server->fresh()->preflight)->toBeNull();

    $this->ssh->rejectKey = false;
    $this->post(route('servers.check', $server));
    expect($server->fresh()->status)->toBe(ServerStatus::Provisioning);
});

it('stops on an unsupported system without provisioning', function () {
    $this->ssh->respond('os-release', str_replace('24.04', '28.04', FRESH_UBUNTU));

    $this->post(route('servers.store'), serverForm());

    $server = Server::sole();
    expect($server->status)->toBe(ServerStatus::Connecting)
        ->and($server->preflight['passed'])->toBeFalse()
        ->and($server->provision_task_id)->toBeNull();
    Queue::assertNothingPushed();

    $this->post(route('servers.provision', $server))->assertStatus(409);
});

it('asks before provisioning over existing software', function () {
    $this->ssh->respond('os-release', FRESH_UBUNTU."installed.apache2=yes\n");

    $this->post(route('servers.store'), serverForm());

    $server = Server::sole();
    expect($server->status)->toBe(ServerStatus::Connecting)
        ->and($server->preflight['needs_confirmation'])->toBeTrue();

    $this->post(route('servers.provision', $server))->assertRedirect();
    expect($server->fresh()->status)->toBe(ServerStatus::Provisioning);
});

it('validates the form', function (array $overrides, string $field) {
    $this->post(route('servers.store'), serverForm($overrides))->assertSessionHasErrors($field);

    expect(Server::count())->toBe(0);
})->with([
    'name with a newline' => [['name' => "web\nevil"], 'name'],
    'not an IP' => [['ip_address' => 'example.com'], 'ip_address'],
    'unknown PHP' => [['php' => ['7.4']], 'php.0'],
    'port out of range' => [['ssh_port' => '70000'], 'ssh_port'],
    'unsafe user' => [['ssh_user' => 'root;id'], 'ssh_user'],
]);

it('refuses to connect the same server twice', function () {
    Server::factory()->create(['ip_address' => '203.0.113.10', 'ssh_port' => 22]);

    $this->post(route('servers.store'), serverForm())->assertSessionHasErrors('ip_address');
});
