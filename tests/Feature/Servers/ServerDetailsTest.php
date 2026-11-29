<?php

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Servers\ServerStats;
use App\Servers\StorageManager;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->actingAs(User::factory()->create());
    $this->server = Server::factory()->create(['status' => ServerStatus::Active]);
});

/**
 * A command as the server's bash -c runs it: the panel sends each one wrapped in single quotes.
 */
function serverCommand(string $command): string
{
    return str_replace("'\\''", "'", $command);
}

it('reads system details, disks, services, ports and processes', function () {
    $this->ssh->queue(implode("\n", [
        'cpus=8', 'load=0.50 0.39 0.31', 'memory_total_mb=24026', 'memory_used_mb=1367', 'swap_total_mb=2048', 'swap_used_mb=12',
        'disk_total_gb=289.9', 'disk_used_gb=4.5', 'uptime_seconds=77804',
        'disk=/|ext4|311227166720|4806029312', 'disk=/boot|ext4|1036431360|157601792', 'disk=broken',
        'os=Ubuntu 26.04.1 LTS', 'hostname=vmi1.example.net', 'kernel=7.0.0-38-generic', 'arch=x86_64', 'virtualization=kvm',
        'cpu_model=AMD EPYC Processor', 'timezone=UTC', 'updates=3', 'security_updates=1', 'reboot_required=1', 'firewall=active',
        'service=nginx|active|running', 'service=mysql|failed|failed',
        'port=0.0.0.0:80|nginx', 'port=127.0.0.1:3306|mysqld', 'port=[::1]:6379|redis-server', 'port=127.0.0.53%lo:53|systemd-resolve',
        'process=84311|mysql|2.2|2.1|531456|mysqld',
        'noise without equals',
    ]));

    $stats = app(ServerStats::class)->refresh($this->server);

    expect($stats)->toMatchArray([
        'cpus' => 8, 'swap_total_mb' => 2048, 'os' => 'Ubuntu 26.04.1 LTS', 'virtualization' => 'kvm',
        'updates' => 3, 'security_updates' => 1, 'reboot_required' => true, 'firewall' => 'active',
    ])
        ->and($stats['disks'])->toBe([
            ['mount' => '/', 'type' => 'ext4', 'total_bytes' => 311227166720, 'used_bytes' => 4806029312],
            ['mount' => '/boot', 'type' => 'ext4', 'total_bytes' => 1036431360, 'used_bytes' => 157601792],
        ])
        ->and($stats['services'][1])->toBe(['name' => 'mysql', 'active' => 'failed', 'state' => 'failed'])
        ->and(array_column($stats['ports'], 'public'))->toBe([true, false, false, false])
        ->and($stats['processes'][0])->toMatchArray(['command' => 'mysqld', 'rss_mb' => 519])
        ->and($this->server->fresh()->stats['os'])->toBe('Ubuntu 26.04.1 LTS');

    // The output is gathered on the server and sent back in one piece.
    expect(serverCommand($this->ssh->commands[0]))->toStartWith("bash -c 'out=$( { export LC_ALL=C\necho \"cpus=$(nproc)\"");
});

it('treats details a system does not report as unknown', function () {
    $stats = ServerStats::parse("cpus=2\nvirtualization=none\n");

    expect($stats)->toMatchArray(['updates' => null, 'virtualization' => null, 'os' => null, 'reboot_required' => false, 'disks' => []]);
});

it('scans storage: disks, folders, large files and clean-ups', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id, 'system_user' => 'shop', 'domain' => 'shop.test']);
    $this->ssh->queue(implode("\n", [
        "disk=/\text4\t311227166720\t4806029312",
        "folder=296605974\t/home/shop",
        "folder=2706160039\t/usr",
        "file=228662552\t1794518774.0000000000\t/root/.warp/remote-server/oz",
        "file=30000000\t1794518774.5\t/home/shop/shop.test/shared/database.sqlite",
        "file=20000000\t1794518774.5\t/var/log/nginx/shop.test.access.log",
        "file=10\tbad line",
        "clean=apt\t585642585",
        "clean=journal\t41943040",
    ]));

    $response = $this->getJson(route('servers.storage', $this->server))->assertOk();

    expect($response->json('folders.0.path'))->toBe('/usr')
        ->and($response->json('files'))->toHaveCount(3)
        ->and($response->json('files.0'))->toMatchArray(['path' => '/root/.warp/remote-server/oz', 'bytes' => 228662552, 'protected' => null, 'log' => false])
        ->and($response->json('files.1.protected'))->toBe('a database file')
        ->and($response->json('files.2.log'))->toBeTrue()
        ->and($response->json('cleanups.0'))->toMatchArray(['key' => 'apt', 'bytes' => 585642585])
        ->and($response->json('cleanups.3'))->toMatchArray(['key' => 'package-caches', 'bytes' => 0])
        ->and($response->json('site_users'))->toBe(['shop' => 'shop.test']);

    // Large files are only looked for in folders where removing them is safe.
    $command = serverCommand($this->ssh->commands[0]);
    expect($command)->toContain('for root in /home /root /var/log /var/cache /var/backups /tmp /var/tmp /srv /opt /var/www; do')
        ->and($command)->toContain('| sort -rn | head -n 60 | sed ');
});

it('deletes or empties a file, records it as a task, and reports the space freed', function () {
    $this->ssh->queue("freed=228662552\n");

    $this->postJson(route('servers.storage.remove', $this->server), ['path' => '/root/.warp/remote-server/oz'])
        ->assertOk()
        ->assertJson(['freed_bytes' => 228662552]);

    $task = Task::sole();
    expect($task->name)->toBe('Delete /root/.warp/remote-server/oz')
        ->and($task->status)->toBe(TaskStatus::Succeeded)
        ->and($task->meta)->toBe(['kind' => 'storage-file'])
        ->and($task->script)->toContain("path='/root/.warp/remote-server/oz'")
        ->and($task->script)->toContain('[ "$(realpath -e -- "$path")" = "$path" ]')
        ->and($task->script)->toContain("rm -f -- '/root/.warp/remote-server/oz'");

    $this->ssh->queue("freed=5000\n");
    $this->postJson(route('servers.storage.remove', $this->server), ['path' => '/var/log/syslog', 'empty' => true])->assertOk();
    expect(Task::latest('id')->first()->script)->toContain(": > '/var/log/syslog'");
});

it('passes on what the server said when it refuses a removal', function () {
    $this->ssh->queued = [["The path goes through a symbolic link, so it was left alone.\n", 4]];

    $this->postJson(route('servers.storage.remove', $this->server), ['path' => '/tmp/link/file'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'The path goes through a symbolic link, so it was left alone.');
    expect(Task::sole()->status)->toBe(TaskStatus::Failed);
});

it('refuses paths outside the removable folders, protected files, and odd paths', function (string $path, bool $empty, string $message) {
    $this->postJson(route('servers.storage.remove', $this->server), ['path' => $path, 'empty' => $empty])
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $m) => str_contains($m, $message));

    expect($this->ssh->commands)->toBe([])->and(Task::count())->toBe(0);
})->with([
    'system file' => ['/etc/passwd', false, 'Files can only be removed from'],
    'database data' => ['/var/lib/mysql/ibdata1', false, 'Files can only be removed from'],
    'swap file' => ['/swapfile', false, 'Files can only be removed from'],
    'a root itself' => ['/home', false, 'Files can only be removed from'],
    'climbing out' => ['/home/shop/../../etc/shadow', false, 'Give the full path'],
    'relative' => ['home/shop/file', false, 'Give the full path'],
    'trailing slash' => ['/home/shop/', false, 'Give the full path'],
    'new line' => ["/tmp/a\n/etc/passwd", false, 'Give the full path'],
    'site env' => ['/home/shop/shop.test/shared/.env', false, 'environment file'],
    'sqlite' => ['/home/shop/shop.test/shared/database.sqlite', false, 'database file'],
    'ssh key' => ['/root/.ssh/id_ed25519', false, 'SSH keys'],
    'empty a non-log' => ['/root/backup.tar.gz', true, 'Only log files can be emptied'],
]);

it('runs a ready-made clean-up and records it', function () {
    $this->ssh->queue("Removed the downloaded packages.\n");

    $this->postJson(route('servers.storage.clean', $this->server), ['cleanup' => 'apt'])
        ->assertOk()
        ->assertJson(['output' => 'Removed the downloaded packages.']);

    expect(Task::sole()->name)->toBe('Clean up: Downloaded update packages')
        ->and(serverCommand($this->ssh->commands[0]))->toContain('apt-get clean');

    $this->postJson(route('servers.storage.clean', $this->server), ['cleanup' => 'rm -rf /'])->assertStatus(422);
});

it('only works on a ready server, and reports connection errors', function () {
    $this->ssh->connectError = SshException::unreachable('10.0.0.1', 22, 'timed out');
    $this->getJson(route('servers.storage', $this->server))->assertStatus(502);

    $this->server->update(['status' => ServerStatus::Provisioning]);
    $this->getJson(route('servers.storage', $this->server))->assertStatus(409);
    $this->postJson(route('servers.storage.remove', $this->server), ['path' => '/tmp/x'])->assertStatus(409);
});

it('keeps logs emptyable and only logs', function () {
    expect(StorageManager::canEmpty('/var/log/syslog'))->toBeTrue()
        ->and(StorageManager::canEmpty('/home/shop/shop.test/shared/storage/logs/laravel-2026-11-28'))->toBeTrue()
        ->and(StorageManager::canEmpty('/home/shop/app.log'))->toBeTrue()
        ->and(StorageManager::canEmpty('/home/shop/archive.zip'))->toBeFalse();
});

it('reads CPU use right now, and the processes using it with their full user names', function () {
    $stats = ServerStats::parse(implode("\n", [
        'cpus=4',
        'cpu_now=%Cpu(s):  12.5 us,  3.0 sy,  0.5 ni, 70.0 id,  4.0 wa,  0.0 hi,  0.5 si,  9.5 st ',
        'cpu_process=46695|laraveldemotest|95.0|0.3|43008|php artisan queue:work',
        'cpu_process=84311|mysql|12.0|2.1|1.2g|mysqld',
        'cpu_process=1|root|1.0|0.1|512.5m|systemd',
    ]));

    expect($stats['cpu'])->toBe(['busy' => 30.0, 'user' => 13.0, 'system' => 3.5, 'iowait' => 4.0, 'steal' => 9.5])
        ->and($stats['cpu_processes'][0])->toBe(['pid' => 46695, 'user' => 'laraveldemotest', 'cpu' => 95.0, 'memory' => 0.3, 'rss_mb' => 42, 'command' => 'php artisan queue:work'])
        ->and(array_column($stats['cpu_processes'], 'rss_mb'))->toBe([42, 1229, 513])
        ->and(ServerStats::parse("cpu_now=\n")['cpu'])->toBeNull();
});

it('restarts the server once its name is typed, as a task that schedules the reboot', function () {
    Queue::fake();

    $this->post(route('servers.restart', $this->server), ['confirm_name' => $this->server->name])->assertRedirect();

    $task = Task::sole();
    expect($task->meta)->toBe(['kind' => 'reboot'])
        ->and($task->lock_key)->toBe($this->server->lockKey())
        ->and($task->script)->toContain("systemd-run --on-active='5' --description=\"Restart requested from the panel\" /bin/systemctl reboot")
        ->and($task->steps)->toBe([['name' => 'Scheduling the restart', 'status' => 'pending']]);

    $task->forceFill(['status' => TaskStatus::Succeeded, 'finished_at' => now()])->save();
    $this->get(route('servers.show', $this->server))->assertInertia(fn (Assert $page) => $page
        ->where('restart.task_id', $task->id)
        ->where('restart.status', 'succeeded')
        ->where('restart.at', $task->fresh()->finished_at->addSeconds(5)->toIso8601String()));
});

it('needs the name, and waits for running work such as a deploy before restarting', function () {
    Queue::fake();

    $this->post(route('servers.restart', $this->server), ['confirm_name' => 'wrong'])->assertSessionHasErrors('confirm_name');

    // A deploy uses its site's lock, not the server's, so every task on the server counts.
    Task::factory()->create(['server_id' => $this->server->id, 'name' => 'Deploy shop.test', 'status' => TaskStatus::Running, 'lock_key' => 'site:1']);
    $this->post(route('servers.restart', $this->server), ['confirm_name' => $this->server->name])
        ->assertSessionHasErrors(['confirm_name' => 'Wait until "Deploy shop.test" has finished, then restart.']);

    expect(Task::where('meta->kind', 'reboot')->count())->toBe(0);

    $this->server->update(['status' => ServerStatus::Provisioning]);
    $this->post(route('servers.restart', $this->server), ['confirm_name' => $this->server->name])->assertStatus(409);
});

it('forgets a restart after half an hour', function () {
    Task::factory()->create(['server_id' => $this->server->id, 'meta' => ['kind' => 'reboot'], 'created_at' => now()->subMinutes(31)]);

    expect($this->server->recentRestart())->toBeNull();
});

it('checks quietly while waiting for a restarted server to answer', function () {
    $this->ssh->connectError = SshException::unreachable('10.0.0.1', 22, 'Connection refused');

    $this->post(route('servers.stats', $this->server), ['quiet' => true])->assertRedirect()->assertSessionMissing('inertia.flash_data');
    expect(session('inertia.flash_data.toast') ?? null)->toBeNull();
});

it('only offers to clean the journal beyond the 100 MB it keeps', function () {
    expect(StorageManager::CLEANUPS['journal']['measure'])->toContain('$1 - 104857600');
});
