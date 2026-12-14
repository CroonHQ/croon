<?php

declare(strict_types=1);

namespace Croon\Previews;

use Croon\Auth\Actor;
use Croon\Auth\ActorType;
use Croon\Auth\Authenticator;
use Croon\Support\Clock;
use DateTimeImmutable;

/**
 * Short-lived credentials that let a site preview drafts on behalf of the
 * person (or API token) who opened the preview, instead of a preview token
 * shared with the site. A credential (`crp_…`) names its actor and its
 * expiry, signed with a key derived from the installation's secret, so
 * nothing is stored. Resolving one goes through the actor's current access,
 * so deactivating a person, revoking a token, or changing a role takes
 * effect at the next request.
 */
final readonly class PreviewCredentials
{
    public const string PREFIX = 'crp_';

    /** How long a credential lasts, in seconds. */
    public const int LIFETIME = 3600;

    private string $key;

    public function __construct(
        string $secret,
        private Clock $clock,
        private Authenticator $authenticator,
    ) {
        $this->key = hash_hkdf('sha256', $secret, 32, 'croon:previews');
    }

    /**
     * A credential for the actor, and when it expires.
     *
     * @return array{credential: string, expiresAt: DateTimeImmutable}
     */
    public function issue(Actor $actor): array
    {
        $expiresAt = $this->clock->now()->modify(sprintf('+%d seconds', self::LIFETIME));
        $payload = self::encode(json_encode(
            ['type' => $actor->type->value, 'id' => $actor->id, 'expires' => $expiresAt->getTimestamp()],
            JSON_THROW_ON_ERROR,
        ));

        return ['credential' => self::PREFIX . $payload . '.' . $this->signature($payload), 'expiresAt' => $expiresAt];
    }

    /**
     * The actor a credential acts as, with their current access; null when
     * it is not one of ours, was altered, has expired, or its actor can no
     * longer act.
     */
    public function resolve(string $credential): ?Actor
    {
        if (! str_starts_with($credential, self::PREFIX)) {
            return null;
        }

        $parts = explode('.', substr($credential, strlen(self::PREFIX)));

        if (count($parts) !== 2 || ! hash_equals($this->signature($parts[0]), $parts[1])) {
            return null;
        }

        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $claims = $decoded === false ? null : json_decode($decoded, true);
        $type = is_array($claims) && is_string($claims['type'] ?? null) ? ActorType::tryFrom($claims['type']) : null;

        if (
            $type === null
            || ! is_string($claims['id'] ?? null)
            || ! is_int($claims['expires'] ?? null)
            || $claims['expires'] <= $this->clock->now()->getTimestamp()
        ) {
            return null;
        }

        return $this->authenticator->actor($type, $claims['id']);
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
