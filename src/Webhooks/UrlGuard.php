<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * Decides whether Croon may call a webhook URL, when it is saved and again
 * before every attempt, so a webhook cannot be turned against the server's
 * own network (server-side request forgery). Every address the host
 * resolves to must be a public one, unless the webhook allows its private
 * network: anything PHP does not count as global (loopback, private ranges,
 * link-local such as cloud metadata services, reserved ranges) is refused,
 * and so are ranges that reach other addresses through translation or are
 * not unicast (NAT64, IPv4-mapped and IPv4-translated IPv6, site-local
 * IPv6, multicast). URLs must be HTTPS, except for this machine
 * (`localhost`, `127.0.0.1`, `[::1]`), where traffic never leaves the
 * server, and which needs the private network allowed like any private
 * address. Hosts are IP addresses or strict DNS names whose last label is
 * not a number, so no resolver reads `0x7f.1` as an address. The address
 * checked is the one connected to.
 */
final readonly class UrlGuard
{
    public const int MAX_LENGTH = 2000;

    private const array LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];

    /** Ranges refused even where PHP counts them as global, as `address/bits`. */
    private const array DENIED = [
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        'fec0::/10',
        '::ffff:0:0/96',
        '::ffff:0:0:0/96',
        'ff00::/8',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    private const string DNS_NAME = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';

    public function __construct(private HostResolver $resolver) {}

    /**
     * Checks the URL's form only, without resolving its host.
     *
     * @throws UnsafeDestination
     */
    public function checkForm(string $url): void
    {
        $this->host($url);
    }

    /**
     * The IP address to connect to for `$url`.
     *
     * @throws UnsafeDestination
     */
    public function address(string $url, bool $allowPrivateNetwork): string
    {
        $host = $this->host($url);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) === false ? $this->resolver->resolve($host) : [$host];

        if ($addresses === []) {
            throw new UnsafeDestination('unresolvable');
        }

        if (! $allowPrivateNetwork) {
            foreach ($addresses as $address) {
                if (! self::isPublic($address)) {
                    throw new UnsafeDestination('private_network');
                }
            }
        }

        return $addresses[0];
    }

    /**
     * Whether an IP address is one on the public internet.
     */
    public static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $packed = inet_pton($address);

        if ($packed === false) {
            return false;
        }

        foreach (self::DENIED as $range) {
            [$network, $bits] = explode('/', $range);
            $prefix = inet_pton($network);

            if ($prefix !== false && strlen($prefix) === strlen($packed) && self::inRange($packed, $prefix, (int) $bits)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The URL's host, lowercase and without the brackets of an IPv6 address.
     *
     * @throws UnsafeDestination
     */
    private function host(string $url): string
    {
        $parts = strlen($url) <= self::MAX_LENGTH && preg_match('/[\s\x00-\x1f\x7f]/', $url) !== 1 ? parse_url($url) : false;
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? strtolower(trim($parts['host'] ?? '', '[]')) : '';

        if (! is_array($parts) || ! in_array($scheme, ['https', 'http'], true) || ! self::isHost($host)) {
            throw new UnsafeDestination('invalid');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeDestination('credentials');
        }

        if ($scheme === 'http' && ! in_array($host, self::LOCAL_HOSTS, true)) {
            throw new UnsafeDestination('https_required');
        }

        return $host;
    }

    /**
     * An IP address, or a DNS name whose last label is not all digits.
     */
    private static function isHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        $labels = explode('.', $host);

        return preg_match(self::DNS_NAME, $host) === 1 && preg_match('/^[0-9]+$/D', (string) end($labels)) !== 1;
    }

    private static function inRange(string $address, string $prefix, int $bits): bool
    {
        $bytes = intdiv($bits, 8);

        if (strncmp($address, $prefix, $bytes) !== 0) {
            return false;
        }

        $remaining = $bits % 8;

        if ($remaining === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($prefix[$bytes]) & $mask);
    }
}
