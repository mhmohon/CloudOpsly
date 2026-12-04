<?php

use App\Dns\CloudflareSettings;
use App\Dns\DnsProviders;
use App\Dns\Registry;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Sites\Dns;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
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

        public function answers(string $zone, array $nameservers): bool
        {
            return ($this->ns[$zone] ?? []) !== [];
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

/**
 * A registry that holds the record given for every name, or nothing.
 *
 * @param  array{domain: string, registrar: string|null, registrar_url: string|null, nameservers: list<string>, status: list<string>}|null  $record
 */
function registryWith(?array $record): void
{
    app()->instance(Registry::class, new class($record) extends Registry
    {
        /** @param array{domain: string, registrar: string|null, registrar_url: string|null, nameservers: list<string>, status: list<string>}|null $record */
        public function __construct(private ?array $record) {}

        public function lookup(string $name): ?array
        {
            return $this->record;
        }
    });
}

beforeEach(function () {
    // No test asks a real registry.
    registryWith(null);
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

    $this->actingAs($admin)->put(route('dns.update', 'cloudflare'), ['cloudflare_token' => TOKEN])
        ->assertSessionHasErrors(['cloudflare_token' => 'Cloudflare did not accept the token: Invalid API Token. It needs Zone → DNS → Edit and Zone → Zone → Read.']);
    expect(CloudflareSettings::token())->toBeNull();

    $valid = true;
    $this->put(route('dns.update', 'cloudflare'), ['cloudflare_token' => TOKEN])->assertSessionHasNoErrors();

    expect(CloudflareSettings::token())->toBe(TOKEN)
        ->and(Setting::query()->where('key', 'like', '%cloudflare_token')->value('value'))->not->toContain(TOKEN);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.TOKEN));

    $this->get(route('dns.edit'))->assertInertia(fn (Assert $page) => $page->where('cloudflare', true)->missing('token'));

    // Only owners and admins.
    $this->actingAs(User::factory()->member()->create())->put(route('dns.update', 'cloudflare'), ['cloudflare_token' => TOKEN])->assertForbidden();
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
        ->assertJsonPath('message', 'Connect the domain’s DNS provider in Settings → DNS first.');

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

const HG = 'https://developers.hostinger.com/api';
const HG_TOKEN = 'hg_token_abcdefghijklmnopqrstuvwxyz0123';
const NC = 'https://api.namecheap.com/xml.response';

/** The registry's view of a domain registered at Namecheap but pointed at Hostinger's nameservers. */
function pointedAtHostinger(string $registrar = 'NameCheap, Inc.'): array
{
    return [
        'domain' => 'example.com', 'registrar' => $registrar, 'registrar_url' => 'http://www.namecheap.com',
        'nameservers' => ['aurora.dns-parking.com', 'nebula.dns-parking.com'], 'status' => ['client transfer prohibited'],
    ];
}

function namecheapXml(string $inner, string $status = 'OK'): string
{
    return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="'.$status.'" xmlns="http://api.namecheap.com/xml.response"><Errors />'
        .$inner.'<Server>API01</Server></ApiResponse>';
}

/**
 * A fake Namecheap account holding example.com, on its own DNS or not, which records the
 * commands sent.
 *
 * @param  array<int, array<string, mixed>>  $sent
 */
function fakeNamecheap(bool &$ours, array &$sent, string $setHostsResult = 'true'): void
{
    Http::fake([NC => function (Request $request) use (&$ours, &$sent, $setHostsResult) {
        $data = $request->data();
        $sent[] = $data;
        $command = '<CommandResponse Type="'.$data['Command'].'">';

        return Http::response(namecheapXml($command.match ($data['Command']) {
            'namecheap.domains.getList' => '<DomainGetListResult /><Paging><TotalItems>4</TotalItems></Paging>',
            'namecheap.domains.dns.getList' => $ours
                ? '<DomainDNSGetListResult Domain="example.com" IsUsingOurDNS="true"><Nameserver>dns1.registrar-servers.com</Nameserver><Nameserver>dns2.registrar-servers.com</Nameserver></DomainDNSGetListResult>'
                : '<DomainDNSGetListResult Domain="example.com" IsUsingOurDNS="false"><Nameserver>aurora.dns-parking.com</Nameserver><Nameserver>nebula.dns-parking.com</Nameserver></DomainDNSGetListResult>',
            'namecheap.domains.dns.setDefault' => (function () use (&$ours) {
                $ours = true;

                return '<DomainDNSSetDefaultResult Domain="example.com" Updated="true" />';
            })(),
            'namecheap.domains.dns.getHosts' => '<DomainDNSGetHostsResult Domain="example.com" EmailType="MX" IsUsingOurDNS="true">'
                .'<host HostId="1" Name="@" Type="MX" Address="mail.example.com." MXPref="10" TTL="1800" IsActive="true" />'
                .'<host HostId="2" Name="@" Type="TXT" Address="v=spf1 include:mail.example.com ~all" MXPref="10" TTL="3600" IsActive="true" />'
                .'<host HostId="3" Name="shop" Type="A" Address="203.0.113.9" MXPref="10" TTL="1800" IsActive="true" />'
                .'</DomainDNSGetHostsResult>',
            'namecheap.domains.dns.setHosts' => '<DomainDNSSetHostsResult Domain="example.com" IsSuccess="'.$setHostsResult.'" />',
        }.'</CommandResponse>'));
    }]);
}

it('reads the registrar, nameservers and status from the domain\'s registry', function () {
    $this->app->forgetInstance(Registry::class);
    Http::fake([
        Registry::BOOTSTRAP => Http::response(['services' => [[['com'], ['http://old.example/', 'https://rdap.example/com/v1/']]]]),
        'https://rdap.example/com/v1/domain/shop.example.com' => Http::response(['errorCode' => 404], 404),
        'https://rdap.example/com/v1/domain/example.com' => Http::response([
            'objectClassName' => 'domain', 'ldhName' => 'EXAMPLE.COM', 'status' => ['client hold'],
            'nameservers' => [['ldhName' => 'NEBULA.DNS-PARKING.COM'], ['ldhName' => 'AURORA.DNS-PARKING.COM.']],
            'entities' => [[
                'roles' => ['registrar'],
                'vcardArray' => ['vcard', [['version', [], 'text', '4.0'], ['fn', [], 'text', 'NameCheap, Inc.']]],
                'links' => [['href' => 'https://rdap.namecheap.com/'], ['href' => 'http://www.namecheap.com']],
            ]],
        ]),
    ]);

    $record = app(Registry::class)->lookup('shop.example.com');

    expect($record)->toBe([
        'domain' => 'example.com',
        'registrar' => 'NameCheap, Inc.',
        'registrar_url' => 'http://www.namecheap.com',
        'nameservers' => ['aurora.dns-parking.com', 'nebula.dns-parking.com'],
        'status' => ['client hold'],
    ])
        ->and(Registry::held($record))->toBeTrue()
        ->and(Dns::registrar('NameCheap, Inc.'))->toBe(['name' => 'Namecheap', 'url' => 'https://ap.www.namecheap.com/domains/list/'])
        ->and(Dns::registrar('HOSTINGER operations, UAB')['name'] ?? null)->toBe('Hostinger')
        ->and(Dns::registrar('MarkMonitor Inc.'))->toBeNull();
});

it('says why a domain does not resolve, and who could fix it', function () {
    registryWith(pointedAtHostinger());
    // The nameservers answer nothing.
    $this->app->instance(Dns::class, dnsWith([]));
    $this->actingAs(User::factory()->create());

    $dns = fn () => $this->get(route('sites.show', $this->site))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
            ->where('dns.status', 'none')
            ->where('dns.registration', [
                'domain' => 'example.com', 'registrar' => 'Namecheap',
                'registrar_url' => 'https://ap.www.namecheap.com/domains/list/', 'problem' => 'not-answering',
            ])
            // Named from the registry, as the nameservers themselves don't answer.
            ->where('dns.host.name', 'Hostinger')
            ->where('dns.host.nameservers', ['aurora.dns-parking.com', 'nebula.dns-parking.com'])
            ->etc()));

    $dns()->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
        ->where('dns.provider', null)
        ->where('dns.suggest', ['key' => 'namecheap', 'label' => 'Namecheap'])
        ->etc()));

    DnsProviders::save('hostinger', ['token' => HG_TOKEN]);
    $dns()->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
        ->where('dns.provider', ['key' => 'hostinger', 'label' => 'Hostinger', 'proxies' => false])
        ->etc()));

    registryWith([...pointedAtHostinger(), 'status' => ['client hold']]);
    Cache::flush();
    $dns = $this->get(route('sites.show', $this->site));
    $dns->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
        ->where('dns.registration.problem', 'held')->etc()));
});

it('picks the provider that can change the records, and the one to connect', function () {
    $hostinger = ['name' => 'Hostinger'];
    $broken = ['registrar' => 'Namecheap', 'problem' => 'not-answering'];

    expect(DnsProviders::choose($hostinger, $broken, []))->toBe(['use' => null, 'suggest' => 'namecheap'])
        ->and(DnsProviders::choose($hostinger, $broken, ['hostinger']))->toBe(['use' => 'hostinger', 'suggest' => null])
        // Namecheap can move the domain back to DNS that answers.
        ->and(DnsProviders::choose($hostinger, $broken, ['hostinger', 'namecheap']))->toBe(['use' => 'namecheap', 'suggest' => null])
        ->and(DnsProviders::choose($hostinger, ['registrar' => 'Namecheap', 'problem' => null], ['namecheap']))->toBe(['use' => null, 'suggest' => 'hostinger'])
        ->and(DnsProviders::choose(['name' => 'Cloudflare'], null, ['hostinger']))->toBe(['use' => null, 'suggest' => 'cloudflare'])
        ->and(DnsProviders::choose(null, null, ['cloudflare']))->toBe(['use' => 'cloudflare', 'suggest' => null])
        ->and(DnsProviders::choose(['name' => 'GoDaddy'], null, ['cloudflare']))->toBe(['use' => null, 'suggest' => null]);
});

it('points the domain at the server through Hostinger, leaving its other records', function () {
    $this->actingAs(User::factory()->create());
    registryWith([...pointedAtHostinger('HOSTINGER operations, UAB'), 'registrar_url' => null]);
    $this->app->instance(Dns::class, dnsWith(['203.0.113.9'], ['example.com' => ['aurora.dns-parking.com', 'nebula.dns-parking.com']]));
    DnsProviders::save('hostinger', ['token' => HG_TOKEN]);
    Http::fake([HG.'/dns/v1/zones/example.com' => fn (Request $request) => $request->method() === 'GET'
        ? Http::response([
            ['name' => 'shop', 'type' => 'A', 'ttl' => 300, 'records' => [['content' => '203.0.113.9', 'is_disabled' => false]]],
            ['name' => 'shop', 'type' => 'AAAA', 'ttl' => 300, 'records' => [['content' => '2001:db8::9', 'is_disabled' => false]]],
            ['name' => 'www.shop', 'type' => 'CNAME', 'ttl' => 300, 'records' => [['content' => 'old-host.example.net.', 'is_disabled' => false]]],
            ['name' => '@', 'type' => 'MX', 'ttl' => 300, 'records' => [['content' => 'mail.example.com.', 'is_disabled' => false]]],
        ])
        : Http::response(['message' => 'Request accepted'])]);

    $plans = $this->getJson(route('sites.dns.show', $this->site))->assertOk()->assertJsonPath('provider', 'Hostinger')->json('plans');

    expect($plans[0]['changes'])->toBe([
        ['action' => 'update', 'type' => 'A', 'content' => '77.216.136.49', 'id' => 'A:203.0.113.9', 'from' => '203.0.113.9'],
        ['action' => 'delete', 'type' => 'AAAA', 'content' => '2001:db8::9', 'id' => 'AAAA:2001:db8::9'],
    ])
        ->and($plans[1]['changes'])->toBe([
            ['action' => 'create', 'type' => 'A', 'content' => '77.216.136.49'],
            ['action' => 'delete', 'type' => 'CNAME', 'content' => 'old-host.example.net', 'id' => 'CNAME:old-host.example.net'],
        ]);

    $this->putJson(route('sites.dns.update', $this->site))->assertOk();

    $writes = collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $r) => $r->method() !== 'GET')
        ->map(fn (Request $r) => $r->method().' '.json_encode($r->data()))
        ->values()->all();

    expect($writes)->toBe([
        'DELETE {"filters":[{"name":"www.shop","type":"CNAME"}]}',
        'PUT {"overwrite":true,"zone":[{"name":"shop","type":"A","ttl":300,"records":[{"content":"77.216.136.49"}]},{"name":"www.shop","type":"A","ttl":300,"records":[{"content":"77.216.136.49"}]}]}',
        'DELETE {"filters":[{"name":"shop","type":"AAAA"}]}',
    ]);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.HG_TOKEN));
});

it('says when the Hostinger account has no DNS settings for the domain', function () {
    $this->actingAs(User::factory()->create());
    registryWith(pointedAtHostinger());
    $this->app->instance(Dns::class, dnsWith([]));
    DnsProviders::save('hostinger', ['token' => HG_TOKEN]);
    Http::fake([HG.'/*' => Http::response(['message' => 'Not found', 'correlation_id' => 'x'], 404)]);

    $this->putJson(route('sites.dns.update', $this->site))
        ->assertStatus(422)
        ->assertJsonPath('message', 'This Hostinger account has no DNS settings for example.com. Add the domain in hPanel (Domains → Add domain), then try again.');
});

it('moves a domain whose nameservers do not answer back to Namecheap, keeping its records', function () {
    $this->actingAs(User::factory()->create());
    registryWith(pointedAtHostinger());
    $this->app->instance(Dns::class, dnsWith([]));
    DnsProviders::save('namecheap', ['api_user' => 'ada', 'api_key' => str_repeat('k', 32), 'client_ip' => '198.51.100.7']);
    $ours = false;
    $sent = [];
    fakeNamecheap($ours, $sent);

    $plans = $this->getJson(route('sites.dns.show', $this->site))->assertOk()->assertJsonPath('provider', 'Namecheap')->json('plans');

    expect($plans[0])->toMatchArray([
        'zone' => 'example.com', 'points_here' => false,
        'nameservers_from' => ['aurora.dns-parking.com', 'nebula.dns-parking.com'],
        'changes' => [['action' => 'create', 'type' => 'A', 'content' => '77.216.136.49']],
    ]);

    $sent = [];
    $this->putJson(route('sites.dns.update', $this->site))->assertOk();

    expect(array_column($sent, 'Command'))->toBe([
        // Worked out again first, then moved, read again and written.
        'namecheap.domains.dns.getList',
        'namecheap.domains.dns.setDefault',
        'namecheap.domains.dns.getList',
        'namecheap.domains.dns.getHosts',
        'namecheap.domains.dns.setHosts',
        // The plans the dialog shows afterwards.
        'namecheap.domains.dns.getList',
        'namecheap.domains.dns.getHosts',
    ]);

    $set = collect($sent)->firstWhere('Command', 'namecheap.domains.dns.setHosts');

    expect($set)->toMatchArray([
        'ApiUser' => 'ada', 'UserName' => 'ada', 'ClientIp' => '198.51.100.7', 'SLD' => 'example', 'TLD' => 'com', 'EmailType' => 'MX',
        // Mail stays.
        'HostName1' => '@', 'RecordType1' => 'MX', 'Address1' => 'mail.example.com.', 'MXPref1' => '10', 'TTL1' => '1800',
        'HostName2' => '@', 'RecordType2' => 'TXT', 'Address2' => 'v=spf1 include:mail.example.com ~all', 'TTL2' => '3600',
        // The old A record is replaced.
        'HostName3' => 'shop', 'RecordType3' => 'A', 'Address3' => '77.216.136.49',
        'HostName4' => 'www.shop', 'RecordType4' => 'A', 'Address4' => '77.216.136.49',
    ])
        ->and($set)->not->toHaveKey('HostName5')
        ->and($set)->not->toHaveKey('MXPref2');
});

it('says when Namecheap refuses the records', function () {
    $this->actingAs(User::factory()->create());
    registryWith([...pointedAtHostinger(), 'nameservers' => ['dns1.registrar-servers.com', 'dns2.registrar-servers.com']]);
    $this->app->instance(Dns::class, dnsWith(['203.0.113.9'], ['example.com' => ['dns1.registrar-servers.com']]));
    DnsProviders::save('namecheap', ['api_user' => 'ada', 'api_key' => str_repeat('k', 32), 'client_ip' => '198.51.100.7']);
    $ours = true;
    $sent = [];
    fakeNamecheap($ours, $sent, setHostsResult: 'false');

    $this->putJson(route('sites.dns.update', $this->site))
        ->assertStatus(422)
        ->assertJsonPath('message', 'Namecheap did not accept the records for example.com. Nothing was changed.');

});

it('says which address to whitelist when Namecheap refuses the panel\'s', function () {
    $this->actingAs(User::factory()->create());
    DnsProviders::save('namecheap', ['api_user' => 'ada', 'api_key' => str_repeat('k', 32), 'client_ip' => '198.51.100.7']);
    // Checked before it is saved: a refused address says what to whitelist.
    Http::fake([NC => Http::response(str_replace(
        '<Errors />',
        '<Errors><Error Number="1011150">Invalid request IP: 198.51.100.8</Error></Errors>',
        namecheapXml('', 'ERROR'),
    ))]);
    $this->put(route('dns.update', 'namecheap'), ['api_user' => 'ada', 'api_key' => str_repeat('j', 32), 'client_ip' => '198.51.100.8'])
        ->assertSessionHasErrors(['api_key' => "Namecheap refused the panel's address 198.51.100.8. Add it under Profile → Tools → Namecheap API Access → Whitelisted IPs."]);
    // A wrong key never replaces a working one.
    expect(DnsProviders::credentials('namecheap')['api_key'])->toBe(str_repeat('k', 32));
});

it('checks Namecheap details before saving them, and never sends the key to the page', function () {
    $this->actingAs(User::factory()->create());
    $ours = true;
    $sent = [];
    fakeNamecheap($ours, $sent);
    Http::fake(['https://api.ipify.org' => Http::response('203.0.113.50')]);

    $this->put(route('dns.update', 'namecheap'), ['api_user' => 'ada', 'api_key' => str_repeat('k', 32), 'client_ip' => '203.0.113.50'])
        ->assertSessionHasNoErrors();

    expect(DnsProviders::credentials('namecheap'))->toBe(['api_user' => 'ada', 'api_key' => str_repeat('k', 32), 'client_ip' => '203.0.113.50'])
        ->and(Setting::query()->where('key', 'like', '%dns_namecheap')->value('value'))->not->toContain('ada');

    $this->get(route('dns.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('namecheap', ['api_user' => 'ada', 'client_ip' => '203.0.113.50'])
        ->where('hostinger', false)
        ->loadDeferredProps(fn (Assert $reload) => $reload->where('panelIp', '203.0.113.50')));

    $this->delete(route('dns.destroy', 'namecheap'));
    expect(DnsProviders::credentials('namecheap'))->toBeNull();

    $this->actingAs(User::factory()->member()->create())
        ->put(route('dns.update', 'hostinger'), ['hostinger_token' => HG_TOKEN])->assertForbidden();
});
