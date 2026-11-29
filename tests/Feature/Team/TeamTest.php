<?php

use App\Enums\UserRole;
use App\Mail\TeamInvitation;
use App\Models\Invitation;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Mail::fake();
});

function inviteLink(): string
{
    return (string) session('invite_link')['url'];
}

it('lets an admin invite someone, who joins with the role they were given', function () {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)
        ->post(route('team.invite'), ['email' => 'Sam@Example.com', 'role' => 'user'])
        ->assertRedirect();

    Mail::assertSent(TeamInvitation::class, fn (TeamInvitation $mail) => $mail->hasTo('sam@example.com'));
    $url = inviteLink();
    $invitation = Invitation::sole();
    expect($invitation->email)->toBe('sam@example.com')
        ->and($invitation->role)->toBe(UserRole::User)
        // Only the hash is stored.
        ->and($url)->not->toContain($invitation->token_hash);

    auth()->logout();
    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->component('invitations/accept')
        ->where('email', 'sam@example.com')
        ->where('role', 'User')
        ->where('invalid', false));

    $token = basename(parse_url($url, PHP_URL_PATH));
    $this->post(route('invitations.accept', $token), [
        'name' => 'Sam', 'password' => 'a-good-password-1', 'password_confirmation' => 'a-good-password-1',
    ])->assertRedirect(route('dashboard'));

    $sam = User::where('email', 'sam@example.com')->sole();
    expect($sam->role)->toBe(UserRole::User)
        ->and($sam->email_verified_at)->not->toBeNull()
        ->and(Invitation::count())->toBe(0);
    $this->assertAuthenticatedAs($sam);

    // The link works once.
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('invalid', true));
});

it('refuses expired links and people already on the team', function () {
    $admin = User::factory()->create();
    [, $token] = Invitation::issue('late@example.com', UserRole::User, $admin);
    Invitation::query()->update(['expires_at' => now()->subMinute()]);

    $this->post(route('invitations.accept', $token), [
        'name' => 'Late', 'password' => 'a-good-password-1', 'password_confirmation' => 'a-good-password-1',
    ])->assertStatus(410);

    $this->actingAs($admin)->post(route('team.invite'), ['email' => $admin->email, 'role' => 'user'])
        ->assertSessionHasErrors(['email' => 'This person is already on the team.']);
    $this->post(route('team.invite'), ['email' => 'x@example.com', 'role' => 'owner'])->assertSessionHasErrors('role');
});

it('makes a new link replace the old one', function () {
    $admin = User::factory()->create();
    [$invitation, $old] = Invitation::issue('sam@example.com', UserRole::Admin, $admin);

    $this->actingAs($admin)->post(route('team.invitations.resend', $invitation))->assertRedirect();

    expect(Invitation::findByToken($old))->toBeNull()
        ->and(Invitation::count())->toBe(1);
    Mail::assertSent(TeamInvitation::class);
});

it('lets admins change roles and remove people, but never the owner or themselves', function () {
    $owner = User::factory()->owner()->create();
    $admin = User::factory()->create();
    $member = User::factory()->member()->create();

    $this->actingAs($admin)->put(route('team.members.role', $member), ['role' => 'admin'])->assertRedirect();
    expect($member->fresh()->role)->toBe(UserRole::Admin);

    $this->put(route('team.members.role', $owner), ['role' => 'user'])->assertForbidden();
    $this->put(route('team.members.role', $admin), ['role' => 'user'])->assertForbidden();
    $this->delete(route('team.members.remove', $owner))->assertForbidden();

    $this->delete(route('team.members.remove', $member))->assertRedirect();
    expect(User::find($member->id))->toBeNull()
        ->and($owner->fresh()->role)->toBe(UserRole::Owner);
});

it('shows the team to everyone, but only admins manage it', function () {
    $member = User::factory()->member()->create();
    Invitation::issue('waiting@example.com', UserRole::User, null);

    $this->actingAs($member)->get(route('team.index'))->assertInertia(fn (Assert $page) => $page
        ->component('settings/team')
        ->has('members', 1)
        ->where('invitations', [])
        ->where('auth.isAdmin', false));

    $this->post(route('team.invite'), ['email' => 'x@example.com', 'role' => 'user'])->assertForbidden();
    $this->delete(route('team.members.remove', User::factory()->create()))->assertForbidden();
});

it('lets users use servers and sites, but not add, remove, wipe or restart servers or change settings', function () {
    $member = User::factory()->member()->create();
    $server = Server::factory()->create();
    $site = Site::factory()->create(['server_id' => $server->id]);
    $this->actingAs($member);

    $this->get(route('servers.index'))->assertOk();
    $this->get(route('servers.show', $server))->assertOk();
    $this->get(route('sites.show', $site))->assertOk();
    $this->get(route('sites.create'))->assertOk();
    $this->get(route('databases.index'))->assertOk();

    $this->get(route('servers.create'))->assertForbidden();
    $this->post(route('servers.store'), [])->assertForbidden();
    $this->delete(route('servers.destroy', $server), ['confirm_name' => $server->name])->assertForbidden();
    $this->post(route('servers.wipe', $server), [])->assertForbidden();
    $this->post(route('servers.restart', $server), [])->assertForbidden();
    $this->post(route('servers.storage.clean', $server), [])->assertForbidden();
    $this->delete(route('sites.destroy', $site))->assertForbidden();
    $this->get(route('github.show'))->assertForbidden();
    $this->get(route('ssh-keys.edit'))->assertForbidden();

    expect(Server::find($server->id))->not->toBeNull()
        ->and(Site::find($site->id))->not->toBeNull();
});

it('still shows the new-server page to admins', function () {
    $this->actingAs(User::factory()->create())->get(route('servers.create'))
        ->assertInertia(fn (Assert $page) => $page->component('servers/create'));
});

it('keeps the owner from deleting their account', function () {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasErrors('password');
    expect(User::find($owner->id))->not->toBeNull();
});

it('seeds the owner and a teammate of each role, and can run again', function () {
    $old = User::factory()->owner()->create(['email' => 'first@example.com']);

    $this->seed(UserSeeder::class);
    $hash = User::where('email', 'mhmosharrf@gmail.com')->value('password');
    $this->seed(UserSeeder::class);

    expect(User::where('email', 'mhmosharrf@gmail.com')->value('role'))->toBe(UserRole::Owner)
        ->and(User::where('email', 'mhmosharrf@gmail.com')->value('password'))->toBe($hash)
        ->and(User::where('email', 'admin@example.com')->value('role'))->toBe(UserRole::Admin)
        ->and(User::where('email', 'user@example.com')->value('role'))->toBe(UserRole::User)
        ->and($old->fresh()->role)->toBe(UserRole::Admin)
        ->and(User::where('role', UserRole::Owner)->count())->toBe(1);
});

it('builds the link on the Public URL, so people elsewhere can open it', function () {
    Setting::put(Setting::PUBLIC_URL, 'https://panel.example.com/');

    expect(Invitation::url('abc'))->toBe('https://panel.example.com/invitations/abc');
});
