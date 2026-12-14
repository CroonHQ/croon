<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * Signs a webhook request so its receiver can tell it came from this
 * installation and was not replayed: an HMAC-SHA256, keyed with the
 * webhook's secret, of the timestamp, a dot, and the body exactly as sent.
 * The receiver recomputes it, compares in constant time, and refuses
 * timestamps more than a few minutes old.
 */
final class Signature
{
    public const string HEADER = 'X-Croon-Signature';

    public const string TIMESTAMP_HEADER = 'X-Croon-Timestamp';

    /**
     * The value of the signature header: `sha256=` and the hexadecimal HMAC.
     */
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * Whether a request's signature header is right, for receivers written
     * in PHP and for tests.
     */
    public static function verify(string $secret, int $timestamp, string $body, string $header): bool
    {
        return hash_equals(self::sign($secret, $timestamp, $body), $header);
    }
}
