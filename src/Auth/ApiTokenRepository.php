<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use DateInterval;

/**
 * Stores API tokens. The secret is shown once, when the token is created;
 * afterwards only its hash exists.
 */
final readonly class ApiTokenRepository
{
    public const string SECRET_PREFIX = 'cr_';

    /** Last use is recorded at most this often, to avoid a write per request. */
    private const string TOUCH_INTERVAL = 'PT1M';

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    /**
     * @param  string  $role  ID of a built-in or custom role
     * @return array{0: ApiToken, 1: string} the token and its secret
     */
    public function create(string $name, string $role, bool $readOnly, DestructiveCalls $destructive, string $createdBy): array
    {
        $secret = SecretToken::generate(self::SECRET_PREFIX);
        $token = new ApiToken(
            id: Uuid::v7(),
            name: $name,
            role: $role,
            readOnly: $readOnly,
            destructive: $destructive,
            createdBy: $createdBy,
            createdAt: Timestamp::format($this->clock->now()),
            lastUsedAt: null,
        );

        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('api_tokens')
            . ' (id, token_hash, name, role, read_only, destructive, created_by, created_at)'
            . ' VALUES (:id, :token_hash, :name, :role, :read_only, :destructive, :created_by, :created_at)',
            [
                'id' => $token->id,
                'token_hash' => SecretToken::hash($secret),
                'name' => $token->name,
                'role' => $token->role,
                'read_only' => $token->readOnly ? 1 : 0,
                'destructive' => $token->destructive->value,
                'created_by' => $token->createdBy,
                'created_at' => $token->createdAt,
            ],
        );

        return [$token, $secret];
    }

    /**
     * @return list<ApiToken> newest first
     */
    public function all(): array
    {
        return array_map(
            ApiToken::fromRow(...),
            $this->connection->fetchAll(
                'SELECT * FROM ' . $this->connection->table('api_tokens') . ' ORDER BY created_at DESC, id DESC',
            ),
        );
    }

    public function find(string $id): ?ApiToken
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('api_tokens') . ' WHERE id = :id',
            ['id' => $id],
        )[0] ?? null;

        return $row === null ? null : ApiToken::fromRow($row);
    }

    /**
     * How many tokens act with each role, by role ID.
     *
     * @return array<string, int>
     */
    public function countByRole(): array
    {
        $counts = [];

        foreach ($this->connection->fetchAll('SELECT role, COUNT(*) AS tokens FROM ' . $this->connection->table('api_tokens') . ' GROUP BY role') as $row) {
            if (is_string($row['role']) && is_numeric($row['tokens'])) {
                $counts[$row['role']] = (int) $row['tokens'];
            }
        }

        return $counts;
    }

    public function revoke(string $id): bool
    {
        return $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('api_tokens') . ' WHERE id = :id',
            ['id' => $id],
        ) > 0;
    }

    public function resolve(string $secret): ?ApiToken
    {
        if (! str_starts_with($secret, self::SECRET_PREFIX)) {
            return null;
        }

        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('api_tokens') . ' WHERE token_hash = :hash',
            ['hash' => SecretToken::hash($secret)],
        )[0] ?? null;

        if ($row === null) {
            return null;
        }

        $token = ApiToken::fromRow($row);
        $now = $this->clock->now();

        if (
            $token->lastUsedAt === null
            || Timestamp::parse($token->lastUsedAt)->add(new DateInterval(self::TOUCH_INTERVAL)) <= $now
        ) {
            $this->connection->execute(
                'UPDATE ' . $this->connection->table('api_tokens') . ' SET last_used_at = :now WHERE id = :id',
                ['now' => Timestamp::format($now), 'id' => $token->id],
            );
        }

        return $token;
    }
}
