<?php

namespace App\Dns;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * A workspace's DNS provider credentials, stored encrypted and never sent to the page,
 * and which provider the panel uses for a domain.
 */
final class DnsProviders
{
    public const KEYS = ['cloudflare', 'hostinger', 'namecheap'];

    public const LABELS = ['cloudflare' => 'Cloudflare', 'hostinger' => 'Hostinger', 'namecheap' => 'Namecheap'];

    /**
     * @return array<string, string>|null
     */
    public static function credentials(string $key, ?int $workspaceId = null): ?array
    {
        if ($key === 'cloudflare') {
            $token = CloudflareSettings::token($workspaceId);

            return $token === null ? null : ['token' => $token];
        }

        $value = Setting::get(Setting::workspaceKey("dns_{$key}", $workspaceId));

        if ($value === null || $value === '') {
            return null;
        }

        try {
            $credentials = json_decode(Crypt::decryptString($value), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($credentials) ? array_map('strval', $credentials) : null;
    }

    /**
     * @param  array<string, string>|null  $credentials
     */
    public static function save(string $key, ?array $credentials, ?int $workspaceId = null): void
    {
        if ($key === 'cloudflare') {
            CloudflareSettings::save($credentials['token'] ?? null, $workspaceId);

            return;
        }

        Setting::put(
            Setting::workspaceKey("dns_{$key}", $workspaceId),
            $credentials === null ? null : Crypt::encryptString((string) json_encode($credentials)),
        );
    }

    /**
     * @param  array<string, string>  $credentials
     */
    public static function make(string $key, array $credentials): DnsProvider
    {
        return match ($key) {
            'cloudflare' => new Cloudflare($credentials['token']),
            'hostinger' => new Hostinger($credentials['token']),
            'namecheap' => new Namecheap($credentials['api_user'], $credentials['api_key'], $credentials['client_ip']),
            default => throw new \InvalidArgumentException("Unknown DNS provider {$key}."),
        };
    }

    public static function client(string $key, ?int $workspaceId = null): ?DnsProvider
    {
        $credentials = self::credentials($key, $workspaceId);

        return $credentials === null ? null : self::make($key, $credentials);
    }

    /**
     * @return list<string>
     */
    public static function connected(?int $workspaceId = null): array
    {
        return array_values(array_filter(self::KEYS, fn (string $key) => self::credentials($key, $workspaceId) !== null));
    }

    /**
     * Which provider can point the domain at the server, and which one could if it were
     * connected. From who hosts the DNS, and for a domain whose nameservers don't answer,
     * its registrar, which can move it back to its own DNS.
     *
     * @param  array{name?: string|null}|null  $host
     * @param  array{registrar?: string|null, problem?: string|null}|null  $registration
     * @param  list<string>  $connected
     * @return array{use: string|null, suggest: string|null}
     */
    public static function choose(?array $host, ?array $registration, array $connected): array
    {
        $hostKey = array_search($host['name'] ?? null, self::LABELS, true);
        $registrarKey = array_search($registration['registrar'] ?? null, self::LABELS, true);
        $broken = ($registration['problem'] ?? null) === 'not-answering';

        // Moving a broken domain back to the registrar's DNS only works at Namecheap.
        $candidates = array_values(array_filter([
            $broken && $registrarKey === 'namecheap' && $hostKey !== 'namecheap' ? 'namecheap' : null,
            is_string($hostKey) ? $hostKey : null,
        ]));

        foreach ($candidates as $key) {
            if (in_array($key, $connected, true)) {
                return ['use' => $key, 'suggest' => null];
            }
        }

        // The panel's first behaviour: with Cloudflare connected and no host known, try it.
        if ($host === null && in_array('cloudflare', $connected, true)) {
            return ['use' => 'cloudflare', 'suggest' => null];
        }

        return ['use' => null, 'suggest' => $candidates[0] ?? null];
    }
}
