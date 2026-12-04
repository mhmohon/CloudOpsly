<?php

namespace App\Dns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Reads and changes DNS records through Hostinger's API (developers.hostinger.com), for
 * domains whose DNS zone is in the Hostinger account. A token has the account's full access.
 *
 * Records come in sets of one name and type. Writing a set with overwrite replaces only
 * that name and type, so the domain's other records, such as mail, are left alone.
 *
 * @phpstan-import-type Plan from DnsProvider
 */
class Hostinger implements DnsProvider
{
    use PlansAddressRecords;

    public const API = 'https://developers.hostinger.com/api';

    /** Where to make a token. */
    public const TOKEN_URL = 'https://hpanel.hostinger.com/profile/api';

    public function __construct(private readonly string $token) {}

    public function label(): string
    {
        return 'Hostinger';
    }

    public function proxies(): bool
    {
        return false;
    }

    public function verify(): int
    {
        return count($this->send('get', '/domains/v1/portfolio'));
    }

    public function plans(array $names, string $ip, ?bool $proxied = null): array
    {
        $zones = [];
        $plans = [];

        foreach ($names as $name) {
            $zone = self::zoneOf($name);
            $zones[$zone] ??= $this->zone($zone);

            if ($zones[$zone] === null) {
                $plans[] = self::blockedPlan($name, $zone, "This Hostinger account has no DNS settings for {$zone}. Add the domain in hPanel (Domains → Add domain), then try again.");

                continue;
            }

            $relative = self::relative($name, $zone);
            $current = [];

            foreach ($zones[$zone] as $set) {
                if (strtolower((string) ($set['name'] ?? '')) === $relative && in_array($set['type'] ?? null, self::ADDRESS_TYPES, true)) {
                    foreach ((array) ($set['records'] ?? []) as $record) {
                        if (is_array($record) && ! ($record['is_disabled'] ?? false)) {
                            $current[] = ['type' => (string) $set['type'], 'content' => rtrim((string) ($record['content'] ?? ''), '.')];
                        }
                    }
                }
            }

            $plans[] = self::addressPlan($name, $zone, $current, $ip);
        }

        return $plans;
    }

    public function apply(array $plans, string $ip): void
    {
        foreach (collect($plans)->groupBy('zone') as $zone => $group) {
            /** @var list<Plan> $group */
            $group = $group->values()->all();
            $deletes = fn (array $types) => collect($group)->flatMap(fn (array $plan) => collect($plan['changes'])
                ->filter(fn (array $c) => $c['action'] === 'delete' && in_array($c['type'], $types, true))
                ->map(fn (array $c) => ['name' => self::relative($plan['name'], (string) $zone), 'type' => $c['type']]))
                ->unique(fn (array $f) => $f['name'].' '.$f['type'])->values()->all();
            $sets = collect($group)
                ->filter(fn (array $plan) => collect($plan['changes'])->contains(fn (array $c) => $c['type'] === 'A'))
                ->map(fn (array $plan) => ['name' => self::relative($plan['name'], (string) $zone), 'type' => 'A', 'ttl' => 300, 'records' => [['content' => $ip]]])
                ->values()->all();

            // A CNAME can't sit next to an A record, so it goes first; other records go once
            // the A record is in, so the name always has somewhere to go.
            if ($first = $deletes(['CNAME', 'ALIAS'])) {
                $this->send('delete', "/dns/v1/zones/{$zone}", ['filters' => $first]);
            }

            if ($sets !== []) {
                // overwrite replaces the A set of each name, and nothing else.
                $this->send('put', "/dns/v1/zones/{$zone}", ['overwrite' => true, 'zone' => $sets]);
            }

            if ($rest = $deletes(['AAAA'])) {
                $this->send('delete', "/dns/v1/zones/{$zone}", ['filters' => $rest]);
            }
        }
    }

    /**
     * The zone's record sets, or null when the account has no zone for the domain.
     *
     * @return list<array<mixed>>|null
     */
    private function zone(string $domain): ?array
    {
        try {
            return array_values(array_filter($this->send('get', "/dns/v1/zones/{$domain}"), is_array(...)));
        } catch (DnsProviderException $e) {
            if ($e->getCode() === 404 || $e->getCode() === 422) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<mixed>
     */
    private function send(string $method, string $path, array $data = []): array
    {
        try {
            /** @var Response $response */
            $response = $this->http()->{$method}(self::API.$path, $data);
        } catch (ConnectionException) {
            throw new DnsProviderException('Could not reach Hostinger. Try again in a moment.');
        } catch (RequestException $e) {
            $response = $e->response;
        }

        $body = $response->json();

        if ($response->successful() && is_array($body)) {
            return $body;
        }

        $message = is_array($body) ? ($body['message'] ?? $body['error'] ?? null) : null;

        throw new DnsProviderException(match (true) {
            $response->status() === 401 => 'Hostinger did not accept the token. Make a new one in hPanel → Dev tools → API.',
            $response->status() === 429 => 'Hostinger is limiting requests. Try again in a minute.',
            is_string($message) => 'Hostinger said: '.rtrim($message, '.').'.',
            default => "Hostinger answered with an error ({$response->status()}).",
        }, $response->status());
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->asJson()->withToken($this->token)->timeout(20);
    }
}
