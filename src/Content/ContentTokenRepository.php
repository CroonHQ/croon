<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Auth\SecretToken;
use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use DateInterval;

/**
 * Stores content tokens. The secret, prefixed `crt_` so it cannot be mistaken
 * for an admin token, is shown once; afterwards only its hash exists.
 */
final readonly class ContentTokenRepository
{
    public const string SECRET_PREFIX = 'crt_';

    /** Last use is recorded at most this often, to avoid a write per request. */
    private const string TOUCH_INTERVAL = 'PT1M';

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    /**
     * @return array{0: ContentToken, 1: string} the token and its secret
     */
    public function create(string $name, bool $preview, string $createdBy): array
    {
        $secret = SecretToken::generate(self::SECRET_PREFIX);
        $token = new ContentToken(Uuid::v7(), $name, $preview, $createdBy, Timestamp::format($this->clock->now()), null);

        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('content_tokens')
            . ' (id, token_hash, name, preview, created_by, created_at) VALUES (:id, :hash, :name, :preview, :created_by, :created_at)',
            [
                'id' => $token->id,
                'hash' => SecretToken::hash($secret),
                'name' => $token->name,
                'preview' => $token->preview ? 1 : 0,
                'created_by' => $token->createdBy,
                'created_at' => $token->createdAt,
            ],
        );

        return [$token, $secret];
    }

    /**
     * @return list<ContentToken> newest first
     */
    public function all(): array
    {
        return array_map(ContentToken::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('content_tokens') . ' ORDER BY created_at DESC, id DESC',
        ));
    }

    public function revoke(string $id): bool
    {
        return $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('content_tokens') . ' WHERE id = :id',
            ['id' => $id],
        ) > 0;
    }

    public function resolve(string $secret): ?ContentToken
    {
        if (! str_starts_with($secret, self::SECRET_PREFIX)) {
            return null;
        }

        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('content_tokens') . ' WHERE token_hash = :hash',
            ['hash' => SecretToken::hash($secret)],
        )[0] ?? null;

        if ($row === null) {
            return null;
        }

        $token = ContentToken::fromRow($row);
        $now = $this->clock->now();

        if ($token->lastUsedAt === null || Timestamp::parse($token->lastUsedAt)->add(new DateInterval(self::TOUCH_INTERVAL)) <= $now) {
            $this->connection->execute(
                'UPDATE ' . $this->connection->table('content_tokens') . ' SET last_used_at = :now WHERE id = :id',
                ['now' => Timestamp::format($now), 'id' => $token->id],
            );
        }

        return $token;
    }
}
