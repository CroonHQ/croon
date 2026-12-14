<?php

declare(strict_types=1);

namespace Croon\Update;

use JsonException;

/**
 * A release manifest as it is published: a JSON envelope holding the
 * payload (the manifest's own JSON, as text) and the Ed25519 signature of
 * exactly those bytes, so verifying never depends on how JSON is
 * re-encoded:
 *
 *     {"format": 1, "payload": "{\"product\":\"croon\",...}", "signature": "<base64>"}
 *
 * The single-file installer (`web-installer/install.php`) reads the same
 * envelope with its own code, since it runs before Croon is there.
 */
final readonly class ReleaseSignature
{
    public const int FORMAT = 1;

    /** The largest manifest read, far above a release's (a few hundred KB). */
    public const int MAX_BYTES = 4_194_304;

    /**
     * @param  list<non-empty-string>  $keys  trusted public keys, raw bytes
     */
    public function __construct(private array $keys) {}

    /**
     * The manifest of a release of `$product` the envelope holds, once its
     * signature verifies with a trusted key.
     *
     * @throws UpdateFailed `sodium_missing`, `no_release_key`, `manifest_invalid`, or `signature_invalid`
     */
    public function verify(string $envelope, string $product = ReleaseManifest::PRODUCT): ReleaseManifest
    {
        return ReleaseManifest::fromPayload($this->payload($envelope), $product);
    }

    /**
     * The payload the envelope holds, once its signature verifies with a
     * trusted key, for any signed manifest (a release's, or Pro's).
     *
     * @throws UpdateFailed `sodium_missing`, `no_release_key`, `manifest_invalid`, or `signature_invalid`
     */
    public function payload(string $envelope): string
    {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new UpdateFailed('sodium_missing', 'Verifying releases needs the sodium extension.');
        }

        if ($this->keys === []) {
            throw new UpdateFailed('no_release_key', 'This installation trusts no release key.');
        }

        [$payload, $signature] = self::open($envelope);

        foreach ($this->keys as $key) {
            if (sodium_crypto_sign_verify_detached($signature, $payload, $key)) {
                return $payload;
            }
        }

        throw new UpdateFailed('signature_invalid', 'The manifest is not signed by a trusted release key.');
    }

    /**
     * Wraps a payload with its signature by `$secretKey` (64 raw bytes), as
     * `bin/sign-release` publishes it.
     *
     * @param  non-empty-string  $secretKey
     */
    public static function sign(string $payload, string $secretKey): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'payload' => $payload,
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $secretKey)),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }

    /**
     * @return array{string, non-empty-string} the payload and the raw signature
     *
     * @throws UpdateFailed `manifest_invalid`
     */
    private static function open(string $envelope): array
    {
        try {
            $data = json_decode($envelope, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UpdateFailed('manifest_invalid', 'The manifest is not JSON.', $exception);
        }

        $payload = is_array($data) ? ($data['payload'] ?? null) : null;
        $signature = is_array($data) && is_string($data['signature'] ?? null) ? base64_decode($data['signature'], true) : false;

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ! is_string($payload) || ! is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new UpdateFailed('manifest_invalid', 'The manifest is not a signed release envelope.');
        }

        return [$payload, $signature];
    }
}
