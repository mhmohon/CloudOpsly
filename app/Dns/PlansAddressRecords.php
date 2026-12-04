<?php

namespace App\Dns;

/**
 * Shared by providers whose records are plain values without ids or a proxy: works out,
 * from a name's address records, what has to change for it to reach the server.
 *
 * @phpstan-import-type Plan from DnsProvider
 * @phpstan-import-type Change from DnsProvider
 */
trait PlansAddressRecords
{
    /** Record types that send visitors somewhere: only the server's A record may stay. */
    protected const ADDRESS_TYPES = ['A', 'AAAA', 'CNAME', 'ALIAS'];

    /**
     * @param  list<array{type: string, content: string}>  $current  the name's address records
     * @param  list<string>|null  $nameserversFrom  set when the domain has to move to the provider's DNS first
     * @return Plan
     */
    protected static function addressPlan(string $name, string $zone, array $current, string $ip, ?array $nameserversFrom = null): array
    {
        $records = array_map(
            fn (array $r) => ['id' => $r['type'].':'.$r['content'], 'type' => $r['type'], 'content' => $r['content'], 'proxied' => false],
            $current,
        );
        $a = array_values(array_filter($records, fn (array $r) => $r['type'] === 'A'));
        $keep = collect($a)->firstWhere('content', $ip) ?? $a[0] ?? null;

        /** @var list<Change> $changes */
        $changes = [];

        if ($keep === null) {
            $changes[] = ['action' => 'create', 'type' => 'A', 'content' => $ip];
        } elseif ($keep['content'] !== $ip) {
            $changes[] = ['action' => 'update', 'type' => 'A', 'content' => $ip, 'id' => $keep['id'], 'from' => $keep['content']];
        }

        foreach ($records as $record) {
            if ($record['id'] !== ($keep['id'] ?? null)) {
                $changes[] = ['action' => 'delete', 'type' => $record['type'], 'content' => $record['content'], 'id' => $record['id']];
            }
        }

        return [
            'name' => $name,
            'zone' => $zone,
            'zone_id' => $zone,
            'records' => $records,
            'proxied' => false,
            'points_here' => $nameserversFrom === null && $changes === [],
            'changes' => $changes,
            'nameservers_from' => $nameserversFrom,
            'error' => null,
        ];
    }

    /**
     * @return Plan
     */
    protected static function blockedPlan(string $name, ?string $zone, string $error): array
    {
        return [
            'name' => $name, 'zone' => $zone, 'zone_id' => null, 'records' => [], 'proxied' => false,
            'points_here' => false, 'changes' => [], 'nameservers_from' => null, 'error' => $error,
        ];
    }

    /**
     * The registered domain a name belongs to, which providers hold the records under.
     */
    protected static function zoneOf(string $name): string
    {
        $name = strtolower(rtrim($name, '.'));

        return app(Registry::class)->lookup($name)['domain'] ?? implode('.', array_slice(explode('.', $name), -2));
    }

    /**
     * The name as providers write it: @ for the domain itself, otherwise the part before it.
     */
    protected static function relative(string $name, string $zone): string
    {
        $name = strtolower(rtrim($name, '.'));

        return $name === $zone ? '@' : substr($name, 0, -(strlen($zone) + 1));
    }
}
