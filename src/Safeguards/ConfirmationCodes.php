<?php

declare(strict_types=1);

namespace Croon\Safeguards;

use DateTimeImmutable;

/**
 * Codes that stand for one destructive call waiting for a person's yes. A
 * code (`crc_…`) names the token, the operation, a fingerprint of the
 * exact input, and when it lapses, signed with a key derived from the
 * installation's secret: nothing is stored, and a code is good only for
 * the call it was issued for, by the token it was issued to.
 */
final readonly class ConfirmationCodes
{
    public const string PREFIX = 'crc_';

    /** How long the person has to answer, in seconds. */
    public const int LIFETIME = 600;

    private string $key;

    public function __construct(string $secret)
    {
        $this->key = hash_hkdf('sha256', $secret, 32, 'croon:confirmations');
    }

    /**
     * @param  array<mixed>  $input
     */
    public function issue(string $tokenId, string $operation, array $input, DateTimeImmutable $now): string
    {
        $payload = self::encode(json_encode(
            ['token' => $tokenId, 'call' => self::fingerprint($operation, $input), 'expires' => $now->getTimestamp() + self::LIFETIME],
            JSON_THROW_ON_ERROR,
        ));

        return self::PREFIX . $payload . '.' . $this->signature($payload);
    }

    /**
     * Whether a code was issued by this installation to this token for
     * this very call, and has not lapsed.
     *
     * @param  array<mixed>  $input
     */
    public function verifies(string $code, string $tokenId, string $operation, array $input, DateTimeImmutable $now): bool
    {
        if (! str_starts_with($code, self::PREFIX)) {
            return false;
        }

        $parts = explode('.', substr($code, strlen(self::PREFIX)));

        if (count($parts) !== 2 || ! hash_equals($this->signature($parts[0]), $parts[1])) {
            return false;
        }

        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $claims = $decoded === false ? null : json_decode($decoded, true);

        return is_array($claims)
            && ($claims['token'] ?? null) === $tokenId
            && ($claims['call'] ?? null) === self::fingerprint($operation, $input)
            && is_int($claims['expires'] ?? null)
            && $claims['expires'] > $now->getTimestamp();
    }

    /**
     * What identifies a call: the operation and its input, whatever the
     * order of its keys.
     *
     * @param  array<mixed>  $input
     */
    public static function fingerprint(string $operation, array $input): string
    {
        return hash('sha256', $operation . "\n" . json_encode(self::sorted($input), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn(mixed $item): mixed => is_array($item) ? self::sorted($item) : $item, $value);
    }

    private function signature(string $payload): string
    {
        return self::encode(hash_hmac('sha256', self::PREFIX . $payload, $this->key, true));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
