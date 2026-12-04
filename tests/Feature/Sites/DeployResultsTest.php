<?php

use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\Jobs\EvaluateChecks;
use App\Jobs\ReportDeployment;
use App\Mail\DeploymentNotification;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Setting;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Notifications\NotificationSettings;
use App\Sites\ChecksGate;
use App\Sites\Deployer;
use App\Sites\DeploymentFinished;
use App\Ssh\SshConnector;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

const CI_SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const CI_NEWER_SHA = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

beforeEach(function () {
    Queue::fake();
    $this->app->instance(SshConnector::class, new FakeSshConnector);
    Setting::put(Setting::PUBLIC_URL, 'https://panel.example.com');
    $this->withoutVite();
    Http::preventStrayRequests();
});

/**
 * A site connected through the GitHub App, whose installation has the given permissions.
 *
 * @param  array<string, string>|null  $permissions
 */
function ciAppSite(array $attributes = [], ?array $permissions = null): Site
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
    GithubApp::query()->firstOrCreate(['app_id' => 123], [
        'slug' => 'cloud-panel', 'name' => 'Cloud Panel', 'client_id' => 'Iv23abc', 'client_secret' => 's',
        'private_key' => $pem, 'webhook_secret' => 'whsec', 'owner_login' => 'acme', 'html_url' => 'https://github.com/apps/cloud-panel',
    ]);
    $installation = GithubInstallation::create([
        'installation_id' => 99, 'account_login' => 'acme', 'account_type' => 'Organization', 'permissions' => $permissions,
    ]);

    return Site::factory()->create(['repository' => 'acme/shop', 'github_installation_id' => $installation->id, ...$attributes]);
}

/**
 * GitHub's API, answering with the given check runs and commit statuses for every commit.
 */
function fakeCiGitHub(array $runs = [], array $statuses = []): void
{
    Http::fake([
        'api.github.com/app/installations/99/access_tokens' => Http::response(['token' => 'ghs_token'], 201),
        'api.github.com/repos/acme/shop/commits/*/check-runs*' => Http::response(['total_count' => count($runs), 'check_runs' => $runs]),
        'api.github.com/repos/acme/shop/commits/*/status*' => Http::response(['state' => 'pending', 'statuses' => $statuses]),
        'api.github.com/repos/acme/shop/deployments' => Http::response(['id' => 555], 201),
        'api.github.com/*' => Http::response([], 201),
        'hooks.slack.com/*' => Http::response('ok'),
        'discord.com/*' => Http::response('', 204),
    ]);
}

function checkRun(string $name, string $status = 'completed', ?string $conclusion = 'success'): array
{
    return ['name' => $name, 'status' => $status, 'conclusion' => $conclusion, 'app' => ['slug' => 'github-actions']];
}

function finishDeployment(Deployment $deployment, string $status): void
{
    $deployment->task->forceFill(['status' => $status, 'output' => "::fact:: release={$deployment->release}\n"])->save();
    (new DeploymentFinished)->handle($deployment->task);
}

function reportNow(Deployment $deployment, bool $notify = true): void
{
    app()->call([new ReportDeployment($deployment->id, $notify), 'handle']);
}

function notifyEverywhere(bool $onSuccess = false): void
{
    (new NotificationSettings(
        slackUrl: 'https://hooks.slack.com/services/T/B/x',
        discordUrl: 'https://discord.com/api/webhooks/1/x',
        emails: ['ops@example.com'],
        onSuccess: $onSuccess,
    ))->save();
}

/* Notifications ------------------------------------------------------------ */

it('reports a finished deploy, and only notifies once it has ended', function () {
    $site = Site::factory()->create();
    $deployment = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL);

    Queue::assertPushed(ReportDeployment::class, fn ($job) => $job->deploymentId === $deployment->id && ! $job->notify);

    finishDeployment($deployment, 'failed');

    Queue::assertPushed(ReportDeployment::class, fn ($job) => $job->deploymentId === $deployment->id && $job->notify);
});

it('sends a failed deploy to Slack, Discord and email', function () {
    Mail::fake();
    fakeCiGitHub();
    notifyEverywhere();
    $site = Site::factory()->create(['domain' => 'shop.example.com']);
    $deployment = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL);
    $deployment->update(['commit_sha' => CI_SHA, 'commit_message' => 'Fix the cart']);
    finishDeployment($deployment, 'failed');

    reportNow($deployment);

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://hooks.slack.com/')
        && str_contains($r['text'], 'Deploy of shop.example.com failed')
        && str_contains($r['text'], 'aaaaaaa Fix the cart')
        && str_contains($r['text'], 'https://panel.example.com/activity/'.$deployment->task_id));
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://discord.com/')
        && $r['embeds'][0]['title'] === 'Deploy of shop.example.com failed'
        && $r['embeds'][0]['color'] === 0xDC2626);
    Mail::assertSent(DeploymentNotification::class, fn ($mail) => $mail->hasTo('ops@example.com')
        && $mail->notice->title === 'Deploy of shop.example.com failed');
});

it('only sends successful deploys when asked to', function (bool $onSuccess) {
    Mail::fake();
    fakeCiGitHub();
    notifyEverywhere($onSuccess);
    $deployment = app(Deployer::class)->deploy(Site::factory()->create(), Deployment::TRIGGER_MANUAL);
    finishDeployment($deployment, 'succeeded');

    reportNow($deployment);

    $onSuccess ? Mail::assertSent(DeploymentNotification::class) : Mail::assertNothingSent();
    expect(Http::recorded(fn (Request $r) => str_contains($r->url(), 'hooks.slack.com'))->count())->toBe($onSuccess ? 1 : 0);
})->with([true, false]);

it('sends nothing while a deploy is still queued', function () {
    Mail::fake();
    fakeCiGitHub();
    notifyEverywhere(onSuccess: true);
    $deployment = app(Deployer::class)->deploy(Site::factory()->create(), Deployment::TRIGGER_MANUAL);

    reportNow($deployment);

    Mail::assertNothingSent();
});

it('lets admins choose where notifications go, without ever showing the webhook URLs', function () {
    $this->actingAs(User::factory()->create());

    $this->put(route('notifications.update'), [
        'slack_url' => 'https://hooks.slack.com/services/T/B/secret',
        'emails' => 'ops@example.com, dev@example.com',
        'on_success' => true,
    ])->assertSessionHasNoErrors();

    $settings = NotificationSettings::load();
    expect($settings->slackUrl)->toBe('https://hooks.slack.com/services/T/B/secret')
        ->and($settings->emails)->toBe(['ops@example.com', 'dev@example.com'])
        ->and($settings->onSuccess)->toBeTrue()
        ->and(Setting::get(Setting::workspaceKey('notify_slack_url')))->toBeString()->not->toContain('secret');

    $this->get(route('notifications.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('settings/notifications')->where('slack', true)->where('discord', false))
        ->assertDontSee('secret');

    // A blank field keeps the saved URL; the clear box removes it.
    $this->put(route('notifications.update'), ['slack_url' => '', 'emails' => ''])->assertSessionHasNoErrors();
    expect(NotificationSettings::load()->slackUrl)->toBe('https://hooks.slack.com/services/T/B/secret');

    $this->put(route('notifications.update'), ['clear_slack' => true])->assertSessionHasNoErrors();
    expect(NotificationSettings::load()->slackUrl)->toBeNull();
});

it('refuses webhook URLs and addresses that are not what they claim', function (array $input, string $field) {
    $this->actingAs(User::factory()->create());

    $this->put(route('notifications.update'), $input)->assertSessionHasErrors($field);
})->with([
    'slack elsewhere' => [['slack_url' => 'https://evil.example.com/hook'], 'slack_url'],
    'discord elsewhere' => [['discord_url' => 'https://example.com/api/webhooks/1'], 'discord_url'],
    'plain http' => [['slack_url' => 'http://hooks.slack.com/services/x'], 'slack_url'],
    'bad email' => [['emails' => 'ops@example.com, nope'], 'emails'],
]);

it('keeps notification settings to admins', function () {
    $this->actingAs(User::factory()->member()->create());

    $this->get(route('notifications.edit'))->assertForbidden();
    $this->put(route('notifications.update'), ['emails' => 'x@example.com'])->assertForbidden();
});

it('sends a test message', function () {
    Mail::fake();
    fakeCiGitHub();
    notifyEverywhere();
    $this->actingAs(User::factory()->create());

    $this->post(route('notifications.test'))->assertRedirect();

    Mail::assertSent(DeploymentNotification::class);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'hooks.slack.com'));
});

/* Deploy results on GitHub -------------------------------------------------- */

it('shows a deploy on GitHub as a commit status and a deployment', function () {
    fakeCiGitHub();
    $site = ciAppSite(['domain' => 'shop.example.com']);
    $deployment = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL);
    $deployment->update(['commit_sha' => CI_SHA]);
    finishDeployment($deployment, 'succeeded');

    reportNow($deployment);

    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/acme/shop/statuses/'.CI_SHA
        && $r['state'] === 'success'
        && $r['context'] === 'deploy: shop.example.com'
        && $r['target_url'] === 'https://panel.example.com/activity/'.$deployment->task_id
        && $r->hasHeader('Authorization', 'Bearer ghs_token'));
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/acme/shop/deployments'
        && $r['ref'] === CI_SHA && $r['environment'] === 'shop.example.com' && $r['required_contexts'] === []);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/acme/shop/deployments/555/statuses'
        && $r['state'] === 'success' && $r['environment_url'] === 'http://shop.example.com');
    expect($deployment->fresh()->github_deployment_id)->toBe(555);
});

it('reuses the GitHub deployment record as a deploy moves on', function () {
    fakeCiGitHub();
    $deployment = app(Deployer::class)->deploy(ciAppSite(), Deployment::TRIGGER_MANUAL);
    $deployment->update(['commit_sha' => CI_SHA]);

    reportNow($deployment, notify: false);
    finishDeployment($deployment, 'failed');
    reportNow($deployment);

    expect(Http::recorded(fn (Request $r) => $r->url() === 'https://api.github.com/repos/acme/shop/deployments'))->toHaveCount(1);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deployments/555/statuses') && $r['state'] === 'queued');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/deployments/555/statuses') && $r['state'] === 'failure');
});

it('writes nothing to GitHub without the permission, or for sites not connected through the App', function () {
    fakeCiGitHub();
    $without = app(Deployer::class)->deploy(ciAppSite([], ['contents' => 'read', 'metadata' => 'read']), Deployment::TRIGGER_MANUAL);
    $without->update(['commit_sha' => CI_SHA]);
    $public = app(Deployer::class)->deploy(Site::factory()->create(['repository' => 'acme/open']), Deployment::TRIGGER_MANUAL);
    $public->update(['commit_sha' => CI_SHA]);

    reportNow($without);
    reportNow($public);

    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/statuses') || str_ends_with($r->url(), '/deployments'));
});

it('does not fail the report when GitHub refuses', function () {
    Http::fake([
        'api.github.com/app/installations/99/access_tokens' => Http::response(['token' => 'ghs_token'], 201),
        'api.github.com/*' => Http::response(['message' => 'Resource not accessible by integration'], 403),
    ]);
    $deployment = app(Deployer::class)->deploy(ciAppSite(), Deployment::TRIGGER_MANUAL);
    $deployment->update(['commit_sha' => CI_SHA]);

    reportNow($deployment);

    expect($deployment->fresh()->github_deployment_id)->toBeNull();
});

it('records which permissions each installation has, and lists the missing ones', function () {
    $site = ciAppSite();
    Http::fake(['api.github.com/app/installations*' => Http::response([[
        'id' => 99, 'account' => ['login' => 'acme', 'type' => 'Organization'],
        'permissions' => ['contents' => 'read', 'metadata' => 'read', 'statuses' => 'read'],
    ]])]);
    $this->actingAs(User::factory()->create());

    $this->post(route('github.sync'))->assertRedirect();

    expect($site->installation->fresh()->permissions)->toBe(['contents' => 'read', 'metadata' => 'read', 'statuses' => 'read']);
    $this->get(route('github.show'))->assertInertia(fn ($page) => $page
        ->where('missingPermissions', ['checks', 'statuses', 'deployments'])
        ->where('permissionsUrl', 'https://github.com/organizations/acme/settings/apps/cloud-panel/permissions'));
});

/* Waiting for CI ----------------------------------------------------------- */

it('holds a push back until its checks pass when the site waits for CI', function () {
    $site = ciAppSite(['wait_for_checks' => true]);

    $deployment = app(Deployer::class)->push($site, ['sha' => CI_SHA, 'message' => 'Ship it', 'author' => 'Dev']);

    expect($deployment->status)->toBe(DeploymentStatus::Waiting)
        ->and($deployment->task_id)->toBeNull()
        ->and(Task::count())->toBe(0);
});

it('deploys a push at once when the site does not wait for CI', function () {
    fakeCiGitHub();
    $deployment = app(Deployer::class)->push(ciAppSite(), ['sha' => CI_SHA]);

    expect($deployment->status)->toBe(DeploymentStatus::Queued)->and($deployment->task_id)->not->toBeNull();
});

it('deploys the checked commit once every check has passed', function () {
    fakeCiGitHub(runs: [checkRun('tests'), checkRun('lint', conclusion: 'skipped')], statuses: [['context' => 'ci/legacy', 'state' => 'success']]);
    $site = ciAppSite(['wait_for_checks' => true]);
    $deployment = app(Deployer::class)->push($site, ['sha' => CI_SHA]);

    app(ChecksGate::class)->evaluate($deployment);

    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::Queued)
        ->and($deployment->note)->toBe('The checks passed.')
        ->and($deployment->task->lock_key)->toBe("site:{$site->id}")
        ->and($deployment->task->script)->toContain("git -C \"\$RELEASE_DIR\" fetch --quiet --depth 1 origin '".CI_SHA."'");
});

it('does not pin a commit for an ordinary deploy', function () {
    $script = app(Deployer::class)->deploy(Site::factory()->create(), Deployment::TRIGGER_MANUAL)->task->script;

    expect($script)->not->toContain('fetch --quiet --depth 1 origin');
});

it('skips a push whose checks failed, and says which', function () {
    fakeCiGitHub(runs: [checkRun('tests', conclusion: 'failure'), checkRun('lint')], statuses: [['context' => 'ci/legacy', 'state' => 'error']]);
    $deployment = app(Deployer::class)->push(ciAppSite(['wait_for_checks' => true]), ['sha' => CI_SHA]);

    app(ChecksGate::class)->evaluate($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Skipped)
        ->and($deployment->fresh()->note)->toBe('Checks failed: tests, ci/legacy.')
        ->and(Task::count())->toBe(0);
    Queue::assertPushed(ReportDeployment::class, fn ($job) => $job->deploymentId === $deployment->id && $job->notify);
});

it('keeps waiting while checks run, and gives up after an hour', function () {
    fakeCiGitHub(runs: [checkRun('tests', status: 'in_progress', conclusion: null)]);
    $deployment = app(Deployer::class)->push(ciAppSite(['wait_for_checks' => true]), ['sha' => CI_SHA]);

    app(ChecksGate::class)->evaluate($deployment);
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Waiting);

    $this->travel(ChecksGate::TIMEOUT_MINUTES + 1)->minutes();
    app(ChecksGate::class)->evaluate($deployment);
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Skipped)
        ->and($deployment->fresh()->note)->toContain('did not finish');
});

it('treats a repository without checks as having no CI, after a short wait', function () {
    fakeCiGitHub();
    $deployment = app(Deployer::class)->push(ciAppSite(['wait_for_checks' => true]), ['sha' => CI_SHA]);

    app(ChecksGate::class)->evaluate($deployment);
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Waiting);

    $this->travel(ChecksGate::NO_CHECKS_GRACE_SECONDS + 1)->seconds();
    app(ChecksGate::class)->evaluate($deployment);
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Queued);
});

it('ignores the panel\'s own commit statuses when reading the checks', function () {
    fakeCiGitHub(runs: [checkRun('tests')], statuses: [['context' => 'deploy: shop.example.com', 'state' => 'pending']]);
    $deployment = app(Deployer::class)->push(ciAppSite(['wait_for_checks' => true]), ['sha' => CI_SHA]);

    app(ChecksGate::class)->evaluate($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Queued);
});

it('only deploys the newest of several waiting pushes', function () {
    $site = ciAppSite(['wait_for_checks' => true]);
    $first = app(Deployer::class)->push($site, ['sha' => CI_SHA]);
    $second = app(Deployer::class)->push($site, ['sha' => CI_NEWER_SHA]);

    expect($first->fresh()->status)->toBe(DeploymentStatus::Skipped)
        ->and($first->fresh()->note)->toBe('A newer push replaced it.')
        ->and($second->status)->toBe(DeploymentStatus::Waiting);
    Queue::assertPushed(ReportDeployment::class, fn ($job) => $job->deploymentId === $first->id && ! $job->notify);
});

it('drops a waiting push when the site is deployed another way', function () {
    fakeCiGitHub();
    $site = ciAppSite(['wait_for_checks' => true]);
    $waiting = app(Deployer::class)->push($site, ['sha' => CI_SHA]);

    app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL);

    expect($waiting->fresh()->status)->toBe(DeploymentStatus::Skipped);
});

it('runs the checks gate every minute for every waiting push', function () {
    fakeCiGitHub(runs: [checkRun('tests')]);
    $deployment = app(Deployer::class)->push(ciAppSite(['wait_for_checks' => true]), ['sha' => CI_SHA]);

    $this->artisan('panel:release-checked-deploys')->assertSuccessful();

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Queued);
});

it('looks again as soon as GitHub reports finished checks for the commit', function () {
    $site = ciAppSite(['wait_for_checks' => true]);
    $deployment = app(Deployer::class)->push($site, ['sha' => CI_SHA]);
    $body = json_encode(['action' => 'completed', 'check_suite' => ['head_sha' => CI_SHA], 'repository' => ['full_name' => 'Acme/Shop']]);

    $this->call('POST', '/webhooks/github', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'check_suite',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    Queue::assertPushed(EvaluateChecks::class, fn ($job) => $job->deploymentId === $deployment->id);
});

it('waits for CI on pushes that arrive by webhook', function () {
    $site = ciAppSite(['wait_for_checks' => true]);
    $body = json_encode(['ref' => 'refs/heads/main', 'after' => CI_SHA, 'repository' => ['full_name' => 'acme/shop'], 'head_commit' => ['message' => 'Ship', 'author' => ['name' => 'Dev']]]);

    $this->call('POST', '/webhooks/github', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(202);

    expect($site->deployments()->sole()->status)->toBe(DeploymentStatus::Waiting);
});

it('saves the wait-for-checks setting only for sites on the GitHub App', function () {
    $this->actingAs(User::factory()->create());
    $app = ciAppSite();
    $public = Site::factory()->create();

    foreach ([$app, $public] as $site) {
        $this->put(route('sites.settings', $site), [
            'branch' => 'main', 'auto_deploy' => true, 'wait_for_checks' => true, 'php_version' => '8.5', 'deploy_script' => 'true',
        ])->assertSessionHasNoErrors();
    }

    expect($app->fresh()->wait_for_checks)->toBeTrue()->and($public->fresh()->wait_for_checks)->toBeFalse();
});

/* Deploy hook -------------------------------------------------------------- */

it('makes a deploy hook URL that deploys the site', function () {
    $this->actingAs(User::factory()->member()->create());
    $site = Site::factory()->create();

    $this->post(route('sites.deploy-hook.store', $site))->assertRedirect();
    $url = $site->fresh()->deployHookUrl();

    expect($url)->toStartWith("https://panel.example.com/hooks/deploy/{$site->id}/");
    $this->get(route('sites.show', $site))->assertInertia(fn ($page) => $page->where('site.deploy_hook_url', $url));

    auth()->logout();
    $this->postJson(parse_url($url, PHP_URL_PATH))->assertStatus(202)->assertJson(['deployment' => Deployment::sole()->id]);

    expect(Deployment::sole()->trigger)->toBe(Deployment::TRIGGER_HOOK)
        ->and(Deployment::sole()->task)->not->toBeNull();
});

it('refuses a deploy hook with the wrong token, or one that is turned off', function () {
    $site = Site::factory()->create(['deploy_hook_token' => 'right-token']);
    $off = Site::factory()->create();

    $this->postJson("/hooks/deploy/{$site->id}/wrong-token")->assertNotFound();
    $this->postJson("/hooks/deploy/{$off->id}/")->assertNotFound();
    $this->postJson("/hooks/deploy/{$off->id}/anything")->assertNotFound();
    $this->postJson('/hooks/deploy/999999/right-token')->assertNotFound();
    $this->getJson("/hooks/deploy/{$site->id}/right-token")->assertStatus(405);

    expect(Deployment::count())->toBe(0);
});

it('does not deploy through the hook while the site is not ready', function () {
    $site = Site::factory()->create(['deploy_hook_token' => 'tok', 'status' => SiteStatus::Creating]);

    $this->postJson("/hooks/deploy/{$site->id}/tok")->assertStatus(409);

    expect(Deployment::count())->toBe(0);
});

it('replaces and turns off the deploy hook', function () {
    $this->actingAs(User::factory()->create());
    $site = Site::factory()->create(['deploy_hook_token' => 'old-token']);

    $this->post(route('sites.deploy-hook.store', $site));
    expect($site->fresh()->deploy_hook_token)->not->toBe('old-token');
    $this->postJson("/hooks/deploy/{$site->id}/old-token")->assertNotFound();

    $this->delete(route('sites.deploy-hook.destroy', $site));
    expect($site->fresh()->deploy_hook_token)->toBeNull();
});

it('keeps the deploy hook token encrypted and out of the site\'s JSON', function () {
    $site = Site::factory()->create(['deploy_hook_token' => 'tok-123']);

    expect(DB::table('sites')->where('id', $site->id)->value('deploy_hook_token'))->not->toContain('tok-123')
        ->and($site->toArray())->not->toHaveKey('deploy_hook_token');
});
