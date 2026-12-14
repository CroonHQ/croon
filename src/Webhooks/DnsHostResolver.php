<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * Resolves host names with the server's own resolver: A records, and AAAA
 * records where PHP can ask for them.
 */
final readonly class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];

        if (function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                if (is_string($record['ipv6'] ?? null)) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
