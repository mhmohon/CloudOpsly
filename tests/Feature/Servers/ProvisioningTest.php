<?php

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Servers\Preflight;
use App\Servers\Provisioner;
use App\Servers\ProvisioningFinished;
use App\Servers\ServerWiper;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
});

const PROVISION_OUTPUT = <<<'OUT'
::step:: Checking services
Running: nginx
::fact:: os_name=Ubuntu 24.04.3 LTS
::fact:: nginx=1.24.0
::fact:: php.8.5=8.5.13
::fact:: php.8.4=8.4.28
::fact:: mysql=8.0.46
::fact:: empty=
The server is ready.
OUT;

it('marks the server active and records versions when provisioning succeeds', function () {
    $this->ssh->replies([PROVISION_OUTPUT])
        ->respond('/proc/loadavg', "cpus=2\nload=0.10 0.20 0.30\nmemory_total_mb=3900\nmemory_used_mb=900\ndisk_total_gb=75.0\ndisk_used_gb=6.5\nuptime_seconds=600\n");
    $server = Server::factory()->create(['status' => ServerStatus::Connecting, 'options' => Provisioner::defaultOptions()]);

    app(Provisioner::class)->provision($server);

    $server->refresh();
    expect($server->status)->toBe(ServerStatus::Active)
        ->and($server->provisioned_at)->not->toBeNull()
        ->and($server->software)->toEqual([
            'nginx' => '1.24.0',
            'php' => ['8.4' => '8.4.28', '8.5' => '8.5.13'],
            'mysql' => '8.0.46',
        ])
        ->and(array_keys($server->software['php']))->toBe(['8.4', '8.5'])
        ->and($server->stats['memory_total_mb'])->toBe(3900)
        ->and($server->stats['load'])->toBe([0.1, 0.2, 0.3])
        ->and($server->restartableServices())->toBe(['nginx', 'php8.4-fpm', 'php8.5-fpm', 'mysql', 'supervisor']);
});

it('marks the server failed when provisioning fails, and retries it', function () {
    $this->ssh->replies(["::step:: Installing Nginx\nE: Unable to locate package\n"], exitCode: 100);
    $server = Server::factory()->create(['status' => ServerStatus::Connecting, 'options' => Provisioner::defaultOptions()]);

    $first = app(Provisioner::class)->provision($server);
    expect($server->fresh()->status)->toBe(ServerStatus::Failed);

    $this->ssh->replies([PROVISION_OUTPUT]);
    $this->actingAs(User::factory()->create())->post(route('servers.provision', $server))->assertRedirect();

    $server->refresh();
    expect($server->status)->toBe(ServerStatus::Active)
        ->and($server->provision_task_id)->not->toBe($first->id);
});

it('retries provisioning from the activity page through the server', function () {
    $this->ssh->replies(['boom'], exitCode: 1);
    $server = Server::factory()->create(['status' => ServerStatus::Connecting, 'options' => Provisioner::defaultOptions()]);
    $failed = app(Provisioner::class)->provision($server);

    $this->ssh->replies([PROVISION_OUTPUT], exitCode: 0);
    $this->actingAs(User::factory()->create())->post(route('tasks.retry', $failed));

    expect($server->fresh()->status)->toBe(ServerStatus::Active);
});

it('starts provisioning only once', function () {
    Queue::fake();
    $server = Server::factory()->create(['status' => ServerStatus::Connecting, 'options' => Provisioner::defaultOptions()]);

    expect(app(Provisioner::class)->provision($server))->not->toBeNull()
        ->and(app(Provisioner::class)->provision($server))->toBeNull()
        ->and(Task::count())->toBe(1);
});

it('ignores the result of a provisioning run that has been replaced', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Provisioning]);
    $old = Task::factory()->create(['server_id' => $server->id, 'status' => TaskStatus::Failed]);
    $server->update(['provision_task_id' => Task::factory()->create(['server_id' => $server->id])->id]);

    (new ProvisioningFinished)->handle($old);

    expect($server->fresh()->status)->toBe(ServerStatus::Provisioning);
});

it('renders valid bash for any software selection', function (array $options, array $present, array $absent) {
    $server = Server::factory()->make(['ssh_port' => 2222, 'options' => [...Provisioner::defaultOptions(), ...$options]]);

    $script = app(Provisioner::class)->script($server);

    $path = tempnam(sys_get_temp_dir(), 'provision');
    file_put_contents($path, $script->contents);
    exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code)->toBe(0, implode("\n", $output))
        ->and($script->contents)->toContain("ufw allow '2222'/tcp");

    foreach ($present as $step) {
        expect($script->plannedSteps())->toContain($step);
    }
    foreach ($absent as $step) {
        expect($script->plannedSteps())->not->toContain($step);
    }
})->with([
    'everything' => [[], ['Installing PHP', 'Installing Node.js', 'Installing MySQL', 'Installing PostgreSQL', 'Installing Redis'], []],
    'web server only' => [
        ['php' => [], 'node' => false, 'mysql' => false, 'postgresql' => false, 'redis' => false],
        ['Installing Nginx', 'Checking services'],
        ['Installing PHP', 'Installing Composer', 'Installing Node.js', 'Installing MySQL'],
    ],
]);

it('makes the newest selected PHP the command-line default', function () {
    $server = Server::factory()->make(['options' => [...Provisioner::defaultOptions(), 'php' => ['8.6', '8.2', '8.4']]]);

    $script = app(Provisioner::class)->script($server)->contents;

    expect($script)->toContain("update-alternatives --set php /usr/bin/php'8.6'")
        ->and(strpos($script, "PHP_VERSION='8.2'"))->toBeLessThan(strpos($script, "PHP_VERSION='8.4'"));
});

it('evaluates preflight facts', function (array $facts, bool $passed, bool $confirm) {
    $result = Preflight::evaluate([
        'os_id' => 'ubuntu', 'os_version' => '24.04', 'os_name' => 'Ubuntu', 'arch' => 'amd64',
        'uid' => '0', 'sudo' => 'no', 'memory_mb' => '2000', 'disk_free_gb' => '40',
        ...$facts,
    ]);

    expect($result['passed'])->toBe($passed)
        ->and($result['needs_confirmation'])->toBe($confirm);
})->with([
    'fresh 24.04' => [[], true, false],
    'fresh 22.04' => [['os_version' => '22.04'], true, false],
    'fresh 26.04' => [['os_version' => '26.04'], true, false],
    'Ubuntu 28.04 (untested)' => [['os_version' => '28.04'], false, false],
    'Debian' => [['os_id' => 'debian', 'os_version' => '12'], false, false],
    'i386' => [['arch' => 'i386'], false, false],
    'user with sudo' => [['uid' => '1000', 'sudo' => 'yes'], true, false],
    'user without sudo' => [['uid' => '1000', 'sudo' => 'no'], false, false],
    'small disk only warns' => [['disk_free_gb' => '5'], true, false],
    'existing nginx asks' => [['installed.nginx' => 'yes'], true, true],
]);

function preflightWithSoftware(): array
{
    return [
        'passed' => true,
        'needs_confirmation' => true,
        'checks' => [['name' => 'Fresh server', 'status' => 'warn', 'message' => 'Already installed: nginx, postgresql.']],
    ];
}

it('wipes the software already on a server before setting it up, once confirmed', function () {
    Queue::fake();
    $server = Server::factory()->create(['name' => 'Contabo', 'status' => ServerStatus::Connecting, 'preflight' => preflightWithSoftware(), 'options' => Provisioner::defaultOptions()]);
    $this->actingAs(User::factory()->create());

    $this->post(route('servers.provision', $server), ['fresh' => true, 'confirm_name' => 'nope'])
        ->assertSessionHasErrors(['confirm_name', 'understood']);
    expect(Task::count())->toBe(0);

    $this->post(route('servers.provision', $server), ['fresh' => true, 'confirm_name' => 'Contabo', 'understood' => true])
        ->assertRedirect();

    $task = Task::sole();
    expect($server->fresh()->status)->toBe(ServerStatus::Provisioning)
        ->and($task->name)->toBe('Wipe and provision server')
        ->and($task->meta['fresh'])->toBeTrue()
        ->and(array_slice(array_column($task->steps, 'name'), 0, 4))->toBe(Provisioner::REMOVAL_STEPS)
        ->and($task->script)
        ->toContain('|mariadb-.+)$')
        ->toContain("installed_packages '^(apache2(-.+)?|libapache2-.+|caddy)$'")
        // The panel keeps its access: that step belongs to the wipe only.
        ->not->toContain("Removing the panel's access");
});

it('sets up without removing anything unless asked', function () {
    Queue::fake();
    $server = Server::factory()->create(['status' => ServerStatus::Connecting, 'preflight' => preflightWithSoftware(), 'options' => Provisioner::defaultOptions()]);

    $this->actingAs(User::factory()->create())->post(route('servers.provision', $server))->assertRedirect();

    $task = Task::sole();
    expect($task->name)->toBe('Provision server')
        ->and($task->script)->not->toContain('Removing databases and their data');
});

it('lets only admins wipe and set up a server', function () {
    Queue::fake();
    $server = Server::factory()->create(['name' => 'Contabo', 'status' => ServerStatus::Connecting, 'preflight' => preflightWithSoftware(), 'options' => Provisioner::defaultOptions()]);

    $this->actingAs(User::factory()->member()->create())
        ->post(route('servers.provision', $server), ['fresh' => true, 'confirm_name' => 'Contabo', 'understood' => true])
        ->assertForbidden();

    expect(Task::count())->toBe(0);
});

it('removes the old software again on retry only when the removal had not finished', function (array $steps, bool $fresh) {
    Queue::fake();
    $server = Server::factory()->create(['status' => ServerStatus::Failed, 'options' => Provisioner::defaultOptions()]);
    $failed = Task::factory()->create([
        'server_id' => $server->id,
        'status' => TaskStatus::Failed,
        'meta' => ['kind' => 'provision', 'fresh' => true],
        'steps' => $steps,
    ]);
    $server->update(['provision_task_id' => $failed->id]);

    $this->actingAs(User::factory()->create())->post(route('servers.provision', $server))->assertRedirect();

    expect(Task::latest('id')->first()->meta['fresh'])->toBe($fresh);
})->with([
    'stopped while removing' => [[['name' => 'Removing databases and their data', 'status' => Task::STEP_DONE], ['name' => 'Uninstalling software', 'status' => Task::STEP_FAILED]], true],
    'stopped while installing' => [[...array_map(fn ($s) => ['name' => $s, 'status' => Task::STEP_DONE], Provisioner::REMOVAL_STEPS), ['name' => 'Installing PHP', 'status' => Task::STEP_FAILED]], false],
]);

it('renders a fresh setup as valid bash, and keeps the wipe working', function () {
    $server = Server::factory()->create(['options' => Provisioner::defaultOptions()]);

    foreach ([app(Provisioner::class)->script($server, fresh: true), ServerWiper::script($server)] as $i => $script) {
        $path = tempnam(sys_get_temp_dir(), 'fresh');
        file_put_contents($path, $script->contents);
        exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
        unlink($path);

        expect($code)->toBe(0, "script {$i}: ".implode("\n", $output));
    }

    $wipe = ServerWiper::script($server)->contents;
    expect($wipe)->toContain("Removing the panel's access")
        ->toContain("redis-server|redis-tools)$'")
        ->not->toContain('apache2');
});
