<?php

declare(strict_types=1);

namespace Croon\OAuth;

/**
 * Where an OAuth client is sent back with its authorization code. It is
 * HTTPS, or plain HTTP only to this machine (`localhost`, `127.0.0.1`,
 * `[::1]`), where an agent running beside its user listens; it carries
 * no fragment. A registered address is matched exactly, except the port
 * of a loopback address, which such agents choose anew each time
 * (RFC 8252).
 */
final class RedirectUri
{
    public const int MAX_LENGTH = 2000;

    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    public static function valid(string $uri): bool
    {
        $parts = strlen($uri) <= self::MAX_LENGTH ? parse_url($uri) : false;

        if (! is_array($parts) || isset($parts['fragment']) || isset($parts['user']) || ! isset($parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme === 'https' || ($scheme === 'http' && self::loopback($uri));
    }

    /**
     * Whether an address is on the machine of whoever opens it.
     */
    public static function loopback(string $uri): bool
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return is_string($host) && in_array(strtolower($host), self::LOOPBACK_HOSTS, true);
    }

    /**
     * The host a person is shown before they agree, with its port.
     */
    public static function host(string $uri): string
    {
        $parts = parse_url($uri);

        return is_array($parts) ? ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';
    }

    /**
     * Whether `$uri` is one of the `$registered` addresses.
     *
     * @param  list<string>  $registered
     */
    public static function matches(string $uri, array $registered): bool
    {
        foreach ($registered as $candidate) {
            if ($candidate === $uri || (self::loopback($candidate) && self::loopback($uri) && self::withoutPort($candidate) === self::withoutPort($uri))) {
                return true;
            }
        }

        return false;
    }

    private static function withoutPort(string $uri): string
    {
        return (string) preg_replace('#^(http://[^/:]+|http://\[[^\]]+\]):\d+#i', '$1', $uri);
    }
}
