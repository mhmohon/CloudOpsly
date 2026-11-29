<?php

namespace App\Sites;

use App\Models\Server;
use App\Models\Site;

final class SiteNaming
{
    /** Lower-case domain names, including local ones such as blog.test. */
    public const DOMAIN_PATTERN = '/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/';

    /**
     * Test domains use sslip.io, a free public DNS service: shop.203-0-113-10.sslip.io
     * resolves to 203.0.113.10, so the site opens before any real DNS exists.
     */
    public const TEST_DOMAIN_SUFFIX = 'sslip.io';

    public static function isTestDomain(string $domain): bool
    {
        return str_ends_with($domain, '.'.self::TEST_DOMAIN_SUFFIX);
    }

    /**
     * A free test domain on the server's IPv4 address, such as shop.203-0-113-10.sslip.io.
     * Null when the server has no IPv4 address.
     */
    public static function testDomain(string $label, Server $server): ?string
    {
        if (filter_var($server->ip_address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        $label = trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($label)), '-'), 0, 40), '-');
        $label = $label === '' ? 'site' : $label;
        $suffix = str_replace('.', '-', $server->ip_address).'.'.self::TEST_DOMAIN_SUFFIX;

        $domain = "{$label}.{$suffix}";
        $number = 1;

        while (self::domainTaken($domain)) {
            $number++;
            $domain = "{$label}-{$number}.{$suffix}";
        }

        return $domain;
    }

    /** Whether any site uses the domain, as its main domain or an alias. */
    public static function domainTaken(string $domain, ?Site $except = null): bool
    {
        return Site::query()
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->where(fn ($query) => $query->where('domain', $domain)->orWhereJsonContains('aliases', $domain))
            ->exists();
    }

    /**
     * A Linux user name derived from the domain: "shop.example.com" becomes "shopexamplecom".
     * A number is added when the name is taken.
     */
    public static function systemUser(string $domain): string
    {
        $base = substr((string) preg_replace('/[^a-z0-9]/', '', self::nameSource($domain)), 0, 24);

        if ($base === '' || ctype_digit($base[0])) {
            $base = 's'.substr($base, 0, 23);
        }

        $reserved = ['root', 'www', 'nginx', 'mysql', 'postgres', 'redis', 'admin', 'ubuntu', 'daemon', 'nobody'];
        $name = $base;
        $suffix = 1;

        while (in_array($name, $reserved, true) || Site::query()->where('system_user', $name)->exists()) {
            $suffix++;
            $name = substr($base, 0, 24 - strlen((string) $suffix)).$suffix;
        }

        return $name;
    }

    /**
     * The next free local port for a Node.js app on this server.
     */
    public static function nextNodePort(Server $server): int
    {
        $used = Site::query()->where('server_id', $server->id)->whereNotNull('node_port')->max('node_port');

        return max(3001, ((int) $used) + 1);
    }

    /**
     * Database and user names from the domain: "shop.example.com" becomes "shop_example_com".
     */
    public static function databaseName(string $domain): string
    {
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '_', self::nameSource($domain)), '_');

        if ($name === '' || ctype_digit($name[0])) {
            $name = 'db_'.$name;
        }

        return substr($name, 0, 32);
    }

    /** Names come from the domain, or for a test domain only from its first part ("shop"). */
    private static function nameSource(string $domain): string
    {
        $domain = strtolower($domain);

        return self::isTestDomain($domain) ? explode('.', $domain)[0] : $domain;
    }

    public static function newRelease(): string
    {
        return now()->format('YmdHis');
    }
}
