<?php

declare(strict_types=1);

namespace Croon\Packages;

use SensitiveParameter;

/**
 * Encrypts the private parts of a package (people, secrets) with a
 * password the admin chooses, so they read only where that password is
 * given: a key is derived from it with Argon2id (`sodium_crypto_pwhash`)
 * and a random salt, and each part is sealed with XSalsa20-Poly1305
 * (`sodium_crypto_secretbox`) under its own random nonce, which comes
 * first in the sealed text. The derivation's cost is the libsodium
 * "interactive" level (2 passes, 64 MiB, which libsodium allocates outside
 * PHP's memory limit), about a tenth of a second on shared hosting; it and
 * the salt travel in the manifest, so a later version that raises the cost
 * still opens older packages. A wrong password, or an altered part, does
 * not open.
 */
final readonly class PasswordBox
{
    public const string ALGORITHM = 'argon2id13+xsalsa20poly1305';

    public const int PASSWORD_MIN_LENGTH = 10;

    public function __construct(
        public string $salt,
        public int $opsLimit,
        public int $memLimit,
    ) {}

    /**
     * Whether this server can encrypt and decrypt private parts.
     */
    public static function available(): bool
    {
        return function_exists('sodium_crypto_pwhash') && function_exists('sodium_crypto_secretbox') && defined('SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13');
    }

    /**
     * A box with a new random salt, at the interactive cost.
     */
    public static function create(): self
    {
        return new self(random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES), SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE);
    }

    /**
     * The box a manifest describes, or null when it describes none this
     * version reads (another algorithm, a cost beyond what it accepts).
     *
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $salt = is_string($data['salt'] ?? null) ? base64_decode($data['salt'], true) : false;
        $ops = $data['opsLimit'] ?? null;
        $mem = $data['memLimit'] ?? null;

        if (($data['algorithm'] ?? null) !== self::ALGORITHM || ! is_string($salt) || strlen($salt) !== 16 || ! is_int($ops) || ! is_int($mem)) {
            return null;
        }

        // Bounds that keep a crafted manifest from making the server work for minutes.
        return $ops >= 1 && $ops <= 10 && $mem >= 8_192 && $mem <= 268_435_456 ? new self($salt, $ops, $mem) : null;
    }

    /**
     * @return array{algorithm: string, salt: string, opsLimit: int, memLimit: int}
     */
    public function toArray(): array
    {
        return ['algorithm' => self::ALGORITHM, 'salt' => base64_encode($this->salt), 'opsLimit' => $this->opsLimit, 'memLimit' => $this->memLimit];
    }

    /**
     * The key `$password` gives with this box's salt and cost.
     */
    public function key(#[SensitiveParameter] string $password): string
    {
        return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $password, $this->salt, $this->opsLimit, $this->memLimit, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    public static function seal(string $plain, #[SensitiveParameter] string $key): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return $nonce . sodium_crypto_secretbox($plain, $nonce, $key);
    }

    /**
     * The plain text, or null for a wrong key or an altered text.
     */
    public static function open(string $sealed, #[SensitiveParameter] string $key): ?string
    {
        if (strlen($sealed) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $plain = sodium_crypto_secretbox_open(substr($sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);

        return is_string($plain) ? $plain : null;
    }
}
