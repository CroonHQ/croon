<?php

declare(strict_types=1);

namespace Croon\Update;

/**
 * The public keys that sign Croon releases (Ed25519, base64 of the 32
 * raw bytes). A release is installed only when its manifest verifies with
 * one of them, or with a key the installation's config.php adds
 * (`updates.keys`). Several keys let a new key be introduced before the old
 * one retires.
 *
 * The release owner generates the key pair offline (`bin/release-key`)
 * and keeps the secret key off the repository and off every server.
 */
final class ReleaseKeys
{
    /**
     * The release owner's key, made on 2026-11-19.
     *
     * @var list<string>
     */
    public const array PUBLIC_KEYS = ['7qUcTJ0RVO5HZwruRN9TPOWHSApMaDXcf/BWd3PX+Ng='];

    /**
     * The usable keys among `$keys` (base64), as raw bytes; anything that
     * is not a 32-byte key is left out.
     *
     * @param  list<string>  $keys
     * @return list<non-empty-string>
     */
    public static function decode(array $keys): array
    {
        $decoded = [];

        foreach ($keys as $key) {
            $raw = base64_decode($key, true);

            if ($raw !== false && strlen($raw) === 32) {
                $decoded[] = $raw;
            }
        }

        return array_values(array_unique($decoded));
    }

    /**
     * The embedded keys plus `$extra`, from config.php, as raw bytes.
     *
     * @param  list<string>  $extra
     * @return list<non-empty-string>
     */
    public static function trusted(array $extra = []): array
    {
        return self::decode([...self::PUBLIC_KEYS, ...$extra]);
    }
}
