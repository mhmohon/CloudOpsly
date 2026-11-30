<?php

use App\Models\Site;
use App\Models\User;
use App\Sites\Dns;

/**
 * DNS that answers with fixed records.
 *
 * @param  list<string>  $a
 * @param  list<string>  $aaaa
 */
function fakeRecords(array $a, array $aaaa = [], ?string $cname = null): Dns
{
    return new class($a, $aaaa, $cname) extends Dns
    {
        /**
         * @param  list<string>  $a
         * @param  list<string>  $aaaa
         */
        public function __construct(private array $a, private array $aaaa, private ?string $cname) {}

        public function records(string $domain): array
        {
            return ['a' => $this->a, 'aaaa' => $this->aaaa, 'cname' => $this->cname];
        }
    };
}

it('says what the records mean for the server', function (array $a, string $status, array $others) {
    expect(fakeRecords($a)->inspect('shop.example.com', '77.216.136.49'))
        ->toMatchArray(['status' => $status, 'others' => $others, 'a' => $a]);
})->with([
    'points here' => [['77.216.136.49'], 'here', []],
    'here and elsewhere' => [['77.216.136.49', '203.0.113.9'], 'mixed', ['203.0.113.9']],
    'the old host' => [['203.0.113.9'], 'elsewhere', ['203.0.113.9']],
    'Cloudflare proxy' => [['104.21.48.1', '172.67.140.2'], 'proxied', ['104.21.48.1', '172.67.140.2']],
    'nothing yet' => [[], 'none', []],
]);

it('checks a domain before the site moves to it', function () {
    $this->actingAs(User::factory()->member()->create());
    $site = Site::factory()->create(['domain' => 'shop.77-216-136-49.sslip.io']);
    $site->server->update(['ip_address' => '77.216.136.49']);
    $this->app->instance(Dns::class, fakeRecords(['77.216.136.49'], ['2001:db8::1'], 'shop.example.net.'));

    $this->getJson(route('sites.dns-check', [$site, 'domain' => ' Shop.Example.com ']))
        ->assertOk()
        ->assertJson([
            'domain' => 'shop.example.com',
            'server_ip' => '77.216.136.49',
            'taken' => false,
            'status' => 'here',
            'a' => ['77.216.136.49'],
            'aaaa' => ['2001:db8::1'],
            'cname' => 'shop.example.net.',
        ]);
});

it('says when another site already has the domain', function () {
    $this->actingAs(User::factory()->create());
    $site = Site::factory()->create();
    Site::factory()->create(['domain' => 'taken.example.com']);
    $this->app->instance(Dns::class, fakeRecords([]));

    $this->getJson(route('sites.dns-check', [$site, 'domain' => 'taken.example.com']))
        ->assertOk()
        ->assertJson(['taken' => true, 'status' => 'none']);
});

it('refuses what is not a domain', function () {
    $this->actingAs(User::factory()->create());
    $site = Site::factory()->create();

    $this->getJson(route('sites.dns-check', [$site, 'domain' => 'https://shop.example.com/']))
        ->assertStatus(422)
        ->assertJson(['message' => 'Enter a lower-case domain such as shop.example.com, without http://.']);
});
