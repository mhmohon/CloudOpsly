<?php

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Servers\ServerUpdates;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->actingAs(User::factory()->create());
    $this->server = Server::factory()->create(['status' => ServerStatus::Active]);
});

it('lists waiting packages, security updates first', function () {
    $this->ssh->queue(implode("\n", [
        'Listing...',
        'curl/noble-updates 8.5.0-2ubuntu10.7 amd64 [upgradable from: 8.5.0-2ubuntu10.6]',
        'openssl/noble-updates,noble-security 3.0.13-0ubuntu3.5 amd64 [upgradable from: 3.0.13-0ubuntu3.4]',
        'not a package line',
    ]));

    $this->getJson(route('servers.updates.packages', $this->server))
        ->assertOk()
        ->assertExactJson(['packages' => [
            ['name' => 'openssl', 'from' => '3.0.13-0ubuntu3.4', 'to' => '3.0.13-0ubuntu3.5', 'security' => true],
            ['name' => 'curl', 'from' => '8.5.0-2ubuntu10.6', 'to' => '8.5.0-2ubuntu10.7', 'security' => false],
        ]]);
});

it('installs security updates only through unattended-upgrade', function () {
    Queue::fake();

    $this->post(route('servers.updates.install', $this->server), ['mode' => 'security'])->assertRedirect();

    $task = Task::sole();
    expect($task->name)->toBe('Install security updates')
        ->and($task->meta)->toMatchArray(['kind' => 'updates', 'mode' => 'security'])
        ->and($task->script)->toContain('unattended-upgrade -v')
        ->and($task->script)->not->toContain('upgrade --with-new-pkgs')
        ->and(array_column($task->steps, 'name'))->toBe([
            'Waiting for other package installs', 'Downloading the package lists', 'Installing security updates', 'Checking what is left',
        ]);
    Queue::assertPushed(RunTask::class);
});

it('installs all updates, keeping changed config files', function () {
    Queue::fake();

    $this->post(route('servers.updates.install', $this->server), ['mode' => 'all'])->assertRedirect();

    expect(Task::sole()->script)
        ->toContain('upgrade --with-new-pkgs')
        ->toContain('--force-confold')
        ->toContain('NEEDRESTART_MODE=a');
});

it('refuses to install updates while another task runs', function () {
    Task::factory()->create(['server_id' => $this->server->id, 'name' => 'Deploy shop.test', 'status' => TaskStatus::Running]);

    $this->post(route('servers.updates.install', $this->server), ['mode' => 'all'])
        ->assertSessionHasErrors(['mode' => 'Wait until "Deploy shop.test" has finished, then install updates.']);

    expect(Task::query()->where('meta->kind', 'updates')->exists())->toBeFalse();
});

it('keeps installing updates for owners and admins', function () {
    $this->actingAs(User::factory()->member()->create());

    $this->post(route('servers.updates.install', $this->server), ['mode' => 'all'])->assertForbidden();
    $this->put(route('servers.updates.automatic', $this->server), ['enabled' => true, 'reboot' => false, 'reboot_time' => '04:00'])->assertForbidden();
});

it('refreshes the server details after updates are installed', function () {
    $this->ssh->queue(
        "::step:: Installing security updates\n::fact:: updates_left=2\n::fact:: reboot_required=1\n",
        "updates=2\nsecurity_updates=0\nreboot_required=1\ncpus=2\n",
    );

    app(ServerUpdates::class)->install($this->server, 'security');

    expect(Task::sole()->status)->toBe(TaskStatus::Succeeded)
        ->and($this->server->fresh()->stats)->toMatchArray(['updates' => 2, 'security_updates' => 0, 'reboot_required' => true]);
});

it('saves automatic update settings once the server has them', function () {
    $this->put(route('servers.updates.automatic', $this->server), [
        'enabled' => true, 'reboot' => true, 'reboot_time' => '03:30',
    ])->assertRedirect();

    $task = Task::sole();
    expect($task->status)->toBe(TaskStatus::Succeeded)
        ->and($task->script)->toContain('APT::Periodic::Unattended-Upgrade "1";')
        ->and($task->script)->toContain('Unattended-Upgrade::Automatic-Reboot "true";')
        ->and($task->script)->toContain('Unattended-Upgrade::Automatic-Reboot-Time "03:30";')
        ->and($this->server->fresh()->update_settings)->toBe(['enabled' => true, 'reboot' => true, 'reboot_time' => '03:30']);
});

it('keeps the old settings when the server refuses the new ones', function () {
    $this->ssh->replies(['E: dpkg was interrupted'], 1);

    $this->put(route('servers.updates.automatic', $this->server), [
        'enabled' => false, 'reboot' => false, 'reboot_time' => '04:00',
    ]);

    expect(Task::sole()->status)->toBe(TaskStatus::Failed)
        ->and($this->server->fresh()->update_settings)->toBeNull()
        ->and(ServerUpdates::settings($this->server->fresh()))->toMatchArray(['enabled' => true, 'saved' => false]);
});

it('rejects a restart time that is not a time', function () {
    $this->put(route('servers.updates.automatic', $this->server), [
        'enabled' => true, 'reboot' => true, 'reboot_time' => '25:00; reboot',
    ])->assertSessionHasErrors('reboot_time');

    expect(Task::count())->toBe(0);
});
