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
     * Where the domain's DNS is hosted: the zone that answers for it, its nameservers,
     * and the company they belong to, when the panel knows it.
     *
     * @return array{zone: string, nameservers: list<string>, name: string|null, url: string|null}|null
     */
    public function host(string $domain): ?array
    {
        $labels = explode('.', strtolower(rtrim($domain, '.')));

        // From the full name up to the registrable part: the first that has NS records is the zone.
        while (count($labels) >= 2) {
            $zone = implode('.', $labels);
            $nameservers = $this->nameservers($zone);

            if ($nameservers !== []) {
                return ['zone' => $zone, 'nameservers' => $nameservers, ...self::provider($nameservers)];
            }

            array_shift($labels);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function nameservers(string $zone): array
    {
        $records = @dns_get_record($zone, DNS_NS);

        if (! is_array($records)) {
            return [];
        }

        $hosts = array_map(
            fn (array $record) => strtolower(rtrim((string) $record['target'], '.')),
            array_filter($records, fn (array $record) => ($record['type'] ?? null) === 'NS' && isset($record['target'])),
        );
        sort($hosts);

        return array_values(array_unique($hosts));
    }

    /**
     * The company behind a set of nameservers, and where its DNS settings are.
     *
     * @param  list<string>  $nameservers
     * @return array{name: string|null, url: string|null}
     */
    public static function provider(array $nameservers): array
    {
        foreach ($nameservers as $host) {
            foreach (self::PROVIDERS as $pattern => [$name, $url]) {
                if (preg_match($pattern, $host) === 1) {
                    return ['name' => $name, 'url' => $url];
                }
            }
        }

        return ['name' => null, 'url' => null];
    }

    /**
     * Nameserver patterns of common DNS hosts, with where their DNS settings are.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const PROVIDERS = [
        '/\.ns\.cloudflare\.com$/' => ['Cloudflare', 'https://dash.cloudflare.com'],
        '/\.domaincontrol\.com$/' => ['GoDaddy', 'https://dcc.godaddy.com/control/portfolio'],
        '/\.registrar-servers\.com$/' => ['Namecheap', 'https://ap.www.namecheap.com/domains/list/'],
        '/\.awsdns-\d+\./' => ['Amazon Route 53', 'https://console.aws.amazon.com/route53/v2/hostedzones'],
        '/^ns-cloud-.*\.googledomains\.com$/' => ['Google Cloud DNS', 'https://console.cloud.google.com/net-services/dns/zones'],
        '/\.digitalocean\.com$/' => ['DigitalOcean', 'https://cloud.digitalocean.com/networking/domains'],
        '/\.(hetzner\.com|hetzner\.de|your-server\.de|second-ns\.(com|de))$/' => ['Hetzner', 'https://dns.hetzner.com'],
        '/\.contabo\.net$/' => ['Contabo', 'https://my.contabo.com/dns'],
        '/\.vercel-dns\.com$/' => ['Vercel', 'https://vercel.com/dashboard/domains'],
        '/\.porkbun\.com$/' => ['Porkbun', 'https://porkbun.com/account/domainsSpeedy'],
        '/\.dns-parking\.com$/' => ['Hostinger', 'https://hpanel.hostinger.com/domains'],
        '/\.linode\.com$/' => ['Akamai (Linode)', 'https://cloud.linode.com/domains'],
        '/\.vultr\.com$/' => ['Vultr', 'https://my.vultr.com/dns/'],
        '/\.ovh\.(net|ca)$/' => ['OVHcloud', 'https://www.ovh.com/manager/'],
        '/\.(ui-dns\.(com|de|org|biz))$/' => ['IONOS', 'https://my.ionos.com/domains'],
        '/\.name\.com$/' => ['Name.com', 'https://www.name.com/account/domain'],
        '/\.dnsimple\.com$/' => ['DNSimple', 'https://dnsimple.com/dashboard'],
        '/\.azure-dns\.(com|net|org|info)$/' => ['Azure DNS', 'https://portal.azure.com/#browse/Microsoft.Network%2FdnsZones'],
        '/^ns\d\.he\.net$/' => ['Hurricane Electric', 'https://dns.he.net'],
        '/\.squarespacedns\.com$|\.googledomains\.com$/' => ['Squarespace Domains', 'https://account.squarespace.com/domains'],
        '/\.wixdns\.net$/' => ['Wix', 'https://manage.wix.com/account/domains'],
    ];

    /**
     * @param  list<string>  $addresses
     */
    public static function allCloudflare(array $addresses): bool
    {
        foreach ($addresses as $address) {
            if (! IpUtils::checkIp($address, self::CLOUDFLARE_RANGES)) {
                return false;
            }
        }

        return true;
    }
}
