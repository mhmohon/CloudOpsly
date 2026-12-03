<?php

use App\Enums\ServerStatus;
use App\Enums\SiteType;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Sites\DeployKey;
use App\Sites\Dns;
use App\Sites\SiteScripts;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->app->instance(Dns::class, new class extends Dns
    {
        public function addresses(string $domain): array
        {
            return [];
        }
    });
    $this->server = Server::factory()->create([
        'status' => ServerStatus::Active,
        'software' => ['nginx' => '1.24.0', 'php' => ['8.5' => '8.5.13']],
    ]);
    $this->user = User::factory()->member()->create();
    $this->actingAs($this->user);
});

const LS_REMOTE = "ref: refs/heads/main\tHEAD\n"
    ."1111111111111111111111111111111111111111\tHEAD\n"
    ."1111111111111111111111111111111111111111\trefs/heads/main\n"
    ."2222222222222222222222222222222222222222\trefs/heads/develop\n";

function issueKey(string $repository = 'lee/private-shop'): array
{
    return test()->postJson(route('sites.deploy-keys.store'), ['repository' => $repository])->assertOk()->json();
}

it('makes a deploy key and checks from the server that GitHub accepts it', function () {
    $key = issueKey();

    expect($key['public_key'])->toStartWith('ssh-ed25519 ')
        ->and($key['add_url'])->toBe('https://github.com/lee/private-shop/settings/keys/new');

    $this->ssh->respond('git ls-remote', LS_REMOTE);

    $this->postJson(route('sites.deploy-keys.check', $key['id']), ['repository' => 'lee/private-shop', 'server_id' => $this->server->id])
        ->assertOk()
        ->assertJson(['branches' => ['develop', 'main'], 'default_branch' => 'main']);

    // The key went up only for the check, next to GitHub's own host keys, and was removed.
    $uploads = collect($this->ssh->uploads);
    expect($uploads->keys()->first(fn ($path) => str_ends_with($path, '/key')))->toStartWith('/tmp/panel-deploy-key-')
        ->and($uploads->first(fn ($contents, $path) => str_ends_with($path, '/known_hosts')))->toContain('github.com ssh-ed25519 ')
        ->and($this->ssh->ranCommandContaining('git@github.com:lee/private-shop.git'))->toBeTrue()
        ->and($this->ssh->ranCommandContaining('StrictHostKeyChecking=yes'))->toBeTrue()
        ->and($this->ssh->ranCommandContaining("rm -rf '/tmp/panel-deploy-key-"))->toBeTrue();
});

it('says so when GitHub does not accept the key yet', function () {
    $key = issueKey();
    $this->ssh->respond('git ls-remote', "git@github.com: Permission denied (publickey).\nfatal: Could not read from remote repository.", 128);

    $this->postJson(route('sites.deploy-keys.check', $key['id']), ['repository' => 'lee/private-shop', 'server_id' => $this->server->id])
        ->assertStatus(422)
        ->assertJsonPath('message', 'GitHub did not accept the key for lee/private-shop. Check that it is added under the repository\'s Settings → Deploy keys, then try again.');
});

it('keeps each key to the person, repository and workspace it was made for', function () {
    $key = issueKey();

    // Another repository.
    $this->postJson(route('sites.deploy-keys.check', $key['id']), ['repository' => 'lee/other', 'server_id' => $this->server->id])->assertStatus(410);

    // Another person.
    $this->actingAs(User::factory()->create())
        ->postJson(route('sites.deploy-keys.check', $key['id']), ['repository' => 'lee/private-shop', 'server_id' => $this->server->id])
        ->assertStatus(410);

    // A server in another workspace.
    $elsewhere = Server::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);
    $this->actingAs($this->user)
        ->postJson(route('sites.deploy-keys.check', $key['id']), ['repository' => 'lee/private-shop', 'server_id' => $elsewhere->id])
        ->assertStatus(422);

    expect($this->ssh->commands)->toBe([]);
});

it('creates a site that deploys a private repository with its deploy key', function () {
    $key = issueKey();

    $this->post(route('sites.store'), [
        'server_id' => $this->server->id,
        'type' => 'laravel',
        'domain' => 'shop.example.com',
        'repository' => 'lee/private-shop',
        'deploy_key_id' => $key['id'],
        'branch' => 'main',
        'php_version' => '8.5',
        'web_directory' => 'public',
        'deploy_script' => SiteType::Laravel->defaultDeployScript(),
        'auto_deploy' => true,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $site = Site::sole();
    expect($site->deploy_key_public)->toBe($key['public_key'])
        ->and($site->deploy_key_private)->toContain('OPENSSH PRIVATE KEY')
        ->and($site->usesDeployKey())->toBeTrue()
        ->and($site->github_installation_id)->toBeNull()
        ->and($site->auto_deploy)->toBeFalse()
        // The key is the site's now: the form's copy is gone.
        ->and(DeployKey::pending($key['id'], $this->user, 'lee/private-shop'))->toBeNull();

    $script = Task::findOrFail($site->setup_task_id)->script;
    expect($script)->toContain('REPOSITORY_URL=git@github.com:lee/private-shop.git')
        ->and($script)->toContain('GIT_SSH_COMMAND=')
        ->and($script)->toContain(base64_encode((string) $site->deploy_key_private))
        ->and($script)->not->toContain('x-access-token');

    // Later deploys read the code the same way.
    $deploy = SiteScripts::deploy($site, Deployment::factory()->create(['site_id' => $site->id]), null)->contents;
    expect($deploy)->toContain('REPOSITORY_URL=git@github.com:lee/private-shop.git')
        ->and($deploy)->toContain('unset GIT_CONFIG_COUNT GIT_CONFIG_KEY_0 GIT_CONFIG_VALUE_0 GIT_SSH_COMMAND');

    $this->get(route('sites.show', $site))->assertInertia(fn ($page) => $page
        ->where('site.deploy_key.public_key', $key['public_key'])
        ->missing('site.deploy_key.private_key'));
});

it('refuses a deploy key that expired or belongs to another repository', function () {
    $key = issueKey('lee/other');

    $this->post(route('sites.store'), [
        'server_id' => $this->server->id, 'type' => 'static', 'domain' => 'shop.example.com',
        'repository' => 'lee/private-shop', 'deploy_key_id' => $key['id'], 'branch' => 'main',
    ])->assertSessionHasErrors(['repository' => 'The deploy key has expired. Make a new one, add it on GitHub, and try again.']);

    expect(Site::count())->toBe(0);
});

it('reads the branches from git ls-remote', function () {
    expect(DeployKey::parseBranches(LS_REMOTE))->toBe(['branches' => ['develop', 'main'], 'default_branch' => 'main'])
        ->and(DeployKey::parseBranches(''))->toBe(['branches' => [], 'default_branch' => null]);
});
