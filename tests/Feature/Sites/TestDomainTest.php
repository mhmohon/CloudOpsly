<?php

use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Sites\Dns;
use App\Sites\DomainChanged;
use App\Sites\SiteNaming;
use App\Sites\SiteScripts;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->app->instance(SshConnector::class, new FakeSshConnector);
    $this->dnsAnswer = [];
    $this->app->instance(Dns::class, new class($this) extends Dns
    {
        public function __construct(private object $test) {}

        public function addresses(string $domain): array
        {
            return $this->test->dnsAnswer;
        }
    });
    $this->server = Server::factory()->create([
        'ip_address' => '203.0.113.10',
        'status' => ServerStatus::Active,
        'software' => ['nginx' => '1.24.0', 'php' => ['8.4' => '8.4.28'], 'mysql' => '8.0.46'],
    ]);
    $this->actingAs(User::factory()->create());
});

function testDomainForm(array $overrides = []): array
{
    return [
        'server_id' => test()->server->id,
        'type' => 'laravel',
        'domain_mode' => 'test',
        'domain' => 'ignored.example.com',
        'repository' => 'acme/shop',
        'branch' => 'main',
        'php_version' => '8.4',
        'web_directory' => 'public',
        'database' => 'mysql',
        ...$overrides,
    ];
}

it('creates a site on a test domain that needs no DNS', function () {
    $this->post(route('sites.store'), testDomainForm())->assertRedirect();

    $site = Site::sole();
    expect($site->domain)->toBe('shop.203-0-113-10.sslip.io')
        ->and($site->hasTestDomain())->toBeTrue()
        ->and($site->directory)->toBe('shop.203-0-113-10.sslip.io')
        ->and($site->system_user)->toBe('shop')
        ->and($site->database->name)->toBe('shop');

    // A public IP can get a certificate for its test domain straight away.
    expect(Task::find($site->setup_task_id)->script)->toContain('certbot certonly');
});

it('uses the given name and avoids taken test domains', function () {
    Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'staging.203-0-113-10.sslip.io']);

    $this->post(route('sites.store'), testDomainForm(['test_label' => 'Staging']))->assertRedirect();

    expect(Site::latest('id')->first()->domain)->toBe('staging-2.203-0-113-10.sslip.io');
});

it('does not try SSL for a test domain on a private IP', function () {
    $this->server->update(['ip_address' => '192.168.1.20']);

    $this->post(route('sites.store'), testDomainForm())->assertRedirect();

    $site = Site::sole();
    expect($site->domain)->toBe('shop.192-168-1-20.sslip.io')
        ->and(Task::find($site->setup_task_id)->script)->not->toContain('certbot certonly');
});

it('explains that test domains need IPv4', function () {
    $this->server->update(['ip_address' => '2001:db8::10']);

    $this->post(route('sites.store'), testDomainForm())
        ->assertSessionHasErrors(['domain' => 'A test domain needs a server with an IPv4 address. Enter a live domain instead.']);
});

it('goes live: moves the site to its real domain and keeps the folder', function () {
    $site = Site::factory()->create([
        'server_id' => $this->server->id,
        'type' => SiteType::WordPress,
        'status' => SiteStatus::Active,
        'domain' => 'blog.203-0-113-10.sslip.io',
        'directory' => null,
        'aliases' => ['www.blog.example.com'],
        'ssl_status' => 'issued',
    ]);
    $oldRoot = $site->rootPath();

    $this->put(route('sites.domain', $site), ['domain' => 'Blog.Example.com'])->assertRedirect();

    $task = Task::latest('id')->sole();
    expect($site->fresh()->domain)->toBe('blog.203-0-113-10.sslip.io')
        ->and($site->fresh()->rootPath())->toBe($oldRoot)
        ->and($task->meta['domain'])->toBe('blog.example.com')
        ->and($task->script)
        ->toContain("DOMAIN='blog.example.com'")
        ->toContain("OLD_DOMAIN='blog.203-0-113-10.sslip.io'")
        ->toContain("SITE_DIR='blog.203-0-113-10.sslip.io'")
        ->toContain('search-replace "//$OLD_DOMAIN" "//$DOMAIN"')
        ->toContain('server_name blog.example.com www.blog.example.com;')
        // HTTPS is chosen on the server, and the new domain has no certificate yet.
        ->toContain('/etc/letsencrypt/live/blog.example.com/fullchain.pem');

    // Only once the server has switched does the panel use the new domain.
    $task->update(['status' => TaskStatus::Succeeded]);
    app(DomainChanged::class)->handle($task);

    $site->refresh();
    expect($site->domain)->toBe('blog.example.com')
        ->and($site->hasTestDomain())->toBeFalse()
        ->and($site->rootPath())->toBe($oldRoot)
        ->and($site->ssl_status)->toBe('none')
        ->and(Task::count())->toBe(1);
});

it('issues SSL after going live once the DNS points to the server', function () {
    $this->dnsAnswer = ['203.0.113.10'];
    $site = Site::factory()->create(['server_id' => $this->server->id, 'status' => SiteStatus::Active, 'domain' => 'shop.203-0-113-10.sslip.io']);

    $this->put(route('sites.domain', $site), ['domain' => 'shop.example.com']);
    $task = Task::sole();
    $task->update(['status' => TaskStatus::Succeeded]);
    app(DomainChanged::class)->handle($task);

    expect($site->fresh()->ssl_status)->toBe('pending')
        ->and(Task::latest('id')->first()->name)->toBe('Issue SSL for shop.example.com');
});

it('keeps the old domain when the switch fails', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id, 'status' => SiteStatus::Active, 'domain' => 'shop.203-0-113-10.sslip.io']);

    $this->put(route('sites.domain', $site), ['domain' => 'shop.example.com']);
    $task = Task::sole();
    $task->update(['status' => TaskStatus::Failed]);
    app(DomainChanged::class)->handle($task);

    expect($site->fresh()->domain)->toBe('shop.203-0-113-10.sslip.io');
});

it('refuses a domain another site uses', function () {
    Site::factory()->create(['domain' => 'other.example.com', 'aliases' => ['taken.example.com']]);
    $site = Site::factory()->create(['server_id' => $this->server->id, 'status' => SiteStatus::Active]);

    $this->put(route('sites.domain', $site), ['domain' => 'taken.example.com'])
        ->assertSessionHasErrors(['domain' => 'Another site already uses this domain.']);
    $this->put(route('sites.domain', $site), ['domain' => 'https://x.com'])->assertSessionHasErrors('domain');

    expect(Task::count())->toBe(0);
});

it('makes test domains only from safe labels', function () {
    $server = Server::factory()->make(['ip_address' => '198.51.100.7']);

    expect(SiteNaming::testDomain('My Shop!', $server))->toBe('my-shop.198-51-100-7.sslip.io')
        ->and(SiteNaming::testDomain('---', $server))->toBe('site.198-51-100-7.sslip.io')
        ->and(preg_match(SiteNaming::DOMAIN_PATTERN, (string) SiteNaming::testDomain(str_repeat('a', 80), $server)))->toBe(1);
});

it('switches Laravel APP_URL to https when SSL is issued', function () {
    $site = Site::factory()->create(['server_id' => $this->server->id, 'type' => SiteType::Laravel, 'status' => SiteStatus::Active, 'domain' => 'shop.example.com']);

    $script = SiteScripts::ssl($site)->contents;

    expect($script)->toContain('set_env "$SITE_ROOT/shared/.env" APP_URL "https://$DOMAIN"');
});
