<?php

use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->app->instance(SshConnector::class, new FakeSshConnector);
});

function autoDeployApp(string $secret = 'whsec'): GithubApp
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);

    return GithubApp::create([
        'app_id' => 123, 'slug' => 'cloud-panel', 'name' => 'Cloud Panel', 'client_id' => 'Iv23abc',
        'client_secret' => 'secret', 'private_key' => $pem, 'webhook_secret' => $secret,
        'owner_login' => 'acme', 'html_url' => 'https://github.com/apps/cloud-panel',
    ]);
}

/**
 * Post a webhook the way GitHub does, signed with $secret unless a signature is given.
 */
function sendWebhook(string $event, string $body, string $secret = 'whsec', ?string $signature = null, string $contentType = 'application/json')
{
    $server = ['HTTP_X_GITHUB_EVENT' => $event, 'CONTENT_TYPE' => $contentType];

    if ($signature !== '') {
        $server['HTTP_X_HUB_SIGNATURE_256'] = $signature ?? 'sha256='.hash_hmac('sha256', $body, $secret);
    }

    return test()->call('POST', '/webhooks/github', [], [], [], $server, $body);
}

function pushBody(array $overrides = []): string
{
    return json_encode([
        'ref' => 'refs/heads/main',
        'after' => 'abc123',
        'repository' => ['full_name' => 'acme/shop'],
        'head_commit' => ['message' => 'Ship it', 'author' => ['name' => 'Dev']],
        ...$overrides,
    ]);
}

it('answers GitHub\'s ping', function () {
    autoDeployApp();

    sendWebhook('ping', '{"zen":"Keep it simple."}')->assertOk()->assertJson(['message' => 'pong']);
});

it('rejects every webhook while no GitHub App is connected', function () {
    Site::factory()->create(['repository' => 'acme/shop']);

    sendWebhook('push', pushBody())->assertStatus(401);

    expect(Deployment::count())->toBe(0);
});

it('rejects webhooks when the App has no webhook secret, even if signed with an empty one', function () {
    autoDeployApp('');
    Site::factory()->create(['repository' => 'acme/shop']);

    sendWebhook('push', pushBody(), secret: '')->assertStatus(401);

    expect(Deployment::count())->toBe(0);
});

it('rejects webhooks with no signature or a malformed one', function (string $signature) {
    autoDeployApp();
    Site::factory()->create(['repository' => 'acme/shop']);

    sendWebhook('push', pushBody(), signature: $signature)->assertStatus(401);

    expect(Deployment::count())->toBe(0);
})->with([
    'missing' => [''],
    'sha1 style' => ['sha1=deadbeef'],
    'bare hex' => [hash_hmac('sha256', pushBody(), 'whsec')],
]);

it('rejects a body changed after signing', function () {
    autoDeployApp();
    Site::factory()->create(['repository' => 'acme/shop']);
    $signature = 'sha256='.hash_hmac('sha256', pushBody(), 'whsec');

    sendWebhook('push', pushBody(['ref' => 'refs/heads/evil']), signature: $signature)->assertStatus(401);

    expect(Deployment::count())->toBe(0);
});

it('deploys from a form-encoded webhook', function () {
    autoDeployApp();
    $site = Site::factory()->create(['repository' => 'acme/shop']);
    $body = 'payload='.urlencode(pushBody());

    // PHP parses a form body into $_POST; the test client needs the field handed over as well.
    $this->call('POST', '/webhooks/github', ['payload' => pushBody()], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'),
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    ], $body)
        ->assertStatus(202)
        ->assertJson(['deployments' => 1]);

    expect(Deployment::sole()->site_id)->toBe($site->id);
});

it('records the pushed commit and queues the deploy under the site lock', function () {
    autoDeployApp();
    $site = Site::factory()->create(['repository' => 'acme/shop']);

    sendWebhook('push', pushBody())->assertStatus(202);

    $deployment = Deployment::sole();
    expect($deployment->trigger)->toBe(Deployment::TRIGGER_PUSH)
        ->and($deployment->user_id)->toBeNull()
        ->and($deployment->commit_sha)->toBe('abc123')
        ->and($deployment->commit_author)->toBe('Dev')
        ->and($deployment->task)->toBeInstanceOf(Task::class)
        ->and($deployment->task->lock_key)->toBe("site:{$site->id}")
        ->and($deployment->task->script)->toContain('clone_branch');
});

it('deploys every site that tracks the pushed branch', function () {
    autoDeployApp();
    Site::factory()->count(2)->create(['repository' => 'acme/shop', 'branch' => 'main']);
    Site::factory()->create(['repository' => 'acme/other', 'branch' => 'main']);

    sendWebhook('push', pushBody())->assertStatus(202)->assertJson(['deployments' => 2]);

    expect(Deployment::count())->toBe(2);
});

it('deploys nothing for a repository no site uses', function () {
    autoDeployApp();
    Site::factory()->create(['repository' => 'acme/other']);

    sendWebhook('push', pushBody())->assertStatus(202)->assertJson(['deployments' => 0]);

    expect(Deployment::count())->toBe(0);
});

it('matches branch names exactly, including slashes', function () {
    autoDeployApp();
    $site = Site::factory()->create(['repository' => 'acme/shop', 'branch' => 'release/2026-11']);
    Site::factory()->create(['repository' => 'acme/shop', 'branch' => 'Release/2026-11']);

    sendWebhook('push', pushBody(['ref' => 'refs/heads/release/2026-11']))->assertJson(['deployments' => 1]);

    expect(Deployment::sole()->site_id)->toBe($site->id);
});

it('folds quick successive pushes into the deploy still waiting to start', function () {
    autoDeployApp();
    Site::factory()->create(['repository' => 'acme/shop']);

    sendWebhook('push', pushBody(['after' => 'aaa']))->assertStatus(202);
    sendWebhook('push', pushBody(['after' => 'bbb', 'head_commit' => ['message' => "Second\nbody", 'author' => ['name' => 'Other']]]))->assertStatus(202);

    $deployment = Deployment::sole();
    expect($deployment->commit_sha)->toBe('bbb')
        ->and($deployment->commit_message)->toBe('Second')
        ->and($deployment->commit_author)->toBe('Other')
        ->and(Task::count())->toBe(1);
});

it('copes with a push that has no head commit', function () {
    autoDeployApp();
    Site::factory()->create(['repository' => 'acme/shop']);

    sendWebhook('push', json_encode(['ref' => 'refs/heads/main', 'after' => 'abc', 'repository' => ['full_name' => 'acme/shop']]))
        ->assertStatus(202);

    expect(Deployment::sole()->commit_message)->toBeIn(['', null]);
});

it('syncs installations when GitHub reports one changed', function (string $event) {
    autoDeployApp();
    GithubInstallation::create(['installation_id' => 1, 'account_login' => 'gone', 'account_type' => 'User']);
    Http::fake([
        'api.github.com/app/installations*' => Http::response([
            ['id' => 2, 'account' => ['login' => 'acme', 'type' => 'Organization'], 'repository_selection' => 'all'],
        ]),
    ]);

    sendWebhook($event, json_encode(['action' => 'created']))->assertOk()->assertJson(['message' => 'Installations synced.']);

    expect(GithubInstallation::pluck('account_login')->all())->toBe(['acme']);
})->with(['installation', 'installation_repositories']);

it('still answers GitHub when the installation sync fails', function () {
    autoDeployApp();
    GithubInstallation::create(['installation_id' => 1, 'account_login' => 'acme', 'account_type' => 'User']);
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Server error'], 500)]);

    sendWebhook('installation', '{"action":"deleted"}')->assertOk();

    expect(GithubInstallation::count())->toBe(1);
});

it('ignores events it does not handle', function () {
    autoDeployApp();
    Site::factory()->create(['repository' => 'acme/shop']);

    sendWebhook('pull_request', pushBody())->assertOk()->assertJson(['message' => 'Ignored pull_request.']);

    expect(Deployment::count())->toBe(0);
});

it('turns deploy on push on and off from site settings only when the App can see the repository', function () {
    $this->actingAs(User::factory()->create());
    $installation = GithubInstallation::create(['installation_id' => 9, 'account_login' => 'acme', 'account_type' => 'User']);
    $withApp = Site::factory()->create(['auto_deploy' => false, 'github_installation_id' => $installation->id]);
    $public = Site::factory()->create(['auto_deploy' => false, 'github_installation_id' => null]);
    $form = fn (Site $site, bool $on) => [
        'branch' => 'main', 'auto_deploy' => $on, 'deploy_script' => 'composer install',
        'aliases' => [], 'php_version' => $site->php_version, 'web_directory' => 'public', 'spa_fallback' => false,
    ];

    $this->put(route('sites.settings', $withApp), $form($withApp, true))->assertSessionHasNoErrors();
    $this->put(route('sites.settings', $public), $form($public, true))->assertSessionHasNoErrors();

    expect($withApp->fresh()->auto_deploy)->toBeTrue()
        ->and($public->fresh()->auto_deploy)->toBeFalse();

    $this->put(route('sites.settings', $withApp), $form($withApp, false))->assertSessionHasNoErrors();
    expect($withApp->fresh()->auto_deploy)->toBeFalse();
});

it('rate limits the webhook endpoint', function () {
    autoDeployApp();

    foreach (range(1, 120) as $_) {
        sendWebhook('ping', '{}')->assertOk();
    }

    sendWebhook('ping', '{}')->assertStatus(429);
});
