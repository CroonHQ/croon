<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Support\Clock;
use SensitiveParameter;

/**
 * Signs texts with a key derived from the installation's secret
 * (`config.php`), which never leaves the server: a signature is the time
 * it ends, in Unix seconds, and an HMAC-SHA256 of that time and the text
 * (`1767225600.<base64url>`), so neither can change without it failing.
 */
final readonly class SecretSigner implements Signer
{
    private string $key;

    public function __construct(
        #[SensitiveParameter]
        string $secret,
        private Clock $clock,
    ) {
        $this->key = hash_hmac('sha256', 'croon/extension-signer', $secret, true);
    }

    public function sign(string $payload, int $ttlSeconds): string
    {
        $expires = (string) ($this->clock->now()->getTimestamp() + $ttlSeconds);

        return $expires . '.' . $this->mac($expires, $payload);
    }

    public function verify(string $payload, string $signature): bool
    {
        if (preg_match('/^(\d{1,12})\.([A-Za-z0-9_-]{43})$/D', $signature, $parts) !== 1) {
            return false;
        }

        return hash_equals($this->mac($parts[1], $payload), $parts[2])
            && (int) $parts[1] >= $this->clock->now()->getTimestamp();
    }

    private function mac(string $expires, string $payload): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $expires . "\n" . $payload, $this->key, true)), '+/', '-_'), '=');
    }
}
