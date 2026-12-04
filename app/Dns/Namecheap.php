<?php

namespace App\Dns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

/**
 * Reads and changes DNS records through Namecheap's API, for domains registered there.
 *
 * Namecheap only takes calls from IPv4 addresses whitelisted in the account, and turns API
 * access on only for accounts with 20 domains, a $50 balance, or $50 spent in two years.
 * setHosts replaces the domain's whole record list, so every record is read first and sent
 * back with only the site's address records changed. When the domain uses other
 * nameservers, setDefault moves it back to Namecheap's own DNS first.
 *
 * @phpstan-import-type Plan from DnsProvider
 */
class Namecheap implements DnsProvider
{
    use PlansAddressRecords;

    public const API = 'https://api.namecheap.com/xml.response';

    /** Where API access is turned on and the panel's address is whitelisted. */
    public const ACCESS_URL = 'https://ap.www.namecheap.com/settings/tools/apiaccess/';

    /** Namecheap's own nameservers, which records set through the API live on. */
    public const BASIC_DNS = ['dns1.registrar-servers.com', 'dns2.registrar-servers.com'];

    public function __construct(
        private readonly string $apiUser,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $clientIp,
    ) {}

    public function label(): string
    {
        return 'Namecheap';
    }

    public function proxies(): bool
    {
        return false;
    }

    public function verify(): int
    {
        $xml = $this->call('namecheap.domains.getList', ['PageSize' => 10]);

        return (int) ($xml->CommandResponse->Paging->TotalItems ?? 0);
    }

    public function plans(array $names, string $ip, ?bool $proxied = null): array
    {
        $zones = [];
        $plans = [];

        foreach ($names as $name) {
            $zone = self::zoneOf($name);

            try {
                $zones[$zone] ??= $this->state($zone);
            } catch (DnsProviderException $e) {
                $plans[] = self::blockedPlan($name, $zone, $e->getMessage());

                continue;
            }

            $relative = self::relative($name, $zone);
            $current = array_values(array_map(
                fn (array $host) => ['type' => $host['Type'], 'content' => rtrim($host['Address'], '.')],
                array_filter($zones[$zone]['hosts'], fn (array $host) => strtolower($host['Name']) === $relative && in_array($host['Type'], self::ADDRESS_TYPES, true)),
            ));

            $plans[] = self::addressPlan($name, $zone, $current, $ip, $zones[$zone]['ours'] ? null : $zones[$zone]['nameservers']);
        }

        return $plans;
    }

    public function apply(array $plans, string $ip): void
    {
        foreach (collect($plans)->groupBy('zone') as $zone => $group) {
            $zone = (string) $zone;
            [$sld, $tld] = self::split($zone);

            if ($group->contains(fn (array $plan) => $plan['nameservers_from'] !== null)) {
                $result = $this->call('namecheap.domains.dns.setDefault', ['SLD' => $sld, 'TLD' => $tld])->CommandResponse->DomainDNSSetDefaultResult;

                if ((string) ($result['Updated'] ?? '') !== 'true') {
                    throw new DnsProviderException("Namecheap did not move {$zone} to its own DNS. Try again, or switch the nameservers to Namecheap BasicDNS in its dashboard.");
                }
            }

            // Read again just before writing: setHosts replaces everything, so what is sent
            // has to be what Namecheap holds now, apart from the site's address records.
            $state = $this->state($zone);
            $names = $group->map(fn (array $plan) => self::relative($plan['name'], $zone))->all();
            $hosts = array_values(array_filter(
                $state['hosts'],
                fn (array $host) => ! (in_array(strtolower($host['Name']), $names, true) && in_array($host['Type'], self::ADDRESS_TYPES, true)),
            ));

            foreach ($names as $name) {
                $hosts[] = ['Name' => $name, 'Type' => 'A', 'Address' => $ip, 'MXPref' => '', 'TTL' => '1800'];
            }

            $params = ['SLD' => $sld, 'TLD' => $tld];

            if ($state['email_type'] !== '') {
                $params['EmailType'] = $state['email_type'];
            }

            foreach ($hosts as $i => $host) {
                $n = $i + 1;
                $params["HostName{$n}"] = $host['Name'];
                $params["RecordType{$n}"] = $host['Type'];
                $params["Address{$n}"] = $host['Address'];
                $params["TTL{$n}"] = $host['TTL'] !== '' ? $host['TTL'] : '1800';

                if ($host['Type'] === 'MX') {
                    $params["MXPref{$n}"] = $host['MXPref'] !== '' ? $host['MXPref'] : '10';
                }
            }

            $result = $this->call('namecheap.domains.dns.setHosts', $params)->CommandResponse->DomainDNSSetHostsResult;

            // A refused setHosts still says Status="OK": IsSuccess is the only sign.
            if ((string) ($result['IsSuccess'] ?? '') !== 'true') {
                throw new DnsProviderException("Namecheap did not accept the records for {$zone}. Nothing was changed.");
            }
        }
    }

    /**
     * Whether the domain is on Namecheap's DNS, its nameservers, and its records when it is.
     *
     * @return array{ours: bool, nameservers: list<string>, hosts: list<array{Name: string, Type: string, Address: string, MXPref: string, TTL: string}>, email_type: string}
     */
    private function state(string $zone): array
    {
        [$sld, $tld] = self::split($zone);
        $list = $this->call('namecheap.domains.dns.getList', ['SLD' => $sld, 'TLD' => $tld])->CommandResponse->DomainDNSGetListResult;
        $nameservers = [];

        foreach ($list->Nameserver ?? [] as $ns) {
            $nameservers[] = strtolower(rtrim((string) $ns, '.'));
        }

        if ((string) ($list['IsUsingOurDNS'] ?? '') !== 'true') {
            return ['ours' => false, 'nameservers' => $nameservers, 'hosts' => [], 'email_type' => ''];
        }

        $result = $this->call('namecheap.domains.dns.getHosts', ['SLD' => $sld, 'TLD' => $tld])->CommandResponse->DomainDNSGetHostsResult;
        $hosts = [];

        foreach ($result->host ?? [] as $host) {
            $hosts[] = [
                'Name' => (string) $host['Name'],
                'Type' => strtoupper((string) $host['Type']),
                'Address' => (string) $host['Address'],
                'MXPref' => (string) ($host['MXPref'] ?? ''),
                'TTL' => (string) ($host['TTL'] ?? ''),
            ];
        }

        return ['ours' => true, 'nameservers' => $nameservers, 'hosts' => $hosts, 'email_type' => (string) ($result['EmailType'] ?? '')];
    }

    /**
     * @param  array<string, string|int>  $params
     */
    private function call(string $command, array $params): SimpleXMLElement
    {
        try {
            // POST, so a long record list never runs into URL limits.
            $response = Http::asForm()->timeout(30)->post(self::API, [
                'ApiUser' => $this->apiUser,
                'ApiKey' => $this->apiKey,
                'UserName' => $this->apiUser,
                'ClientIp' => $this->clientIp,
                'Command' => $command,
                ...$params,
            ]);
        } catch (ConnectionException) {
            throw new DnsProviderException('Could not reach Namecheap. Try again in a moment.');
        }

        if ($response->status() === 405) {
            throw new DnsProviderException('Namecheap is limiting requests. Try again in a minute.');
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->body());
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new DnsProviderException("Namecheap answered with an error ({$response->status()}).");
        }

        if ((string) $xml['Status'] !== 'OK') {
            $error = $xml->Errors->Error ?? null;
            $number = (string) ($error['Number'] ?? '');
            $message = trim((string) $error);

            throw new DnsProviderException(match ($number) {
                '1011150' => "Namecheap refused the panel's address {$this->clientIp}. Add it under Profile → Tools → Namecheap API Access → Whitelisted IPs.",
                '2019166', '2016166' => 'That domain is not in this Namecheap account.',
                '2030288' => 'The domain is not using Namecheap’s DNS.',
                default => $message !== '' ? 'Namecheap said: '.rtrim($message, '.').'.' : 'Namecheap refused the request.',
            });
        }

        return $xml;
    }

    /**
     * example.co.uk => [example, co.uk], as Namecheap's SLD and TLD.
     *
     * @return array{0: string, 1: string}
     */
    private static function split(string $zone): array
    {
        $labels = explode('.', $zone);

        return [array_shift($labels), implode('.', $labels)];
    }
}
