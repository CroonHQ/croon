<?php

declare(strict_types=1);

namespace Croon\Support;

use RuntimeException;

/**
 * Encrypts secrets kept in the database, such as a webhook's signing secret,
 * with a key derived from the installation's secret in config.php, which
 * never leaves the server: a database copy or a backup holds them only
 * encrypted. Each ciphertext is bound to where it is stored (`$context`,
 * such as `webhooks/secret/<id>`) as associated data, so a value copied
 * into another row or column no longer decrypts.
 *
 * Uses libsodium's XChaCha20-Poly1305 when PHP has it, else OpenSSL's
 * AES-256-GCM; the stored text names which (`s3:`, `o3:`), so either reads
 * what the other wrote on a server that has both. Texts of earlier versions
 * still decrypt: the second (`s2:`, `o2:`) and the first (`s1:`, `o1:`,
 * without associated data), both under a key derived with the product's
 * former name.
 */
final readonly class SecretBox
{
    private const string SODIUM = 's3:';

    private const string OPENSSL = 'o3:';

    private const string SODIUM_V2 = 's2:';

    private const string OPENSSL_V2 = 'o2:';

    private const string SODIUM_V1 = 's1:';

    private const string OPENSSL_V1 = 'o1:';

    private const string CIPHER = 'aes-256-gcm';

    private string $key;

    /** The key of texts written before the third version. */
    private string $legacyKey;

    /**
     * @param  string  $secret  the installation's secret
     * @param  string  $purpose  separates keys for different uses
     */
    public function __construct(string $secret, string $purpose)
    {
        $this->key = hash_hkdf('sha256', $secret, 32, 'croon:' . $purpose);
        $this->legacyKey = hash_hkdf('sha256', $secret, 32, 'supercms:' . $purpose);
    }

    public function encrypt(string $plain, string $context): string
    {
        if (function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

            return self::SODIUM . base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $context, $nonce, $this->key));
        }

        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, $context);

        if ($cipher === false) {
            throw new RuntimeException('Neither libsodium nor OpenSSL can encrypt on this server.');
        }

        return self::OPENSSL . base64_encode($iv . $tag . $cipher);
    }

    /**
     * The plain text, or null when it cannot be read: encrypted by another
     * installation (a restored backup), for another place, altered, or with
     * an extension this server lacks.
     */
    public function decrypt(string $stored, string $context): ?string
    {
        $bytes = base64_decode(substr($stored, 3), true);

        if ($bytes === false) {
            return null;
        }

        $plain = match (substr($stored, 0, 3)) {
            self::SODIUM => $this->openSodium($bytes, $context, $this->key),
            self::OPENSSL => $this->openOpenssl($bytes, $context, $this->key),
            self::SODIUM_V2 => $this->openSodium($bytes, $context, $this->legacyKey),
            self::OPENSSL_V2 => $this->openOpenssl($bytes, $context, $this->legacyKey),
            self::SODIUM_V1 => $this->openSodiumV1($bytes),
            self::OPENSSL_V1 => $this->openOpenssl($bytes, '', $this->legacyKey),
            default => false,
        };

        return is_string($plain) ? $plain : null;
    }

    private function openSodium(string $bytes, string $context, string $key): string|false
    {
        $length = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

        if (! function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt') || strlen($bytes) <= $length) {
            return false;
        }

        return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes, $length), $context, substr($bytes, 0, $length), $key);
    }

    private function openSodiumV1(string $bytes): string|false
    {
        $length = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;

        if (! function_exists('sodium_crypto_secretbox_open') || strlen($bytes) <= $length) {
            return false;
        }

        return sodium_crypto_secretbox_open(substr($bytes, $length), substr($bytes, 0, $length), $this->legacyKey);
    }

    private function openOpenssl(string $bytes, string $context, string $key): string|false
    {
        if (! function_exists('openssl_decrypt') || strlen($bytes) < 28) {
            return false;
        }

        return openssl_decrypt(substr($bytes, 28), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16), $context);
    }
}
