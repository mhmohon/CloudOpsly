<?php

namespace App\Dns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Reads and changes DNS records through Cloudflare's API, with a token that may edit
 * DNS (Zone → DNS → Edit, and Zone → Zone → Read).
 *
 * @phpstan-import-type ProviderRecord from DnsProvider
 * @phpstan-import-type Change from DnsProvider
 * @phpstan-import-type Plan from DnsProvider
 */
class Cloudflare implements DnsProvider
{
    public const API = 'https://api.cloudflare.com/client/v4';

    /** Where to make a token, with DNS editing picked. */
    public const TOKEN_URL = 'https://dash.cloudflare.com/profile/api-tokens';

    public function __construct(private readonly string $token) {}

    public function label(): string
    {
        return 'Cloudflare';
    }

    public function proxies(): bool
    {
        return true;
    }

    public function plans(array $names, string $ip, ?bool $proxied = null): array
    {
        return array_map(fn (string $name) => $this->plan($name, $ip, $proxied), $names);
    }

    public function apply(array $plans, string $ip): void
    {
        foreach ($plans as $plan) {
            $this->applyPlan($plan);
        }
    }

    /**
     * Checks the token works, and how many domains it can see.
     */
    public function verify(): int
    {
        $body = $this->get('/zones', ['per_page' => 5]);

        return (int) data_get($body, 'result_info.total_count', 0);
    }

    /**
     * The Cloudflare zone a name belongs to, such as example.com for www.example.com.
     *
     * @return array{id: string, name: string}|null
     */
    public function zoneFor(string $name): ?array
    {
        $labels = explode('.', strtolower($name));

        while (count($labels) >= 2) {
            $zone = data_get($this->get('/zones', ['name' => implode('.', $labels)]), 'result.0');

            if (is_array($zone) && isset($zone['id'], $zone['name'])) {
                return ['id' => (string) $zone['id'], 'name' => (string) $zone['name']];
            }

            array_shift($labels);
        }

        return null;
    }

    /**
     * The name's address records: A, AAAA and CNAME.
     *
     * @return list<ProviderRecord>
     */
    public function records(string $zoneId, string $name): array
    {
        $records = (array) data_get($this->get("/zones/{$zoneId}/dns_records", ['name' => $name, 'per_page' => 100]), 'result', []);

        return array_values(array_map(
            fn (array $record) => [
                'id' => (string) $record['id'],
                'type' => (string) $record['type'],
                'content' => (string) $record['content'],
                'proxied' => (bool) ($record['proxied'] ?? false),
            ],
            array_filter($records, fn ($record) => is_array($record) && in_array($record['type'] ?? null, ['A', 'AAAA', 'CNAME'], true)),
        ));
    }

    /**
     * What has to change for the name to reach $ip: one A record for the server, and no
     * other A, AAAA or CNAME record sending visitors elsewhere.
     *
     * @param  bool|null  $proxied  Cloudflare's proxy on or off; null keeps it as it is (off for a new record)
     * @return Plan
     */
    public function plan(string $name, string $ip, ?bool $proxied = null): array
    {
        $zone = $this->zoneFor($name);

        if ($zone === null) {
            return [
                'name' => $name, 'zone' => null, 'zone_id' => null, 'records' => [], 'proxied' => false,
                'points_here' => false, 'changes' => [], 'nameservers_from' => null,
                'error' => "This Cloudflare token can't see a domain that {$name} belongs to. Add the domain to Cloudflare, or give the token access to it.",
            ];
        }

        $records = $this->records($zone['id'], $name);
        $a = array_values(array_filter($records, fn (array $r) => $r['type'] === 'A'));
        $proxied ??= ($a[0] ?? $records[0] ?? ['proxied' => false])['proxied'];

        $keep = collect($a)->firstWhere('content', $ip) ?? $a[0] ?? null;
        $changes = [];

        if ($keep === null) {
            $changes[] = ['action' => 'create', 'type' => 'A', 'content' => $ip];
        } elseif ($keep['content'] !== $ip || $keep['proxied'] !== $proxied) {
            $changes[] = ['action' => 'update', 'type' => 'A', 'content' => $ip, 'id' => $keep['id'], 'from' => $keep['content']];
        }

        foreach ($records as $record) {
            if ($record['id'] !== ($keep['id'] ?? null)) {
                $changes[] = ['action' => 'delete', 'type' => $record['type'], 'content' => $record['content'], 'id' => $record['id']];
            }
        }

        return [
            'name' => $name,
            'zone' => $zone['name'],
            'zone_id' => $zone['id'],
            'records' => $records,
            'proxied' => $proxied,
            'points_here' => $a !== [] && count($records) === count($a) && collect($a)->every(fn (array $r) => $r['content'] === $ip),
            'changes' => $changes,
            'nameservers_from' => null,
            'error' => null,
        ];
    }

    /**
     * Makes the plan's changes. The new A record goes in before the old ones go, so the
     * name always has somewhere to go.
     *
     * @param  Plan  $plan
     */
    public function applyPlan(array $plan): void
    {
        $zoneId = $plan['zone_id'];

        if ($zoneId === null) {
            throw new CloudflareException((string) $plan['error']);
        }

        // A CNAME can't sit next to an A record, so it has to go first.
        foreach ($plan['changes'] as $change) {
            if ($change['action'] === 'delete' && $change['type'] === 'CNAME') {
                $this->send('delete', "/zones/{$zoneId}/dns_records/{$change['id']}");
            }
        }

        foreach ($plan['changes'] as $change) {
            $record = ['type' => 'A', 'name' => $plan['name'], 'content' => $change['content'], 'ttl' => 1, 'proxied' => $plan['proxied']];

            if ($change['action'] === 'create') {
                $this->send('post', "/zones/{$zoneId}/dns_records", $record);
            } elseif ($change['action'] === 'update') {
                $this->send('put', "/zones/{$zoneId}/dns_records/{$change['id']}", $record);
            }
        }

        foreach ($plan['changes'] as $change) {
            if ($change['action'] === 'delete' && $change['type'] !== 'CNAME') {
                $this->send('delete', "/zones/{$zoneId}/dns_records/{$change['id']}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        return $this->send('get', $path, $query);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $data = []): array
    {
        try {
            /** @var Response $response */
            $response = $this->http()->{$method}(self::API.$path, $data);
        } catch (ConnectionException) {
            throw new CloudflareException('Could not reach Cloudflare. Try again in a moment.');
        }

        $body = $response->json();

        if (! is_array($body) || ! $response->successful() || ($body['success'] ?? false) !== true) {
            $message = is_array($body) ? data_get($body, 'errors.0.message') : null;

            throw new CloudflareException(match (true) {
                $response->status() === 401, $response->status() === 403 => 'Cloudflare did not accept the token'.(is_string($message) ? ": {$message}." : '.').' It needs Zone → DNS → Edit and Zone → Zone → Read.',
                is_string($message) => "Cloudflare said: {$message}.",
                default => "Cloudflare answered with an error ({$response->status()}).",
            });
        }

        return $body;
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->asJson()->withToken($this->token)->timeout(20);
    }
}
