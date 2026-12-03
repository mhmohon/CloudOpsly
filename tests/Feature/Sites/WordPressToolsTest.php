<?php

use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Sites\WordPress\WordPressDoctor;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->actingAs(User::factory()->create());
});

function wordpressSite(array $attributes = []): Site
{
    return Site::factory()->create([
        'type' => SiteType::WordPress,
        'status' => SiteStatus::Active,
        'domain' => 'blog.example.com',
        'system_user' => 'blog',
        'php_version' => '8.3',
        ...$attributes,
    ]);
}

function statusOutput(array $overrides = []): string
{
    $values = [
        'installed' => 'yes',
        'version' => '6.6.1',
        'core_updates' => '[{"version":"6.7","update_type":"minor","package_url":"x"}]',
        'plugins' => json_encode([
            ['name' => 'akismet', 'title' => 'Akismet', 'status' => 'active', 'version' => '5.0', 'update' => 'available', 'update_version' => '5.3'],
            ['name' => 'hello', 'title' => 'Hello Dolly', 'status' => 'inactive', 'version' => '1.7', 'update' => 'none', 'update_version' => ''],
        ]),
        'themes' => '[]',
        'debug' => 'false',
        'safe_mode' => 'null',
        'maintenance' => 'no',
        'object_cache' => 'no',
        'foreign_files' => '0',
        'http' => '200',
        'fatal' => '',
        ...$overrides,
    ];

    return implode("\n", array_map(fn ($k, $v) => "::{$k}:: {$v}", array_keys($values), $values))."\n";
}

it('reads a WordPress site and names what needs fixing', function () {
    $site = wordpressSite();
    $this->ssh->respond('wp --path', statusOutput(['foreign_files' => '12', 'maintenance' => 'yes']));

    $response = $this->getJson(route('sites.wordpress.status', $site))->assertOk();

    expect($response->json('version'))->toBe('6.6.1')
        ->and($response->json('core_update'))->toBe('6.7')
        ->and($response->json('plugins.0'))->toMatchArray(['name' => 'akismet', 'update' => true, 'update_version' => '5.3'])
        ->and(array_column($response->json('issues'), 'id'))->toBe(['maintenance', 'permissions', 'core-update', 'plugin-updates'])
        ->and($response->json('issues.0.fix'))->toBe('maintenance')
        // Inspection loads no plugins, so a broken one cannot stop it.
        ->and($this->ssh->ranCommandContaining('--skip-plugins --skip-themes'))->toBeTrue();
});

it('blames the plugin a fatal error came from when the site is down', function () {
    $site = wordpressSite();
    $fatal = '[03-Dec-2026 10:00:00 UTC] PHP Fatal error:  Uncaught Error: Call to undefined function foo() in /home/blog/blog.example.com/public/wp-content/plugins/broken-seo/main.php:12';

    $state = WordPressDoctor::parse($site, statusOutput(['http' => '500', 'fatal' => $fatal, 'core_updates' => '', 'plugins' => '[]']));
    $issues = WordPressDoctor::issues($site, $state);

    expect($issues[0])->toMatchArray(['id' => 'down', 'severity' => 'critical', 'plugin' => 'broken-seo', 'fix' => null])
        ->and($issues[0]['detail'])->toContain('Call to undefined function foo()');
});

it('offers safe mode when the site is down for an unknown reason', function () {
    $site = wordpressSite();

    $issues = WordPressDoctor::issues($site, WordPressDoctor::parse($site, statusOutput(['http' => '502', 'core_updates' => '', 'plugins' => '[]'])));

    expect($issues)->toHaveCount(1)
        ->and($issues[0])->toMatchArray(['id' => 'down', 'fix' => 'safe-mode']);
});

it('runs chosen fixes in a safe order as one task, backing up before updates', function () {
    $site = wordpressSite();

    $this->post(route('sites.wordpress.fix', $site), [
        'fixes' => ['update-plugins', 'cache', 'maintenance'],
        'deactivate' => ['broken-seo'],
    ])->assertRedirect();

    $task = Task::sole();
    expect($task->lock_key)->toBe($site->lockKey())
        ->and($task->meta)->toMatchArray(['kind' => 'wordpress', 'site_id' => $site->id, 'fixes' => ['maintenance', 'cache', 'update-plugins']])
        ->and(array_column($task->steps, 'name'))->toBe([
            'Turning off broken-seo',
            'Backing up the database',
            'Ending maintenance mode',
            'Clearing caches',
            'Updating plugins',
            'Checking the site',
        ])
        ->and($task->script)->toContain('wpq plugin deactivate broken-seo')
        ->and($task->script)->toContain('systemctl reload php');
});

it('runs a health check that changes nothing', function () {
    $site = wordpressSite();

    $this->post(route('sites.wordpress.fix', $site), ['fixes' => ['health-check']])->assertRedirect();

    $task = Task::sole();
    expect($task->name)->toBe('WordPress health check on blog.example.com')
        ->and($task->script)->not->toContain('chown')
        ->and($task->script)->not->toContain('deactivate');
});

it('refuses unknown fixes, unsafe plugin names and contradictory debug fixes', function () {
    $site = wordpressSite();

    $this->post(route('sites.wordpress.fix', $site), ['fixes' => ['rm-rf']])->assertSessionHasErrors('fixes.0');
    $this->post(route('sites.wordpress.fix', $site), ['deactivate' => ['x; rm -rf /']])->assertSessionHasErrors('deactivate.0');
    $this->post(route('sites.wordpress.fix', $site), ['fixes' => ['debug-on', 'debug-off']])->assertStatus(422);
    $this->post(route('sites.wordpress.fix', $site), [])->assertStatus(422);

    expect(Task::count())->toBe(0);
});

it('turns a single plugin on, off or updates it', function () {
    $site = wordpressSite();

    $this->post(route('sites.wordpress.plugins', $site), ['plugin' => 'akismet', 'action' => 'update'])->assertRedirect();

    $task = Task::sole();
    expect(array_column($task->steps, 'name'))->toBe(['Backing up the database', 'Updating akismet', 'Checking the site'])
        ->and($task->meta)->toMatchArray(['plugin' => 'akismet', 'action' => 'update']);
});

it('keeps WordPress tools to active WordPress sites', function () {
    $laravel = Site::factory()->create(['type' => SiteType::Laravel, 'status' => SiteStatus::Active]);
    $creating = wordpressSite(['domain' => 'new.example.com', 'system_user' => 'newsite', 'status' => SiteStatus::Creating]);

    $this->getJson(route('sites.wordpress.status', $laravel))->assertNotFound();
    $this->post(route('sites.wordpress.fix', $laravel), ['fixes' => ['cache']])->assertNotFound();
    $this->post(route('sites.wordpress.fix', $creating), ['fixes' => ['cache']])->assertStatus(409);
});

it('lists the fixes and the newest fix run on the site page', function () {
    $site = wordpressSite();
    $this->post(route('sites.wordpress.fix', $site), ['fixes' => ['cache']]);

    $this->get(route('sites.show', $site))->assertInertia(fn (Assert $page) => $page
        ->has('wordpressFixes', 13)
        ->where('wordpressTask.name', 'WordPress: Clear caches on blog.example.com')
        ->has('wordpressTasks', 1)
        ->where('deploymentsTotal', 0));
});

it('serves a task log as JSON', function () {
    $task = Task::factory()->create(['output' => "::step:: One\nhello"]);

    $this->getJson(route('tasks.log', $task))->assertOk()->assertJson(['id' => $task->id, 'output' => "::step:: One\nhello"]);
});
