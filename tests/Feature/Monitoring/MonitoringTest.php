<?php

use App\Enums\ServerStatus;
use App\Jobs\CheckSites;
use App\Jobs\MonitorServer;
use App\Models\Alert;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Monitoring\CertificateReader;
use App\Monitoring\MonitorSettings;
use App\Monitoring\ServerMonitor;
use App\Monitoring\SiteMonitor;
use App\Notifications\NotificationSettings;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->server = Server::factory()->create([
        'name' => 'web-1',
        'status' => ServerStatus::Active,
        'software' => ['nginx' => '1.24.0', 'php' => ['8.4' => '8.4.1'], 'mysql' => '8.0.40'],
    ]);
    Http::preventStrayRequests();
});

/**
 * Server details as the stats script prints them.
 */
function statsOutput(float $cpuIdle = 90, int $memoryUsed = 1000, int $diskUsed = 30, array $services = []): string
{
    $lines = [
        'cpus=2', 'load=0.40 0.30 0.20', 'memory_total_mb=4000', "memory_used_mb={$memoryUsed}",
        'disk=/|ext4|100000|'.($diskUsed * 1000),
        "cpu_now=%Cpu(s):  5.0 us,  2.0 sy,  0.0 ni, {$cpuIdle} id,  0.0 wa,  0.0 hi,  0.0 si,  0.0 st",
    ];

    foreach (['nginx' => 'active', 'php8.4-fpm' => 'active', 'mysql' => 'active', 'supervisor' => 'active', ...$services] as $name => $state) {
        $lines[] = "service={$name}|{$state}|running";
    }

    return implode("\n", $lines);
}

it('records a reading each check', function () {
    $this->ssh->queue(statsOutput(cpuIdle: 75, memoryUsed: 2000, diskUsed: 40));

    app(ServerMonitor::class)->check($this->server);

    expect(ServerMetric::sole())->toMatchArray(['cpu' => 25.0, 'memory' => 50.0, 'disk' => 40.0, 'load' => 0.4])
        ->and($this->server->fresh()->last_seen_at)->not->toBeNull()
        ->and(Alert::count())->toBe(0);
});

it('raises a disk alert once, notifies, and resolves it when space is freed', function () {
    (new NotificationSettings(slackUrl: 'https://hooks.slack.com/services/T/B/x'))->save();
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
    $monitor = app(ServerMonitor::class);

    $this->ssh->queue(statsOutput(diskUsed: 95), statsOutput(diskUsed: 96), statsOutput(diskUsed: 50));
    $monitor->check($this->server);
    $monitor->check($this->server);

    $alert = Alert::sole();
    expect($alert)->toMatchArray(['key' => "server:{$this->server->id}:disk", 'severity' => Alert::WARNING, 'server_id' => $this->server->id])
        ->and($alert->message)->toContain('/ is 96% full');
    Http::assertSentCount(1);

    $monitor->check($this->server);

    expect($alert->fresh()->resolved_at)->not->toBeNull();
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => str_contains($request['text'], 'Resolved: The disk is almost full (web-1)'));
});

it('only alerts on memory after several high readings in a row', function () {
    $monitor = app(ServerMonitor::class);
    $this->ssh->queue(statsOutput(memoryUsed: 3900), statsOutput(memoryUsed: 3900));

    $monitor->check($this->server);
    $monitor->check($this->server);
    expect(Alert::count())->toBe(0);

    $this->ssh->queue(statsOutput(memoryUsed: 3950));
    $monitor->check($this->server);

    expect(Alert::sole()->key)->toBe("server:{$this->server->id}:memory");
});

it('alerts when a service the panel installed stops, and not during a task', function () {
    $monitor = app(ServerMonitor::class);
    $task = Task::factory()->create(['server_id' => $this->server->id, 'status' => 'running']);

    $this->ssh->queue(statsOutput(services: ['mysql' => 'failed']));
    $monitor->check($this->server);
    expect(Alert::count())->toBe(0);

    $task->update(['status' => 'succeeded']);
    $this->ssh->queue(statsOutput(services: ['mysql' => 'failed']), statsOutput());
    $monitor->check($this->server);

    expect(Alert::sole())->toMatchArray(['title' => 'mysql is not running', 'severity' => Alert::CRITICAL]);

    $monitor->check($this->server);
    expect(Alert::sole()->resolved_at)->not->toBeNull();
});

it('marks a server unreachable after two failed connections in a row', function () {
    $this->ssh->connectError = new SshException('Connection timed out');
    $monitor = app(ServerMonitor::class);

    $monitor->check($this->server);
    expect(Alert::count())->toBe(0);

    $monitor->check($this->server->fresh());
    expect(Alert::sole())->toMatchArray(['type' => 'unreachable', 'title' => "web-1 can't be reached"]);

    $this->ssh->connectError = null;
    $this->ssh->queue(statsOutput());
    $monitor->check($this->server->fresh());

    expect(Alert::sole()->resolved_at)->not->toBeNull()
        ->and($this->server->fresh()->monitor_failures)->toBe(0);
});

it('does not check a server that is restarting', function () {
    Task::factory()->create(['server_id' => $this->server->id, 'meta' => ['kind' => 'reboot'], 'status' => 'succeeded']);
    $this->ssh->connectError = new SshException('Connection refused');

    app(ServerMonitor::class)->check($this->server);
    app(ServerMonitor::class)->check($this->server);

    expect($this->server->fresh()->monitor_failures)->toBe(0);
});

it('alerts when a site is down twice in a row, and resolves when it answers', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'shop.test']);
    $monitor = app(SiteMonitor::class);

    $status = 502;
    Http::fake(function () use (&$status) {
        return Http::response('page', $status);
    });
    $monitor->checkAll();
    expect($site->fresh())->uptime_status->toBe('down')->uptime_failures->toBe(1)
        ->and(Alert::count())->toBe(0);

    $monitor->checkAll();
    expect(Alert::sole())->toMatchArray(['key' => "site:{$site->id}:down", 'site_id' => $site->id, 'server_id' => $this->server->id])
        ->and(Alert::sole()->message)->toContain('HTTP 502');

    // A page that is not found still means the site answers.
    $status = 404;
    $monitor->checkAll();

    expect($site->fresh()->uptime_status)->toBe('up')
        ->and(Alert::sole()->resolved_at)->not->toBeNull();
});

it('reports a site that does not answer at all', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'gone.test']);
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 15000 milliseconds'));

    app(SiteMonitor::class)->checkAll();

    expect($site->fresh()->uptime_error)->toBe('It did not answer within 15 seconds.');
});

it('warns before a certificate expires', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'secure.test', 'ssl_status' => 'issued']);
    Http::fake(['secure.test*' => Http::response('ok')]);
    $this->app->instance(CertificateReader::class, new class extends CertificateReader
    {
        public function expiresAt(string $host): ?CarbonImmutable
        {
            return now()->addDays(5)->addHour();
        }
    });

    app(SiteMonitor::class)->checkAll();

    expect(Alert::sole())->toMatchArray(['type' => 'ssl', 'severity' => Alert::WARNING, 'title' => 'The certificate for secure.test expires soon'])
        ->and($site->fresh()->ssl_expires_at)->not->toBeNull();

    // The certificate is read again only after a few hours.
    $checked = $site->fresh()->ssl_checked_at;
    $this->travel(1)->hours();
    app(SiteMonitor::class)->checkAll();
    expect($site->fresh()->ssl_checked_at->equalTo($checked))->toBeTrue();
});

it('queues the checks every run and prunes old readings', function () {
    Queue::fake();
    Server::factory()->create(['status' => ServerStatus::Connecting]);
    ServerMetric::create(['server_id' => $this->server->id, 'memory' => 1, 'disk' => 1, 'load' => 0, 'created_at' => now()->subDays(40)]);

    $this->artisan('panel:monitor')->assertSuccessful();

    Queue::assertPushed(MonitorServer::class, 1);
    Queue::assertPushed(CheckSites::class);
    expect(ServerMetric::count())->toBe(0);
});

it('checks nothing while monitoring is off', function () {
    Queue::fake();
    MonitorSettings::save(['enabled' => false]);

    $this->artisan('panel:monitor')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('serves readings for the charts, averaged over longer ranges', function () {
    $this->actingAs(User::factory()->member()->create());
    foreach ([10, 20, 40] as $minutesAgo) {
        ServerMetric::create(['server_id' => $this->server->id, 'cpu' => $minutesAgo, 'memory' => 50, 'disk' => $minutesAgo, 'load' => 1, 'created_at' => now()->subMinutes($minutesAgo)]);
    }
    ServerMetric::create(['server_id' => $this->server->id, 'cpu' => 99, 'memory' => 99, 'disk' => 99, 'load' => 9, 'created_at' => now()->subDays(2)]);

    $day = $this->getJson(route('servers.metrics', [$this->server, 'range' => '24h']))->assertOk();
    expect($day->json('points'))->toHaveCount(3)
        ->and($day->json('points.0.cpu'))->toEqual(40)
        ->and($day->json('thresholds'))->toBe(['disk' => 90, 'memory' => 90, 'cpu' => 90]);

    $week = $this->getJson(route('servers.metrics', [$this->server, 'range' => '7d']))->assertOk();
    expect(count($week->json('points')))->toBeLessThanOrEqual(3);
});

it('lists open and resolved alerts', function () {
    $this->actingAs(User::factory()->member()->create());
    Alert::create(['key' => 'a', 'type' => 'disk', 'severity' => 'warning', 'server_id' => $this->server->id, 'title' => 'Disk', 'message' => 'm', 'opened_at' => now(), 'last_seen_at' => now()]);
    Alert::create(['key' => 'b', 'type' => 'disk', 'severity' => 'critical', 'server_id' => $this->server->id, 'title' => 'Down', 'message' => 'm', 'opened_at' => now(), 'last_seen_at' => now()]);
    Alert::create(['key' => 'c', 'type' => 'disk', 'severity' => 'warning', 'server_id' => $this->server->id, 'title' => 'Old', 'message' => 'm', 'opened_at' => now()->subDay(), 'last_seen_at' => now(), 'resolved_at' => now()]);

    $this->get(route('alerts.index'))->assertInertia(fn (Assert $page) => $page
        ->component('alerts/index')
        ->where('open.0.title', 'Down')
        ->has('open', 2)
        ->has('resolved', 1)
        ->where('openAlerts', 2));
});

it('saves monitoring settings for admins only', function () {
    $this->actingAs(User::factory()->member()->create());
    $this->get(route('monitoring.edit'))->assertForbidden();

    $this->actingAs(User::factory()->create());
    $this->put(route('monitoring.update'), [
        'enabled' => true, 'notify' => false, 'disk' => 85, 'memory' => 95, 'cpu' => 80, 'ssl_days' => 10,
    ])->assertRedirect();

    expect(MonitorSettings::all())->toBe([
        'enabled' => true, 'disk' => 85, 'memory' => 95, 'cpu' => 80, 'ssl_days' => 10, 'notify' => false,
    ]);
});

it('does not notify when alerts are kept to the panel', function () {
    (new NotificationSettings(slackUrl: 'https://hooks.slack.com/services/T/B/x'))->save();
    MonitorSettings::save(['notify' => false]);
    $this->ssh->queue(statsOutput(diskUsed: 99));

    app(ServerMonitor::class)->check($this->server);

    expect(Alert::sole()->severity)->toBe(Alert::CRITICAL);
    Http::assertNothingSent();
});
