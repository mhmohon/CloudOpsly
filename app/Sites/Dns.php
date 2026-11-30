<?php

namespace App\Sites;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Checks whether a domain points at a server: before SSL is issued, and before a
 * site moves to the domain.
 */
class Dns
{
    /**
     * Cloudflare's proxy addresses (https://www.cloudflare.com/ips-v4). A proxied record
     * shows these instead of the server's own address.
     */
    public const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    ];

    /**
     * @return list<string> the domain's IPv4 addresses, after following any CNAME
     */
    public function addresses(string $domain): array
    {
        $records = @gethostbynamel($domain);

        return $records === false ? [] : array_values(array_unique($records));
    }

    public function pointsTo(string $domain, string $ip): bool
    {
        return in_array($ip, $this->addresses($domain), true);
    }

    /**
     * The domain's IPv4 and IPv6 addresses, and the name it is an alias of.
     *
     * @return array{a: list<string>, aaaa: list<string>, cname: string|null}
     */
    public function records(string $domain): array
    {
        $aaaa = @dns_get_record($domain, DNS_AAAA);
        $cname = @dns_get_record($domain, DNS_CNAME);

        return [
            'a' => $this->addresses($domain),
            'aaaa' => is_array($aaaa) ? array_values(array_unique(array_column($aaaa, 'ipv6'))) : [],
            'cname' => is_array($cname) && isset($cname[0]['target']) ? (string) $cname[0]['target'] : null,
        ];
    }

    /**
     * What the domain's records mean for moving a site on $ip to it.
     *
     * - here: every IPv4 address is the server's
     * - mixed: the server's address and others, so some visitors reach somewhere else
     * - proxied: only Cloudflare's proxy is visible, not where it forwards to
     * - elsewhere: it points at other addresses, such as the old host
     * - none: no address yet
     *
     * @return array{status: 'here'|'mixed'|'proxied'|'elsewhere'|'none', a: list<string>, aaaa: list<string>, cname: string|null, others: list<string>}
     */
    public function inspect(string $domain, string $ip): array
    {
        $records = $this->records($domain);
        $others = array_values(array_filter($records['a'], fn (string $address) => $address !== $ip));

        $status = match (true) {
            $records['a'] === [] => 'none',
            $others === [] => 'here',
            count($others) < count($records['a']) => 'mixed',
            self::allCloudflare($records['a']) => 'proxied',
            default => 'elsewhere',
        };

        return [...$records, 'status' => $status, 'others' => $others];
    }

    /**
     * @param  list<string>  $addresses
     */
    private static function allCloudflare(array $addresses): bool
    {
        foreach ($addresses as $address) {
            if (! IpUtils::checkIp($address, self::CLOUDFLARE_RANGES)) {
                return false;
            }
        }

        return true;
    }
}
