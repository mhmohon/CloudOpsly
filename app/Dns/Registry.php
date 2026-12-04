<?php

namespace App\Dns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * What the domain's registry holds: its registrar, the nameservers it is delegated to and
 * its status. Read over RDAP, which needs no key and still answers when those nameservers
 * do not, so the panel can say why a domain does not resolve.
 *
 * @phpstan-type RegistryRecord array{domain: string, registrar: string|null, registrar_url: string|null, nameservers: list<string>, status: list<string>}
 */
class Registry
{
    /** IANA's list of which RDAP server answers for each top-level domain. */
    public const BOOTSTRAP = 'https://data.iana.org/rdap/dns.json';

    /** Redirects to the right RDAP server for top-level domains missing from IANA's list. */
    public const FALLBACK = 'https://rdap.org/';

    /** Statuses that mean the registry is not publishing the domain at all. */
    public const HOLDS = ['client hold', 'server hold', 'inactive', 'pending delete', 'redemption period'];

    /**
     * The registered domain that $name belongs to, as the registry holds it.
     *
     * @return RegistryRecord|null
     */
    public function lookup(string $name): ?array
    {
        $labels = explode('.', strtolower(rtrim($name, '.')));

        // From the longest name down, so example.co.uk is found before the registry's own co.uk.
        // Registries answer 404 for names below a registered domain, such as www.example.com.
        for ($length = min(count($labels), 4); $length >= 2; $length--) {
            $domain = implode('.', array_slice($labels, -$length));
            $record = $this->domain($domain);

            if ($record !== null) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @return RegistryRecord|null
     */
    protected function domain(string $domain): ?array
    {
        $tld = substr((string) strrchr('.'.$domain, '.'), 1);
        $base = $this->servers()[$tld] ?? self::FALLBACK;

        try {
            $response = Http::acceptJson()->timeout(8)->get(rtrim($base, '/').'/domain/'.$domain);
        } catch (ConnectionException|RequestException) {
            return null;
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body) || ($body['objectClassName'] ?? null) !== 'domain') {
            return null;
        }

        $registrar = collect((array) ($body['entities'] ?? []))
            ->first(fn ($entity) => is_array($entity) && in_array('registrar', (array) ($entity['roles'] ?? []), true));

        return [
            'domain' => strtolower((string) ($body['ldhName'] ?? $domain)),
            'registrar' => is_array($registrar) ? self::vcardName($registrar) : null,
            'registrar_url' => is_array($registrar) ? self::link($registrar) : null,
            'nameservers' => array_values(collect((array) ($body['nameservers'] ?? []))
                ->map(fn ($ns) => is_array($ns) ? strtolower(rtrim((string) ($ns['ldhName'] ?? ''), '.')) : '')
                ->filter()->unique()->sort()->all()),
            'status' => array_values(collect((array) ($body['status'] ?? []))->map(fn ($s) => strtolower((string) $s))->all()),
        ];
    }

    /**
     * @param  RegistryRecord  $record
     */
    public static function held(array $record): bool
    {
        return array_intersect($record['status'], self::HOLDS) !== [];
    }

    /**
     * Top-level domain => RDAP base URL, from IANA. Kept for a day.
     *
     * @return array<string, string>
     */
    protected function servers(): array
    {
        return Cache::remember('rdap-bootstrap', 86400, function () {
            try {
                $services = Http::acceptJson()->timeout(8)->get(self::BOOTSTRAP)->json('services');
            } catch (ConnectionException|RequestException) {
                return [];
            }

            $servers = [];

            foreach ((array) $services as $service) {
                [$tlds, $urls] = is_array($service) && count($service) === 2 ? $service : [[], []];
                $https = collect((array) $urls)->first(fn ($url) => str_starts_with((string) $url, 'https://'));

                foreach ((array) $tlds as $tld) {
                    if (is_string($https)) {
                        $servers[strtolower((string) $tld)] = $https;
                    }
                }
            }

            return $servers;
        });
    }

    /**
     * @param  array<mixed>  $entity
     */
    private static function vcardName(array $entity): ?string
    {
        foreach ((array) data_get($entity, 'vcardArray.1', []) as $field) {
            if (is_array($field) && ($field[0] ?? null) === 'fn' && is_string($field[3] ?? null) && $field[3] !== '') {
                return $field[3];
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $entity
     */
    private static function link(array $entity): ?string
    {
        foreach ((array) ($entity['links'] ?? []) as $link) {
            $href = is_array($link) ? ($link['href'] ?? null) : null;

            if (is_string($href) && preg_match('#^https?://#', $href) === 1 && ! str_contains($href, 'rdap')) {
                return $href;
            }
        }

        return null;
    }
}
