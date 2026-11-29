<?php

namespace App\Sites;

/**
 * Checks whether a domain already points at a server, so SSL can be issued.
 */
class Dns
{
    /**
     * @return list<string> the domain's IPv4 addresses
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
}
