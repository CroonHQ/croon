<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Auth\Actor;
use Croon\Auth\ActorType;
use Croon\Auth\Authenticator;
use Croon\Support\Clock;
use DateTimeImmutable;

/**
 * Tickets that let whoever holds one send the chunks of a single upload
 * without the credentials of the actor who started it. An agent connected
 * over MCP never sees its own access token, so `uploads.start` hands it a
 * ticket (`cru_…`) to send the file with from a shell. A ticket names the
 * upload, its actor, and its expiry, signed with a key derived from the
 * installation's secret, so nothing is stored. Resolving one goes through
 * the actor's current access, so revoking a token or changing a role takes
 * effect at the next chunk. One issued to a signed-in person is not tied
 * to their session: it lasts its hour, for its upload.
 */
final readonly class UploadTickets
{
    public const string PREFIX = 'cru_';

    /** How long a ticket lasts, in seconds. */
    public const int LIFETIME = 3600;

    private string $key;

    public function __construct(
        string $secret,
        private Clock $clock,
        private Authenticator $authenticator,
    ) {
        $this->key = hash_hkdf('sha256', $secret, 32, 'croon:uploads');
    }

    /**
     * A ticket for the upload, which `$actor` started, and when it expires.
     *
     * @return array{ticket: string, expiresAt: DateTimeImmutable}
     */
    public function issue(Upload $upload, Actor $actor): array
    {
        $expiresAt = $this->clock->now()->modify(sprintf('+%d seconds', self::LIFETIME));
        $payload = self::encode(json_encode(
            ['upload' => $upload->id, 'type' => $actor->type->value, 'id' => $actor->id, 'expires' => $expiresAt->getTimestamp()],
            JSON_THROW_ON_ERROR,
        ));

        return ['ticket' => self::PREFIX . $payload . '.' . $this->signature($payload), 'expiresAt' => $expiresAt];
    }

    /**
     * The actor a ticket for the upload `$uploadId` acts as, with their
     * current access; null when it is not one of ours, was altered, has
     * expired, is for another upload, or its actor can no longer act.
     */
    public function resolve(string $ticket, string $uploadId): ?Actor
    {
        if (! str_starts_with($ticket, self::PREFIX)) {
            return null;
        }

        $parts = explode('.', substr($ticket, strlen(self::PREFIX)));

        if (count($parts) !== 2 || ! hash_equals($this->signature($parts[0]), $parts[1])) {
            return null;
        }

        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $claims = $decoded === false ? null : json_decode($decoded, true);
        $type = is_array($claims) && is_string($claims['type'] ?? null) ? ActorType::tryFrom($claims['type']) : null;

        if (
            $type === null
            || ($claims['upload'] ?? null) !== $uploadId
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
