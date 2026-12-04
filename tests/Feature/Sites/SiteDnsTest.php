<?php

use App\Dns\CloudflareSettings;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Sites\Dns;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

const CF = 'https://api.cloudflare.com/client/v4';
const TOKEN = 'cf_token_abcdefghijklmnopqrstuvwxyz0123';

/**
 * DNS that answers with fixed records and nameservers.
 *
 * @param  list<string>  $a
 * @param  array<string, list<string>>  $nameservers
 */
function dnsWith(array $a, array $nameservers = []): Dns
{
    return new class($a, $nameservers) extends Dns
    {
        /**
         * @param  list<string>  $a
         * @param  array<string, list<string>>  $ns
         */
        public function __construct(private array $a, private array $ns) {}

        public function records(string $domain): array
        {
            return ['a' => $this->a, 'aaaa' => [], 'cname' => null];
        }

        public function nameservers(string $zone): array
        {
            return $this->ns[$zone] ?? [];
        }
    };
}

/**
 * A fake Cloudflare API holding the records given, which records what is changed.
 *
 * @param  list<array<string, mixed>>  $records
 */
function fakeCloudflare(array $records, string $zone = 'example.com'): void
{
    Http::fake(function (Request $request) use ($records, $zone) {
        $url = $request->url();

        if (str_starts_with($url, CF.'/zones?') || $url === CF.'/zones') {
            $name = $request->data()['name'] ?? null;

            return Http::response([
                'success' => true,
                'result' => $name === null || $name === $zone ? [['id' => 'zone-1', 'name' => $zone]] : [],
                'result_info' => ['total_count' => 1],
            ]);
        }

        if (str_contains($url, '/dns_records') && $request->method() === 'GET') {
            $name = $request->data()['name'] ?? null;

            return Http::response(['success' => true, 'result' => array_values(array_filter($records, fn ($r) => $r['name'] === $name))]);
        }

        return Http::response(['success' => true, 'result' => ['id' => 'new']]);
    });
}

beforeEach(function () {
    $this->site = Site::factory()->create(['domain' => 'shop.example.com', 'aliases' => ['www.shop.example.com']]);
    $this->site->server->update(['ip_address' => '77.216.136.49']);
});

it('names the company that hosts a domain\'s DNS', function () {
    $dns = dnsWith([], ['example.com' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com']]);

    expect($dns->host('shop.example.com'))->toBe([
        'zone' => 'example.com',
        'nameservers' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'],
        'name' => 'Cloudflare',
        'url' => 'https://dash.cloudflare.com',
    ])
        ->and(Dns::provider(['ns01.domaincontrol.com'])['name'])->toBe('GoDaddy')
        ->and(Dns::provider(['dns1.registrar-servers.com'])['name'])->toBe('Namecheap')
        ->and(Dns::provider(['ns-12.awsdns-01.com'])['name'])->toBe('Amazon Route 53')
        ->and(Dns::provider(['ns1.example.net']))->toBe(['name' => null, 'url' => null])
        ->and($dns->host('nowhere.test'))->toBeNull();
});

it('shows a proxied domain as behind Cloudflare, with its DNS host', function () {
    $this->app->instance(Dns::class, dnsWith(['162.159.44.187', '172.64.35.187'], ['example.com' => ['ada.ns.cloudflare.com']]));

    $this->actingAs(User::factory()->member()->create())
        ->get(route('sites.show', $this->site))
        ->assertInertia(fn (Assert $page) => $page
            // Looked up just after the page, so slow DNS never holds it up.
            ->missing('dns')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('dns.status', 'proxied')
                ->where('dns.points_here', false)
                ->where('dns.host.name', 'Cloudflare')
                ->where('dns.cloudflare_connected', false)));
});

it('checks a Cloudflare token before saving it, and keeps it encrypted', function () {
    $admin = User::factory()->create();
    $valid = false;
    Http::fake([CF.'/zones*' => function () use (&$valid) {
        return $valid
            ? Http::response(['success' => true, 'result' => [], 'result_info' => ['total_count' => 3]])
            : Http::response(['success' => false, 'errors' => [['code' => 1000, 'message' => 'Invalid API Token']]], 403);
    }]);

    $this->actingAs($admin)->put(route('dns.update'), ['cloudflare_token' => TOKEN])
        ->assertSessionHasErrors(['cloudflare_token' => 'Cloudflare did not accept the token: Invalid API Token. It needs Zone → DNS → Edit and Zone → Zone → Read.']);
    expect(CloudflareSettings::token())->toBeNull();

    $valid = true;
    $this->put(route('dns.update'), ['cloudflare_token' => TOKEN])->assertSessionHasNoErrors();

    expect(CloudflareSettings::token())->toBe(TOKEN)
        ->and(Setting::query()->where('key', 'like', '%cloudflare_token')->value('value'))->not->toContain(TOKEN);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.TOKEN));

    $this->get(route('dns.edit'))->assertInertia(fn (Assert $page) => $page->where('cloudflare', true)->missing('token'));

    // Only owners and admins.
    $this->actingAs(User::factory()->member()->create())->put(route('dns.update'), ['cloudflare_token' => TOKEN])->assertForbidden();
});

it('points the domain and its aliases at the server through Cloudflare', function () {
    $this->actingAs(User::factory()->create());
    CloudflareSettings::save(TOKEN);
    fakeCloudflare([
        ['id' => 'a-old', 'type' => 'A', 'name' => 'shop.example.com', 'content' => '203.0.113.9', 'proxied' => true],
        ['id' => 'aaaa-old', 'type' => 'AAAA', 'name' => 'shop.example.com', 'content' => '2001:db8::9', 'proxied' => true],
        ['id' => 'cname-www', 'type' => 'CNAME', 'name' => 'www.shop.example.com', 'content' => 'old-host.example.net', 'proxied' => false],
    ]);

    $plans = $this->getJson(route('sites.dns.show', $this->site))->assertOk()->json('plans');

    expect($plans[0])->toMatchArray(['name' => 'shop.example.com', 'zone' => 'example.com', 'proxied' => true, 'points_here' => false])
        ->and($plans[0]['changes'])->toBe([
            ['action' => 'update', 'type' => 'A', 'content' => '77.216.136.49', 'id' => 'a-old', 'from' => '203.0.113.9'],
            ['action' => 'delete', 'type' => 'AAAA', 'content' => '2001:db8::9', 'id' => 'aaaa-old'],
        ])
        ->and($plans[1]['changes'])->toBe([
            ['action' => 'create', 'type' => 'A', 'content' => '77.216.136.49'],
            ['action' => 'delete', 'type' => 'CNAME', 'content' => 'old-host.example.net', 'id' => 'cname-www'],
        ]);

    $this->putJson(route('sites.dns.update', $this->site), ['proxied' => false])->assertOk();

    $changes = collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $r) => $r->method() !== 'GET')
        ->map(fn (Request $r) => $r->method().' '.str_replace(CF.'/zones/zone-1/dns_records', '', $r->url()).' '.json_encode($r->data()))
        ->values()->all();

    expect($changes)->toBe([
        'PUT /a-old {"type":"A","name":"shop.example.com","content":"77.216.136.49","ttl":1,"proxied":false}',
        'DELETE /aaaa-old []',
        // The CNAME has to go before an A record can take its name.
        'DELETE /cname-www []',
        'POST  {"type":"A","name":"www.shop.example.com","content":"77.216.136.49","ttl":1,"proxied":false}',
    ]);
});

it('leaves DNS changes to owners and admins, and needs Cloudflare connected', function () {
    $this->actingAs(User::factory()->member()->create())
        ->putJson(route('sites.dns.update', $this->site))->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->putJson(route('sites.dns.update', $this->site))
        ->assertStatus(422)
        ->assertJsonPath('message', 'Connect Cloudflare in Settings → DNS first.');

    $this->getJson(route('sites.dns.show', $this->site))->assertJson(['connected' => false, 'plans' => []]);
});

it('says when the token cannot see the domain', function () {
    $this->actingAs(User::factory()->create());
    CloudflareSettings::save(TOKEN);
    fakeCloudflare([], zone: 'other.com');

    $this->putJson(route('sites.dns.update', $this->site))
        ->assertStatus(422)
        ->assertJsonPath('message', "This Cloudflare token can't see a domain that shop.example.com belongs to. Add the domain to Cloudflare, or give the token access to it.");

    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});
