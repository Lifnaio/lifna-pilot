<?php

namespace App\Services\Hosting;

/** Looks up the addresses a host name points at. Its own class so tests can say what a name resolves to. */
class HostAddresses
{
    /** @return list<string> IPv4 and IPv6 addresses, empty when the name doesn't resolve */
    public function for(string $host): array
    {
        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        // A failed lookup raises a warning as well as returning false.
        $ipv6 = @dns_get_record($host, DNS_AAAA) ?: [];

        return array_values(array_unique([...(gethostbynamel($host) ?: []), ...array_column($ipv6, 'ipv6')]));
    }
}
