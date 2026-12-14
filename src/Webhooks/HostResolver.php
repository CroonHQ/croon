<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * Looks up the IP addresses of a host name, so the URL guard can check where
 * a request would go. Tests use a fake.
 */
interface HostResolver
{
    /**
     * @return list<string> IPv4 and IPv6 addresses, empty when it does not resolve
     */
    public function resolve(string $host): array;
}
