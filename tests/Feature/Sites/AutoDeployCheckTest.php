<?php

use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\Jobs\CheckAutoDeploy;
use App\Jobs\WatchPushes;
use App\Models\Alert;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Monitoring\MissedPushes;
use App\Sites\AutoDeployCheck;
use App\Sites\SiteSetupFinished;
use App\Ssh\SshConnector;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->app->instance(SshConnector::class, new FakeSshConnector);
    config(['app.url' => 'https://panel.test']);
});

function checkApp(): GithubApp
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);

    return GithubApp::create([
        'app_id' => 123, 'slug' => 'cloud-panel', 'name' => 'Cloud Panel', 'client_id' => 'Iv23abc',
        'client_secret' => 'secret', 'private_key' => $pem, 'webhook_secret' => 'whsec',
        'owner_login' => 'acme', 'html_url' => 'https://github.com/apps/cloud-panel',
    ]);
}

function checkSite(array $attributes = []): Site
{
    $installation = GithubInstallation::create(['installation_id' => 77, 'account_login' => 'acme', 'account_type' => 'Organization']);

    return Site::factory()->create(['repository' => 'acme/shop', 'branch' => 'main', 'github_installation_id' => $installation->id, ...$attributes]);
}

/**
 * GitHub as it answers when everything is set up, with $overrides replacing some answers.
 *
 * @param  array<string, mixed>  $overrides
 */
function fakeGitHub(array $overrides = []): void
{
    // Same keys replace the defaults in place, so the order the patterns are matched in stays.
    Http::fake([
        'api.github.com/app/hook/config' => Http::response(['url' => 'https://panel.test/webhooks/github', 'content_type' => 'json']),
        'api.github.com/app/hook/deliveries*' => Http::response([
            ['event' => 'push', 'status' => 'OK', 'status_code' => 202, 'delivered_at' => now()->subHour()->toIso8601String()],
        ]),
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_x']),
        'api.github.com/app' => Http::response(['id' => 123, 'events' => ['push', 'check_suite']]),
        'api.github.com/repos/acme/shop/commits/*' => Http::response(['sha' => str_repeat('a', 40), 'commit' => ['message' => 'Ship it', 'author' => ['name' => 'Dev']]]),
        'api.github.com/repos/acme/shop' => Http::response(['full_name' => 'acme/shop', 'private' => true, 'default_branch' => 'main']),
        ...$overrides,
    ]);
}

function statuses(array $result): array
{
    return array_column($result['items'], 'status', 'label');
}

it('passes when a push would reach the panel and deploy', function () {
    checkApp();
    fakeGitHub();
    $site = checkSite();

    $result = app(AutoDeployCheck::class)->record($site);

    expect($result['passed'])->toBeTrue()
        ->and(statuses($result))->toBe([
            'Webhook' => 'ok', 'Repository access' => 'ok', 'Branch' => 'ok', 'Last delivery' => 'ok', 'Auto deploy' => 'ok',
        ])
        ->and($site->fresh()->auto_deploy_check['passed'])->toBeTrue()
        ->and(Alert::count())->toBe(0);
});

it('fails and opens an alert when the webhook points somewhere else', function () {
    checkApp();
    fakeGitHub(['api.github.com/app/hook/config' => Http::response(['url' => 'http://localhost/webhooks/github'])]);
    $site = checkSite();

    $result = app(AutoDeployCheck::class)->record($site);

    expect($result['passed'])->toBeFalse()
        ->and(statuses($result)['Webhook address'])->toBe('failed');

    $alert = Alert::sole();
    expect($alert->key)->toBe("site:{$site->id}:auto-deploy")
        ->and($alert->message)->toContain('http://localhost/webhooks/github');
});

it('fails when the App is not subscribed to push events', function () {
    checkApp();
    fakeGitHub(['api.github.com/app' => Http::response(['id' => 123, 'events' => ['check_suite']])]);

    $result = app(AutoDeployCheck::class)->run(checkSite());

    expect(statuses($result)['Push events'])->toBe('failed');
});

it('explains a delivery the panel rejected for its signature', function () {
    checkApp();
    fakeGitHub(['api.github.com/app/hook/deliveries*' => Http::response([
        ['event' => 'push', 'status' => 'Invalid HTTP Response: 401', 'status_code' => 401, 'delivered_at' => now()->toIso8601String()],
    ])]);

    $result = app(AutoDeployCheck::class)->run(checkSite());
    $delivery = collect($result['items'])->firstWhere('label', 'Last delivery');

    expect($result['passed'])->toBeFalse()
        ->and($delivery['status'])->toBe('failed')
        ->and($delivery['detail'])->toContain('webhook secret');
});

it('fails when no GitHub App is connected', function () {
    Http::fake();

    $result = app(AutoDeployCheck::class)->run(checkSite());

    expect(statuses($result))->toBe(['GitHub App' => 'failed']);
    Http::assertNothingSent();
});

it('only warns, without an alert, when auto deploy is off', function () {
    checkApp();
    fakeGitHub();

    $result = app(AutoDeployCheck::class)->record(checkSite(['auto_deploy' => false]));

    expect($result['passed'])->toBeTrue()
        ->and(statuses($result)['Auto deploy'])->toBe('warning')
        ->and(Alert::count())->toBe(0);
});

it('resolves its alert once the check passes', function () {
    checkApp();
    fakeGitHub(['api.github.com/app/hook/config' => Http::response(['url' => ''])]);
    $site = checkSite();
    app(AutoDeployCheck::class)->record($site);

    Http::swap(new Factory);
    fakeGitHub();
    app(AutoDeployCheck::class)->record($site);

    expect(Alert::sole()->resolved_at)->not->toBeNull();
});

it('checks a site once its setup finishes', function () {
    $site = checkSite(['status' => SiteStatus::Creating]);
    $task = Task::factory()->create(['server_id' => $site->server_id, 'status' => 'succeeded', 'meta' => ['site_id' => $site->id]]);
    $site->update(['setup_task_id' => $task->id]);

    (new SiteSetupFinished)->handle($task);

    Queue::assertPushed(CheckAutoDeploy::class, fn ($job) => $job->siteId === $site->id);
});

it('checks again when auto deploy is turned on', function () {
    $this->actingAs(User::factory()->create());
    $site = checkSite(['auto_deploy' => false]);

    $this->put(route('sites.settings', $site), [
        'branch' => 'main', 'auto_deploy' => true, 'php_version' => $site->php_version, 'deploy_script' => $site->deploy_script,
        'web_directory' => $site->web_directory, 'aliases' => [],
    ])->assertSessionHasNoErrors();

    Queue::assertPushed(CheckAutoDeploy::class);
});

it('runs the check on demand from the site page', function () {
    $this->actingAs(User::factory()->create());
    checkApp();
    fakeGitHub();
    $site = checkSite();

    $this->postJson(route('sites.auto-deploy-check', $site))
        ->assertOk()
        ->assertJsonPath('passed', true)
        ->assertJsonCount(5, 'items');
});

it('closes the auto-deploy alerts when a push arrives', function () {
    checkApp();
    fakeGitHub();
    $site = checkSite();
    Alert::create(['key' => "site:{$site->id}:auto-deploy", 'type' => 'auto-deploy', 'severity' => Alert::WARNING, 'site_id' => $site->id, 'title' => 't', 'message' => 'm', 'opened_at' => now(), 'last_seen_at' => now()]);
    Alert::create(['key' => "site:{$site->id}:missed-push", 'type' => 'missed-push', 'severity' => Alert::WARNING, 'site_id' => $site->id, 'title' => 't', 'message' => 'm', 'opened_at' => now(), 'last_seen_at' => now()]);

    $body = json_encode(['ref' => 'refs/heads/main', 'after' => 'abc123', 'repository' => ['full_name' => 'acme/shop'], 'head_commit' => ['message' => 'Ship it', 'author' => ['name' => 'Dev']]]);
    $this->call('POST', '/webhooks/github', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push', 'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'),
    ], $body)->assertStatus(202);

    expect(Alert::query()->open()->count())->toBe(0);
});

it('raises an alert for a commit that has had no deploy for ten minutes', function () {
    checkApp();
    fakeGitHub();
    $site = checkSite();
    $watcher = app(MissedPushes::class);

    $watcher->checkAll();
    $this->travel(MissedPushes::GRACE_MINUTES - 1)->minutes();
    $watcher->checkAll();
    expect(Alert::count())->toBe(0);

    $this->travel(2)->minutes();
    $watcher->checkAll();

    $alert = Alert::sole();
    expect($alert->key)->toBe("site:{$site->id}:missed-push")
        ->and($alert->message)->toContain('aaaaaaa "Ship it"');

    Deployment::factory()->create(['site_id' => $site->id, 'commit_sha' => str_repeat('a', 40)]);
    $watcher->checkAll();

    expect($alert->fresh()->resolved_at)->not->toBeNull();
});

it('does not count a commit as missed while a deploy is in progress', function () {
    checkApp();
    fakeGitHub();
    $site = checkSite();
    Deployment::factory()->create(['site_id' => $site->id, 'status' => DeploymentStatus::Running, 'commit_sha' => null]);
    $watcher = app(MissedPushes::class);

    $watcher->checkAll();
    $this->travel(MissedPushes::GRACE_MINUTES + 1)->minutes();
    $watcher->checkAll();

    expect(Alert::count())->toBe(0);
});

it('leaves sites with auto deploy off alone', function () {
    checkApp();
    Http::fake();
    checkSite(['auto_deploy' => false]);

    app(MissedPushes::class)->checkAll();

    Http::assertNothingSent();
});

it('watches for missed pushes every monitor run', function () {
    $this->artisan('panel:monitor')->assertSuccessful();

    Queue::assertPushed(WatchPushes::class);
});
