<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Users\User;
use Croon\Users\UserRepository;
use DateInterval;

/**
 * Panel sign-in sessions, stored in the database so they can be ended on the
 * server. A session expires after two weeks without use, and works only
 * while its person is active.
 */
final readonly class SessionStore
{
    public const string IDLE_LIFETIME = 'P14D';

    /** Expiry is extended at most this often, to avoid a write per request. */
    private const string TOUCH_INTERVAL = 'PT1H';

    public function __construct(
        private Connection $connection,
        private UserRepository $users,
        private Clock $clock,
    ) {}

    /**
     * Starts a session and returns its secret, to be sent as a cookie.
     */
    public function start(User $user): string
    {
        $secret = SecretToken::generate();
        $now = $this->clock->now();

        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('sessions') . ' WHERE expires_at <= :now',
            ['now' => Timestamp::format($now)],
        );
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('sessions')
            . ' (token_hash, user_id, created_at, last_used_at, expires_at)'
            . ' VALUES (:token_hash, :user_id, :now, :now, :expires_at)',
            [
                'token_hash' => SecretToken::hash($secret),
                'user_id' => $user->id,
                'now' => Timestamp::format($now),
                'expires_at' => Timestamp::format($now->add(new DateInterval(self::IDLE_LIFETIME))),
            ],
        );

        return $secret;
    }

    /**
     * The user of a live session, or null when the secret is unknown, the
     * session has expired, or its person is no longer active.
     */
    public function resolve(string $secret): ?User
    {
        $hash = SecretToken::hash($secret);
        $row = $this->connection->fetchAll(
            'SELECT user_id, last_used_at, expires_at FROM ' . $this->connection->table('sessions')
            . ' WHERE token_hash = :hash',
            ['hash' => $hash],
        )[0] ?? null;
        $now = $this->clock->now();

        if (
            ! is_string($row['user_id'] ?? null)
            || ! is_string($row['expires_at'] ?? null)
            || ! is_string($row['last_used_at'] ?? null)
            || Timestamp::parse($row['expires_at']) <= $now
        ) {
            return null;
        }

        if (Timestamp::parse($row['last_used_at'])->add(new DateInterval(self::TOUCH_INTERVAL)) <= $now) {
            $this->connection->execute(
                'UPDATE ' . $this->connection->table('sessions')
                . ' SET last_used_at = :now, expires_at = :expires_at WHERE token_hash = :hash',
                [
                    'now' => Timestamp::format($now),
                    'expires_at' => Timestamp::format($now->add(new DateInterval(self::IDLE_LIFETIME))),
                    'hash' => $hash,
                ],
            );
        }

        $user = $this->users->find($row['user_id']);

        return $user?->isActive() === true ? $user : null;
    }

    /**
     * Ends every session of a person, except the one whose hash is
     * `$keep`, such as the session that just changed the password.
     */
    public function endAll(string $userId, ?string $keep = null): void
    {
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('sessions') . ' WHERE user_id = :user_id AND token_hash <> :keep',
            ['user_id' => $userId, 'keep' => $keep ?? ''],
        );
    }

    public function end(string $secret): void
    {
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('sessions') . ' WHERE token_hash = :hash',
            ['hash' => SecretToken::hash($secret)],
        );
    }
}
