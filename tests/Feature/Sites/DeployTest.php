<?php

use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Enums\TaskStatus;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Sites\Deployer;
use App\Sites\DeploymentFinished;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->app->instance(SshConnector::class, new FakeSshConnector);
    $this->actingAs(User::factory()->create());
});

function finishTask(Task $task, string $status, string $output = ''): void
{
    $task->forceFill(['status' => $status, 'output' => $output])->save();
    (new DeploymentFinished)->handle($task);
}

it('deploys with one click under the site lock', function () {
    $site = Site::factory()->create();

    $this->post(route('sites.deploy', $site))->assertRedirect();

    $deployment = Deployment::sole();
    $task = $deployment->task;
    expect($deployment->trigger)->toBe(Deployment::TRIGGER_MANUAL)
        ->and($deployment->release)->toMatch('/^\d{14}-\d+$/')
        ->and($task->lock_key)->toBe("site:{$site->id}")
        ->and($task->script)->toContain('RELEASE=\''.$deployment->release.'\'')
        ->and($task->script)->toContain('step "Going live"')
        ->and($task->script)->toContain('mv -Tf "$SITE_ROOT/current.panel-tmp" "$SITE_ROOT/current"')
        ->and($task->script)->not->toContain('set_env "$SITE_ROOT/shared/.env" APP_KEY');
});

it('records the commit and live release when a deploy succeeds', function () {
    $site = Site::factory()->create(['current_release' => 'old']);
    $deployment = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL);

    finishTask($deployment->task, 'succeeded', "::fact:: commit=f00d\n::fact:: commit_message=Fix header\n::fact:: commit_author=Dev\n::fact:: release={$deployment->release}\n");

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->commit_message)->toBe('Fix header')
        ->and($site->fresh()->current_release)->toBe($deployment->release);
});

it('keeps the old release live when a deploy fails', function () {
    $site = Site::factory()->create(['current_release' => 'old']);
    $deployment = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL);

    finishTask($deployment->task, 'failed', "::fact:: release=old\n::fact:: rolled_back=1\n");

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($site->fresh()->current_release)->toBe('old')
        ->and($site->fresh()->status)->toBe(SiteStatus::Active);
});

it('does not stack up deploys: a waiting one takes the newest commit', function () {
    $site = Site::factory()->create();
    $deployer = app(Deployer::class);

    $first = $deployer->deploy($site, Deployment::TRIGGER_PUSH, null, ['sha' => 'aaa', 'message' => 'one']);
    $second = $deployer->deploy($site, Deployment::TRIGGER_PUSH, null, ['sha' => 'bbb', 'message' => 'two']);

    expect($second->id)->toBe($first->id)
        ->and(Deployment::count())->toBe(1)
        ->and($first->fresh()->commit_sha)->toBe('bbb');

    $first->task->forceFill(['status' => TaskStatus::Running])->save();
    $third = $deployer->deploy($site, Deployment::TRIGGER_PUSH, null, ['sha' => 'ccc']);
    expect($third->id)->not->toBe($first->id);
});

it('rolls back to a release still on the server', function () {
    $site = Site::factory()->create();
    $old = Deployment::factory()->create(['site_id' => $site->id, 'release' => '20261101000000-1']);
    $site->update(['current_release' => Deployment::factory()->create(['site_id' => $site->id, 'release' => '20261102000000-2'])->release]);

    $this->post(route('sites.rollback', [$site, $old]))->assertRedirect();

    $rollback = Deployment::latest('id')->first();
    expect($rollback->rollback_of_id)->toBe($old->id)
        ->and($rollback->trigger)->toBe(Deployment::TRIGGER_ROLLBACK)
        ->and($rollback->task->script)->toContain("TARGET=\"\$SITE_ROOT/releases/\"'20261101000000-1'")
        ->and($rollback->task->script)->not->toMatch('/^\s*clone_branch /m');
});

it('only rolls back to successful deployments', function () {
    $site = Site::factory()->create();
    $failed = Deployment::factory()->create(['site_id' => $site->id, 'status' => DeploymentStatus::Failed]);

    $this->post(route('sites.rollback', [$site, $failed]))->assertStatus(409);
});

it('refuses to deploy a site that is still being set up', function () {
    $site = Site::factory()->create(['status' => SiteStatus::Creating]);

    $this->post(route('sites.deploy', $site))->assertStatus(409);
    expect(Deployment::count())->toBe(0);
});

it('clones private repositories with an installation token kept out of the command line', function () {
    $app = GithubApp::create([
        'app_id' => 1, 'slug' => 'panel', 'name' => 'Panel', 'client_id' => 'Iv1.x', 'client_secret' => 's',
        'private_key' => openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem) ? $pem : '',
        'webhook_secret' => 'w', 'owner_login' => 'acme', 'html_url' => 'https://github.com/apps/panel',
    ]);
    $installation = GithubInstallation::create(['installation_id' => 99, 'account_login' => 'acme', 'account_type' => 'Organization']);
    Http::fake(['api.github.com/app/installations/99/access_tokens' => Http::response(['token' => 'ghs_secret_token', 'expires_at' => now()->addHour()->toIso8601String()], 201)]);

    $site = Site::factory()->create(['github_installation_id' => $installation->id]);
    $script = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL)->task->script;

    expect($script)->toContain("printf 'x-access-token:%s' 'ghs_secret_token'")
        ->and($script)->toContain('export GIT_CONFIG_VALUE_0')
        ->and($script)->toContain('REPOSITORY_URL=https://github.com/'.$site->repository.'.git')
        ->and($script)->toContain('clone_branch "$REPOSITORY_URL" \'main\' "$RELEASE_DIR"');
    expect(str_contains($script, 'ghs_secret_token@'))->toBeFalse();
    Http::assertSentCount(1);
    expect($app->exists)->toBeTrue();
});

/**
 * Fail a deploy at one step, as the task runner would record it.
 */
function failDeployAt(Deployment $deployment, string $failedStep): Task
{
    $task = $deployment->task;
    $task->forceFill(['steps' => [
        ['name' => 'Fetching the code', 'status' => 'done'],
        ['name' => $failedStep, 'status' => 'failed'],
    ]])->save();
    finishTask($task, 'failed', "::fact:: commit=f00d\n::fact:: commit_message=Fix header\n");

    return $task;
}

it('continues a retried deploy from the step that failed, in the same release', function () {
    $site = Site::factory()->create();
    $deployment = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL);
    $failed = failDeployAt($deployment, 'Running the deploy script');

    $this->post(route('tasks.retry', $failed))->assertRedirect();

    $retry = Deployment::latest('id')->first();
    expect($retry->id)->not->toBe($deployment->id)
        ->and($retry->release)->toBe($deployment->release)
        ->and($retry->commit_message)->toBe('Fix header')
        ->and($retry->task->script)->toContain("PANEL_RESUME_FROM='Running the deploy script'")
        ->and(array_column($retry->task->steps, 'status', 'name'))->toMatchArray([
            'Fetching the code' => 'skipped',
            'Linking shared files' => 'skipped',
            'Running the deploy script' => 'pending',
        ]);
});

it('deploys in full when another deploy has run since the one being retried', function () {
    $site = Site::factory()->create();
    $deployer = app(Deployer::class);
    $deployment = $deployer->deploy($site, Deployment::TRIGGER_MANUAL);
    $failed = failDeployAt($deployment, 'Running the deploy script');
    finishTask($deployer->deploy($site, Deployment::TRIGGER_PUSH)->task, 'succeeded');

    $this->travel(2)->seconds();
    $this->post(route('tasks.retry', $failed))->assertRedirect();

    $retry = Deployment::latest('id')->first();
    expect($retry->release)->not->toBe($deployment->release)
        ->and($retry->task->script)->toContain("PANEL_RESUME_FROM=\n")
        ->and($retry->task->script)->toContain('rm -rf "${SITE_ROOT:?}/releases/"\''.$deployment->release."'\n")
        ->and(array_column($retry->task->steps, 'status'))->each->toBe('pending');
});

it('never removes a release that went live, or anything that is not a release folder', function () {
    $site = Site::factory()->create();
    $live = Deployment::factory()->create(['site_id' => $site->id, 'release' => '20261101000000-1']);
    // A retry that succeeded shares its release with the failed run it continued.
    Deployment::factory()->create(['site_id' => $site->id, 'release' => $live->release, 'status' => DeploymentStatus::Failed]);
    Deployment::factory()->create(['site_id' => $site->id, 'release' => '', 'status' => DeploymentStatus::Failed]);
    Deployment::factory()->create(['site_id' => $site->id, 'release' => '../shared', 'status' => DeploymentStatus::Failed]);
    Deployment::factory()->create(['site_id' => $site->id, 'release' => '20261102000000-4', 'status' => DeploymentStatus::Failed]);

    $script = app(Deployer::class)->deploy($site, Deployment::TRIGGER_MANUAL)->task->script;

    expect(substr_count($script, 'rm -rf "${SITE_ROOT:?}/releases/"\''))->toBe(1)
        ->and($script)->toContain('rm -rf "${SITE_ROOT:?}/releases/"\'20261102000000-4\'');
});

it('makes Passport keys once, in the shared storage, for Laravel sites only', function () {
    $laravel = app(Deployer::class)->deploy(Site::factory()->create(), Deployment::TRIGGER_MANUAL)->task->script;
    $node = app(Deployer::class)->deploy(Site::factory()->create(['type' => SiteType::Node, 'php_version' => null, 'node_port' => 3001]), Deployment::TRIGGER_MANUAL)->task->script;

    expect($laravel)->toContain('[ ! -f "$SITE_ROOT/shared/storage/oauth-private.key" ]')
        ->and($laravel)->toContain('as_site php artisan passport:keys --no-interaction')
        ->and($node)->not->toContain('passport:keys');
});
