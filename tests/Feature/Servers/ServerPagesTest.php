<?php

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
});

function activeServer(): Server
{
    return Server::factory()->create([
        'status' => ServerStatus::Active,
        'software' => ['nginx' => '1.24.0', 'php' => ['8.5' => '8.5.13'], 'redis' => '7.0.15'],
    ]);
}

it('requires login for every server page', function () {
    $server = Server::factory()->create();

    $this->get(route('servers.index'))->assertRedirect(route('login'));
    $this->get(route('servers.create'))->assertRedirect(route('login'));
    $this->get(route('servers.show', $server))->assertRedirect(route('login'));
    $this->post(route('servers.store'))->assertRedirect(route('login'));
    $this->delete(route('servers.destroy', $server))->assertRedirect(route('login'));
    $this->post(route('servers.check', $server))->assertRedirect(route('login'));
});

it('lists servers and never sends private keys to the browser', function () {
    $server = activeServer();

    $index = $this->actingAs(User::factory()->create())->get(route('servers.index'));
    $index->assertInertia(fn (Assert $page) => $page
        ->component('servers/index')
        ->where('servers.0.name', $server->name)
        ->where('servers.0.php', ['8.5']));

    $show = $this->get(route('servers.show', $server));
    $show->assertInertia(fn (Assert $page) => $page
        ->component('servers/show')
        ->where('server.services', ['nginx', 'php8.5-fpm', 'redis-server', 'supervisor'])
        ->missing('server.private_key'));

    expect($index->getContent().$show->getContent())->not->toContain('OPENSSH PRIVATE KEY');
});

it('offers the connect form with the PHP versions', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('servers.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('servers/create')
            ->where('phpVersions', ['8.2', '8.3', '8.4', '8.5', '8.6'])
            ->where('defaults.php', ['8.4', '8.5']));
});

it('restarts only services the panel installed', function () {
    Queue::fake();
    $server = activeServer();
    $this->actingAs(User::factory()->create());

    $this->post(route('servers.services.restart', $server), ['service' => 'ssh'])->assertSessionHasErrors('service');
    $this->post(route('servers.services.restart', $server), ['service' => 'mysql'])->assertSessionHasErrors('service');

    $this->post(route('servers.services.restart', $server), ['service' => 'php8.5-fpm'])->assertRedirect();
    $task = Task::sole();
    expect($task->name)->toBe('Restart php8.5-fpm')
        ->and($task->script)->toContain("systemctl restart 'php8.5-fpm'");
});

it('refreshes stats', function () {
    $server = activeServer();
    $this->ssh->respond('/proc/loadavg', "cpus=4\nload=1.5 1 0.5\nmemory_total_mb=8000\nmemory_used_mb=2000\ndisk_total_gb=160.0\ndisk_used_gb=40.2\nuptime_seconds=90000\n");

    $this->actingAs(User::factory()->create())->post(route('servers.stats', $server))->assertRedirect();

    expect($server->fresh()->stats)->toMatchArray(['cpus' => 4, 'disk_used_gb' => 40.2, 'load' => [1.5, 1.0, 0.5]]);
});

it('removes a server only when its name is typed, and revokes the key', function () {
    $server = activeServer();
    $this->actingAs(User::factory()->create());

    $this->delete(route('servers.destroy', $server), ['confirm_name' => 'wrong'])->assertSessionHasErrors('confirm_name');
    expect($server->fresh())->not->toBeNull();

    $this->delete(route('servers.destroy', $server), ['confirm_name' => $server->name])->assertRedirect(route('servers.index'));

    $keyMaterial = explode(' ', $server->public_key)[1];
    expect(Server::count())->toBe(0)
        ->and(collect($this->ssh->commands)->contains(
            fn (string $command) => str_contains($command, 'grep -vF --') && str_contains($command, $keyMaterial)
        ))->toBeTrue();
});

it('still removes a server it cannot reach', function () {
    $server = activeServer();
    $this->ssh->connectError = SshException::unreachable($server->ip_address, 22, 'timed out');

    $this->actingAs(User::factory()->create())
        ->delete(route('servers.destroy', $server), ['confirm_name' => $server->name])
        ->assertRedirect(route('servers.index'));

    expect(Server::count())->toBe(0);
});
