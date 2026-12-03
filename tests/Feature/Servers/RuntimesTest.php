<?php

use App\Enums\ServerStatus;
use App\Enums\SiteType;
use App\Enums\TaskStatus;
use App\Jobs\RunTask;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Servers\Runtimes;
use App\Sites\Dns;
use App\Sites\SiteScripts;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->app->instance(Dns::class, new class extends Dns
    {
        public function addresses(string $domain): array
        {
            return [];
        }
    });
    $this->actingAs(User::factory()->create());
    $this->server = Server::factory()->create([
        'status' => ServerStatus::Active,
        'software' => [
            'nginx' => '1.24.0',
            'php' => ['8.4' => '8.4.28', '8.5' => '8.5.13'],
            'node' => '24.11.0',
            'node_versions' => ['22' => '22.21.1', '24' => '24.11.0'],
            'defaults' => ['php' => '8.5', 'node' => '24'],
        ],
    ]);
});

function runtimeRow(array $rows, string $version): array
{
    return collect($rows)->firstWhere('version', $version);
}

it('lists every version with what is installed, the default and the sites using it', function () {
    Site::factory()->for($this->server)->create(['php_version' => '8.4']);
    Site::factory()->for($this->server)->create(['type' => SiteType::Node, 'php_version' => null, 'node_version' => '22']);
    Site::factory()->for($this->server)->create(['type' => SiteType::Node, 'php_version' => null, 'node_version' => null]);

    $overview = app(Runtimes::class)->overview($this->server);

    expect(array_column($overview['php'], 'version'))->toBe(array_reverse(array_keys(Runtimes::PHP_VERSIONS)))
        ->and(runtimeRow($overview['php'], '8.5'))->toMatchArray(['installed' => '8.5.13', 'default' => true, 'sites' => 0])
        ->and(runtimeRow($overview['php'], '8.4'))->toMatchArray(['installed' => '8.4.28', 'default' => false, 'sites' => 1])
        ->and(runtimeRow($overview['php'], '7.4'))->toMatchArray(['installed' => null, 'end_of_life' => true])
        ->and(runtimeRow($overview['node'], '22'))->toMatchArray(['installed' => '22.21.1', 'sites' => 1])
        // A Node.js site without a version of its own runs the default.
        ->and(runtimeRow($overview['node'], '24'))->toMatchArray(['default' => true, 'sites' => 1])
        ->and(runtimeRow($overview['node'], '26'))->toMatchArray(['installed' => null, 'pending' => null]);
});

it('reads the one Node.js version of a server set up before several were possible', function () {
    $server = Server::factory()->create(['software' => ['php' => ['8.4' => '8.4.28'], 'node' => '26.13.1']]);

    expect($server->nodeVersions())->toBe(['26'])
        ->and($server->defaultNodeVersion())->toBe('26')
        ->and($server->defaultPhpVersion())->toBe('8.4');
});

it('installs a PHP version without changing the default', function () {
    Queue::fake();

    $this->post(route('servers.runtimes.update', $this->server), ['runtime' => 'php', 'action' => 'install', 'version' => '8.3'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $task = Task::sole();
    expect($task->name)->toBe('Install PHP 8.3')
        ->and($task->meta)->toMatchArray(['kind' => 'runtime', 'runtime' => 'php', 'action' => 'install', 'version' => '8.3'])
        ->and($task->script)->toContain("PHP_VERSION='8.3'")
        ->and($task->script)->toContain('update-alternatives --set php "$previous"')
        ->and($task->script)->toContain('::fact:: runtimes=listed')
        ->and(array_column($task->steps, 'name'))->toBe(['Adding the PHP package source', 'Installing PHP 8.3', 'Listing the installed versions']);
    Queue::assertPushed(RunTask::class);

    // The row shows the install under way, and other changes wait for it.
    expect(runtimeRow(app(Runtimes::class)->overview($this->server)['php'], '8.3')['pending'])->toBe('install');
    $this->post(route('servers.runtimes.update', $this->server), ['runtime' => 'node', 'action' => 'install', 'version' => '26'])
        ->assertSessionHasErrors(['version' => 'Wait until "Install PHP 8.3" has finished.']);
});

it('installs Node.js from nodejs.org after checking its checksum', function () {
    Queue::fake();

    $this->post(route('servers.runtimes.update', $this->server), ['runtime' => 'node', 'action' => 'install', 'version' => '26'])
        ->assertSessionHasNoErrors();

    expect(Task::sole()->script)
        ->toContain("NODE_MAJOR='26'")
        ->toContain('https://nodejs.org/dist/latest-v${major}.x')
        ->toContain('sha256sum')
        ->toContain('NODE_ROOT=/opt/panel/node');
});

it('makes a version the default and removes one', function (string $runtime, string $action, string $version, string $name, string $contains) {
    Queue::fake();

    $this->post(route('servers.runtimes.update', $this->server), compact('runtime', 'action', 'version'))->assertSessionHasNoErrors();

    expect(Task::sole()->name)->toBe($name)
        ->and(Task::sole()->script)->toContain($contains);
})->with([
    'PHP default' => ['php', 'default', '8.4', 'Make PHP 8.4 the default', 'update-alternatives --set php "/usr/bin/php$PHP_VERSION"'],
    'PHP removal' => ['php', 'remove', '8.4', 'Remove PHP 8.4', 'purge $packages'],
    'Node.js default' => ['node', 'default', '22', 'Make Node.js 22 the default', 'link_default_node "$NODE_MAJOR"'],
    'Node.js removal' => ['node', 'remove', '22', 'Remove Node.js 22', 'rm -rf "${NODE_ROOT:?}/$NODE_MAJOR"'],
]);

it('refuses changes that would break the server or its sites', function (array $input, string $message) {
    Site::factory()->for($this->server)->create(['php_version' => '8.4']);

    $this->post(route('servers.runtimes.update', $this->server), $input)
        ->assertSessionHasErrors(['version' => $message]);

    expect(Task::count())->toBe(0);
})->with([
    'installing twice' => [['runtime' => 'php', 'action' => 'install', 'version' => '8.5'], 'PHP 8.5 is already installed.'],
    'a version not offered' => [['runtime' => 'node', 'action' => 'install', 'version' => '19'], "Node.js 19 isn't offered."],
    'removing the default' => [['runtime' => 'node', 'action' => 'remove', 'version' => '24'], 'Node.js 24 is the default. Make another version the default first.'],
    'removing one in use' => [['runtime' => 'php', 'action' => 'remove', 'version' => '8.4'], '1 site uses PHP 8.4. Move it to another version first.'],
    'removing one not installed' => [['runtime' => 'php', 'action' => 'remove', 'version' => '7.4'], "PHP 7.4 isn't installed."],
    'the default again' => [['runtime' => 'php', 'action' => 'default', 'version' => '8.5'], 'PHP 8.5 is already the default.'],
]);

it('rejects unknown runtimes and odd version strings', function (array $input, string $field) {
    $this->post(route('servers.runtimes.update', $this->server), $input)->assertSessionHasErrors($field);
})->with([
    [['runtime' => 'ruby', 'action' => 'install', 'version' => '3.3'], 'runtime'],
    [['runtime' => 'php', 'action' => 'upgrade', 'version' => '8.3'], 'action'],
    [['runtime' => 'php', 'action' => 'install', 'version' => "8.3'; rm -rf /"], 'version'],
]);

it('keeps runtime changes for owners and admins', function () {
    $this->actingAs(User::factory()->member()->create());

    $this->post(route('servers.runtimes.update', $this->server), ['runtime' => 'php', 'action' => 'install', 'version' => '8.3'])->assertForbidden();
});

it('records the versions the server lists when the change is done', function () {
    $this->ssh->queue(implode("\n", [
        '::step:: Installing PHP 8.3',
        '::fact:: php.8.3=8.3.29',
        '::fact:: php.8.4=8.4.28',
        '::fact:: php.8.5=8.5.13',
        '::fact:: php_default=8.5',
        '::fact:: node.22=22.21.1',
        '::fact:: node.24=24.11.0',
        '::fact:: node=24.11.0',
        '::fact:: node_default=24',
        '::fact:: runtimes=listed',
    ]));

    app(Runtimes::class)->queue($this->server, 'php', 'install', '8.3');

    $server = $this->server->fresh();
    expect(Task::sole()->status)->toBe(TaskStatus::Succeeded)
        ->and($server->phpVersions())->toBe(['8.3', '8.4', '8.5'])
        ->and($server->nodeVersions())->toBe(['22', '24'])
        ->and($server->defaultPhpVersion())->toBe('8.5')
        ->and($server->software['nginx'])->toBe('1.24.0')
        ->and($server->restartableServices())->toContain('php8.3-fpm');
});

it('leaves the record alone when the change stopped before listing the versions', function () {
    $this->ssh->queue("::step:: Installing PHP 8.3\nE: Unable to locate package\n");

    app(Runtimes::class)->queue($this->server, 'php', 'install', '8.3');

    expect($this->server->fresh()->phpVersions())->toBe(['8.4', '8.5']);
});

it('renders every runtime script as valid bash', function (string $runtime, string $action) {
    $script = Script::render("scripts.runtimes.{$runtime}", [
        'action' => $action,
        'version' => $runtime === 'php' ? '8.3' : '22',
        'nodeRoot' => Script::raw(Runtimes::NODE_ROOT),
    ]);

    $path = tempnam(sys_get_temp_dir(), 'runtime');
    file_put_contents($path, $script->contents);
    exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code)->toBe(0, implode("\n", $output));
})->with([
    ['php', 'install'], ['php', 'remove'], ['php', 'default'],
    ['node', 'install'], ['node', 'remove'], ['node', 'default'],
]);

it('creates a Node.js site on the chosen version', function () {
    Queue::fake();

    $this->post(route('sites.store'), [
        'server_id' => $this->server->id, 'type' => 'node', 'domain' => 'api.example.com',
        'repository' => 'acme/api', 'branch' => 'main', 'node_version' => '22',
    ])->assertSessionHasNoErrors();

    $site = Site::sole();
    $script = Task::find($site->setup_task_id)->script;
    expect($site->node_version)->toBe('22')
        ->and($script)->toContain("bin=\"$(node_dir '22')\"")
        ->and($script)->toContain('link_site_node')
        ->and($script)->toContain('ExecStart=$SITE_BIN/npm start');
});

it('refuses a Node.js version the server does not have', function () {
    $this->post(route('sites.store'), [
        'server_id' => $this->server->id, 'type' => 'node', 'domain' => 'api.example.com',
        'repository' => 'acme/api', 'branch' => 'main', 'node_version' => '20',
    ])->assertSessionHasErrors(['node_version' => 'That Node.js version is not installed on the chosen server.']);
});

it('sets a Node.js site up again on a new version', function () {
    Queue::fake();
    $site = Site::factory()->for($this->server)->create([
        'type' => SiteType::Node, 'php_version' => null, 'node_version' => '24', 'node_port' => 3001, 'web_directory' => '',
    ]);

    $this->put(route('sites.settings', $site), [
        'branch' => 'main', 'auto_deploy' => false, 'deploy_script' => 'npm ci', 'aliases' => [], 'node_version' => '22',
    ])->assertSessionHasNoErrors();

    expect($site->fresh()->node_version)->toBe('22')
        ->and(Task::query()->latest('id')->first()->script)->toContain("node_dir '22'");
});

it('links the Node.js version into every deploy', function () {
    $site = Site::factory()->for($this->server)->create([
        'type' => SiteType::Node, 'php_version' => null, 'node_version' => '22', 'node_port' => 3001, 'web_directory' => '',
    ]);
    $deployment = Deployment::factory()->for($site)->create();

    $script = SiteScripts::deploy($site, $deployment, null)->contents;

    expect($script)->toContain("node_dir '22'")
        ->and(substr_count($script, "\nlink_site_node\n"))->toBe(1);
});
