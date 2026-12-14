<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\SecretToken;
use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use DateInterval;

/**
 * One-time links for invitations and password resets (`user_links`
 * table). Their secret is random and stored only as a hash, each works
 * once, until it expires, and a person has at most one: issuing a link
 * replaces the one before.
 */
final readonly class UserLinks
{
    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    /**
     * Issues a link for a person, replacing any they had.
     *
     * @return array{0: string, 1: UserLink} the link's secret and the link
     */
    public function issue(string $userId, LinkPurpose $purpose): array
    {
        $secret = SecretToken::generate();
        $now = $this->clock->now();
        $link = new UserLink($userId, $purpose, Timestamp::format($now->add(new DateInterval($purpose->lifetime()))));

        $this->revokeFor($userId);
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('user_links') . ' WHERE expires_at <= :now',
            ['now' => Timestamp::format($now)],
        );
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('user_links')
            . ' (token_hash, user_id, purpose, created_at, expires_at)'
            . ' VALUES (:token_hash, :user_id, :purpose, :created_at, :expires_at)',
            [
                'token_hash' => SecretToken::hash($secret),
                'user_id' => $userId,
                'purpose' => $purpose->value,
                'created_at' => Timestamp::format($now),
                'expires_at' => $link->expiresAt,
            ],
        );

        return [$secret, $link];
    }

    /**
     * The live link with this secret, or null when it is unknown, used, or
     * expired.
     */
    public function find(string $secret): ?UserLink
    {
        return $this->live('token_hash = :hash', ['hash' => SecretToken::hash($secret)])[0] ?? null;
    }

    /**
     * Every live link, by the person it is for.
     *
     * @return array<string, UserLink>
     */
    public function pending(): array
    {
        $links = [];

        foreach ($this->live('1 = 1', []) as $link) {
            $links[$link->userId] = $link;
        }

        return $links;
    }

    /**
     * Uses up the link with this secret, and says whether this call did:
     * of two requests racing with the same link, only one gets true.
     */
    public function consume(string $secret): bool
    {
        return $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('user_links') . ' WHERE token_hash = :hash',
            ['hash' => SecretToken::hash($secret)],
        ) === 1;
    }

    public function revokeFor(string $userId): void
    {
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('user_links') . ' WHERE user_id = :user_id',
            ['user_id' => $userId],
        );
    }

    /**
     * @param  array<string, string>  $parameters
     * @return list<UserLink>
     */
    private function live(string $condition, array $parameters): array
    {
        $links = [];
        $rows = $this->connection->fetchAll(
            'SELECT user_id, purpose, expires_at FROM ' . $this->connection->table('user_links')
            . " WHERE {$condition} AND expires_at > :now",
            $parameters + ['now' => Timestamp::format($this->clock->now())],
        );

        foreach ($rows as $row) {
            $purpose = is_string($row['purpose']) ? LinkPurpose::tryFrom($row['purpose']) : null;

            if ($purpose !== null && is_string($row['user_id']) && is_string($row['expires_at'])) {
                $links[] = new UserLink($row['user_id'], $purpose, $row['expires_at']);
            }
        }

        return $links;
    }
}
