<?php

declare(strict_types=1);

namespace Croon\Support;

/**
 * RFC 9562 identifiers. Records use version 7: unique across installations,
 * so imported content never collides, and time-ordered, so indexes stay
 * compact.
 */
final class Uuid
{
    /** Any UUID, as Croon writes them. */
    public const string PATTERN = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';

    private static int $lastMilliseconds = 0;

    private static int $sequence = 0;

    /**
     * Identifiers made in the same millisecond by one process still sort in
     * creation order: a 12-bit counter (RFC 9562, method 1) follows the time.
     */
    public static function v7(): string
    {
        $milliseconds = (int) floor(microtime(true) * 1000);

        if ($milliseconds > self::$lastMilliseconds) {
            self::$lastMilliseconds = $milliseconds;
            self::$sequence = random_int(0, 0x7FF);
        } elseif (self::$sequence < 0xFFF) {
            self::$sequence++;
        } else {
            self::$lastMilliseconds++;
            self::$sequence = 0;
        }

        $bytes = substr(pack('J', self::$lastMilliseconds), 2, 6) . pack('n', self::$sequence) . random_bytes(8);

        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
