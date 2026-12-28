<?php

use App\Enums\UserRole;
use App\Mail\TeamInvitation;
use App\Models\Alert;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Invitation;
use App\Models\Server;
use App\Models\Site;
use App\Models\SshKey;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Monitoring\MonitorSettings;
use App\Notifications\NotificationSettings;
use App\Ssh\KeyPair;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Mail::fake();
    Queue::fake();
});

/**
 * Someone with a workspace of their own, apart from the panel owner's.
 */
function separateOwner(): User
{
    $workspace = Workspace::factory()->create(['name' => "Lee's workspace"]);

    return User::factory()->owner()->create(['workspace_id' => $workspace->id]);
}

function appFor(Workspace $workspace, string $secret): GithubApp
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);

    return GithubApp::create([
        'workspace_id' => $workspace->id,
        'app_id' => random_int(1000, 9999), 'slug' => 'app-'.$workspace->id, 'name' => 'App', 'client_id' => 'Iv23',
        'client_secret' => 'secret', 'private_key' => $pem, 'webhook_secret' => $secret,
        'owner_login' => 'acme', 'html_url' => 'https://github.com/apps/app',
    ]);
}

it('lets the panel owner invite someone to a workspace of their own', function () {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)
        ->post(route('team.invite'), ['email' => 'lee@example.com', 'new_workspace' => '1'])
        ->assertSessionHasNoErrors();

    $invitation = Invitation::sole();
    expect($invitation->new_workspace)->toBeTrue()->and($invitation->role)->toBe(UserRole::Owner);
    Mail::assertSent(TeamInvitation::class);

    $url = (string) session('invite_link')['url'];
    auth()->logout();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('newWorkspace', true));

    $this->post(route('invitations.accept', basename(parse_url($url, PHP_URL_PATH))), [
        'name' => 'Lee', 'password' => 'a-good-password-1', 'password_confirmation' => 'a-good-password-1',
    ])->assertRedirect(route('dashboard'));

    $lee = User::where('email', 'lee@example.com')->sole();
    expect($lee->role)->toBe(UserRole::Owner)
        ->and($lee->workspace_id)->not->toBe($owner->workspace_id)
        ->and($lee->workspace->name)->toBe("Lee's workspace")
        ->and($lee->workspace->primary)->toBeFalse()
        ->and($lee->isPanelOwner())->toBeFalse();

    // Each owner sees only their own team.
    $this->get(route('team.index'))->assertInertia(fn (Assert $page) => $page
        ->has('members', 1)
        ->where('members.0.email', 'lee@example.com')
        ->where('canInviteWorkspace', false));

    $this->actingAs($owner)->get(route('team.index'))->assertInertia(fn (Assert $page) => $page
        ->where('members', fn ($members) => collect($members)->pluck('email')->doesntContain('lee@example.com'))
        ->has('workspaces', 1)
        ->where('workspaces.0.owner', 'lee@example.com'));
});

it('keeps separate workspaces to the panel owner', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('team.invite'), ['email' => 'lee@example.com', 'new_workspace' => '1'])
        ->assertForbidden();

    $this->actingAs(separateOwner())
        ->post(route('team.invite'), ['email' => 'kim@example.com', 'new_workspace' => '1'])
        ->assertForbidden();

    expect(Invitation::count())->toBe(0);
});

it('lets a separate workspace invite its own team, who join that workspace', function () {
    $lee = separateOwner();

    $this->actingAs($lee)->post(route('team.invite'), ['email' => 'kim@example.com', 'role' => 'admin']);
    $url = (string) session('invite_link')['url'];
    auth()->logout();

    $this->post(route('invitations.accept', basename(parse_url($url, PHP_URL_PATH))), [
        'name' => 'Kim', 'password' => 'a-good-password-1', 'password_confirmation' => 'a-good-password-1',
    ]);

    $kim = User::where('email', 'kim@example.com')->sole();
    expect($kim->workspace_id)->toBe($lee->workspace_id)->and($kim->role)->toBe(UserRole::Admin);
});

it('hides one workspace\'s servers, sites and activity from another', function () {
    $mine = Server::factory()->create(['name' => 'mine']);
    $site = Site::factory()->create(['server_id' => $mine->id]);
    $task = Task::factory()->create(['server_id' => $mine->id]);
    Alert::create(['key' => 'k', 'type' => 'disk', 'severity' => 'warning', 'server_id' => $mine->id, 'title' => 'Disk', 'message' => 'm', 'opened_at' => now(), 'last_seen_at' => now()]);

    $this->actingAs(separateOwner());

    $this->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page->has('servers', 0));
    $this->get(route('sites.index'))->assertInertia(fn (Assert $page) => $page->has('sites', 0));
    $this->get(route('servers.show', $mine))->assertNotFound();
    $this->get(route('sites.show', $site))->assertNotFound();
    $this->get(route('tasks.show', $task))->assertNotFound();
    $this->post(route('sites.deploy', $site))->assertNotFound();
    $this->post(route('sites.nginx', $site))->assertNotFound();
    $this->put(route('sites.compression', $site), ['enabled' => true])->assertNotFound();
    $this->put(route('sites.browser-cache', $site), ['enabled' => true])->assertNotFound();
    $this->get(route('alerts.index'))->assertInertia(fn (Assert $page) => $page->has('open', 0));

    // Nor can a site or database be put on it.
    $this->post(route('sites.store'), ['server_id' => $mine->id, 'type' => 'static', 'domain' => 'x.example.com', 'repository' => 'a/b', 'branch' => 'main'])
        ->assertSessionHasErrors('server_id');
    $this->post(route('databases.store'), ['server_id' => $mine->id, 'engine' => 'mysql', 'name' => 'shop'])
        ->assertSessionHasErrors('server_id');

    expect(Deployment::count())->toBe(0);
});

it('refuses a server that another workspace already connected', function () {
    $taken = Server::factory()->create(['ip_address' => '203.0.113.50', 'ssh_port' => 22]);

    $this->actingAs(separateOwner())->post(route('servers.store'), [
        'name' => 'web', 'ip_address' => '203.0.113.50', 'ssh_port' => 22, 'ssh_user' => 'root',
        'php' => [], 'node' => [], 'mysql' => false, 'postgresql' => false, 'redis' => false,
    ])->assertSessionHasErrors(['ip_address' => 'This server is already connected to another workspace on this panel. Ask its owner to invite you to their workspace instead.']);

    expect(Server::withoutGlobalScopes()->count())->toBe(1)
        ->and($taken->fresh()->workspace_id)->toBe(Workspace::primaryId());
});

it('gives each workspace its own GitHub App, repositories and settings', function () {
    $panel = Workspace::find(Workspace::primaryId());
    appFor($panel, 'panel-secret');
    GithubInstallation::create(['workspace_id' => $panel->id, 'installation_id' => 1, 'account_login' => 'owner', 'account_type' => 'User']);
    $key = KeyPair::generate('shared@laptop')->publicKey;
    $this->actingAs(User::factory()->create())->post(route('ssh-keys.store'), ['name' => 'Shared', 'public_key' => $key])->assertSessionHasNoErrors();
    (new NotificationSettings(emails: ['ops@example.com']))->save($panel->id);
    MonitorSettings::save(['disk' => 70], $panel->id);

    $lee = separateOwner();
    $this->actingAs($lee);

    expect(GithubApp::current())->toBeNull()
        ->and(GithubInstallation::count())->toBe(0)
        ->and(SshKey::lines($lee->workspace_id))->toBe([])
        ->and(NotificationSettings::load()->emails)->toBe([])
        ->and(MonitorSettings::get('disk'))->toBe(90);

    $this->get(route('github.show'))->assertInertia(fn (Assert $page) => $page
        ->where('app', null)
        ->has('installations', 0)
        ->where('canEditPublicUrl', false));
    $this->put(route('github.public-url'), ['public_url' => 'https://evil.example.com'])->assertForbidden();

    // The same key can be added by both workspaces, and each list stays its own.
    $this->post(route('ssh-keys.store'), ['name' => 'Lee', 'public_key' => $key])->assertSessionHasNoErrors();
    expect(SshKey::withoutGlobalScopes()->count())->toBe(2)
        ->and(SshKey::lines($panel->id))->toHaveCount(1)
        ->and(SshKey::lines($lee->workspace_id))->toHaveCount(1);
});

it('only lets a GitHub App deploy sites in its own workspace', function () {
    $panel = Workspace::find(Workspace::primaryId());
    $lee = separateOwner();
    appFor($panel, 'panel-secret');
    appFor($lee->workspace, 'lee-secret');

    $panelSite = Site::factory()->create(['repository' => 'acme/shop', 'branch' => 'main']);
    $leeServer = Server::factory()->create(['workspace_id' => $lee->workspace_id]);
    $leeSite = Site::factory()->create(['server_id' => $leeServer->id, 'repository' => 'acme/shop', 'branch' => 'main']);

    $body = json_encode(['ref' => 'refs/heads/main', 'after' => 'abc123', 'repository' => ['full_name' => 'acme/shop'], 'head_commit' => ['message' => 'Go', 'author' => ['name' => 'Dev']]]);

    $this->call('POST', '/webhooks/github', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'lee-secret'),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(202)->assertJson(['deployments' => 1]);

    expect(Deployment::sole()->site_id)->toBe($leeSite->id)
        ->and($panelSite->deployments()->count())->toBe(0);

    $this->call('POST', '/webhooks/github', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'nobody'),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertUnauthorized();
});
