<?php

namespace App\Dns;

/**
 * A DNS host the panel can change records at, to point a site's names at its server.
 *
 * A plan is what has to change for one name: its address records now, the changes, and
 * an error for people when the provider cannot change that name.
 *
 * @phpstan-type ProviderRecord array{id: string, type: string, content: string, proxied: bool}
 * @phpstan-type Change array{action: 'create', type: string, content: string}|array{action: 'update', type: string, content: string, id: string, from: string}|array{action: 'delete', type: string, content: string, id: string}
 * @phpstan-type Plan array{name: string, zone: string|null, zone_id: string|null, records: list<ProviderRecord>, proxied: bool, points_here: bool, changes: list<Change>, nameservers_from: list<string>|null, error: string|null}
 */
interface DnsProvider
{
    /** As people know it: Cloudflare, Hostinger, Namecheap. */
    public function label(): string;

    /** Whether records can go through the provider's proxy, as on Cloudflare. */
    public function proxies(): bool;

    /**
     * Checks the credentials work. Returns how many domains they can see.
     *
     * @throws DnsProviderException
     */
    public function verify(): int;

    /**
     * What has to change for each name to reach $ip.
     *
     * @param  list<string>  $names
     * @param  bool|null  $proxied  only for providers that proxy; null keeps it as it is
     * @return list<Plan>
     *
     * @throws DnsProviderException
     */
    public function plans(array $names, string $ip, ?bool $proxied = null): array;

    /**
     * Makes the plans' changes, worked out again just before.
     *
     * @param  list<Plan>  $plans
     *
     * @throws DnsProviderException
     */
    public function apply(array $plans, string $ip): void;
}
