<?php

declare(strict_types=1);

namespace Croon\OAuth;

use Croon\Auth\DestructiveCalls;
use Croon\Auth\SecretToken;
use Croon\Database\Connection;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use DateTimeImmutable;

/**
 * Stores the agents people connected by signing in, with the hashes of
 * their tokens. An access token lasts an hour; the refresh token that
 * renews it is replaced at each use, and the connection ends after ninety
 * days without one, or at once when someone revokes it. Every refresh
 * token a connection replaced is remembered while it lasts: any of them
 * showing up again means it leaked, so the connection is ended.
 */
final readonly class AgentConnections
{
    public const string ACCESS_PREFIX = 'cra_';

    public const string REFRESH_PREFIX = 'crr_';

    /** How long an access token lasts, in seconds. */
    public const int ACCESS_LIFETIME = 3600;

    /** How long a connection lasts without being used, in seconds. */
    private const int IDLE_LIFETIME = 90 * 86400;

    /** Last use is recorded at most this often, in seconds, to avoid a write per request. */
    private const int TOUCH_INTERVAL = 60;

    public function __construct(private Connection $connection) {}

    /**
     * Connects an agent and issues its first tokens.
     *
     * @return array{connection: AgentConnection, accessToken: string, refreshToken: string}
     */
    public function create(OAuthClient $client, string $userId, string $role, DestructiveCalls $destructive, DateTimeImmutable $now): array
    {
        // Connections nobody renewed are gone for good.
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('agent_connections') . ' WHERE expires_at <= :now',
            ['now' => Timestamp::format($now)],
        );
        $this->forgetSpentOfEnded();
        [$access, $refresh] = [SecretToken::generate(self::ACCESS_PREFIX), SecretToken::generate(self::REFRESH_PREFIX)];
        $row = [
            'id' => Uuid::v7(),
            'client_key' => $client->key,
            'client_name' => mb_substr($client->name, 0, 191),
            'user_id' => $userId,
            'role' => $role,
            'destructive' => $destructive->value,
            'access_hash' => SecretToken::hash($access),
            'access_expires_at' => Timestamp::format($now->modify(sprintf('+%d seconds', self::ACCESS_LIFETIME))),
            'refresh_hash' => SecretToken::hash($refresh),
            'expires_at' => Timestamp::format($now->modify(sprintf('+%d seconds', self::IDLE_LIFETIME))),
            'created_at' => Timestamp::format($now),
        ];
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('agent_connections')
            . ' (id, client_key, client_name, user_id, role, destructive, access_hash, access_expires_at, refresh_hash, expires_at, created_at)'
            . ' VALUES (:id, :client_key, :client_name, :user_id, :role, :destructive, :access_hash, :access_expires_at, :refresh_hash, :expires_at, :created_at)',
            $row,
        );

        return ['connection' => AgentConnection::fromRow($row), 'accessToken' => $access, 'refreshToken' => $refresh];
    }

    /**
     * The connection an access token belongs to, while the token lasts.
     */
    public function byAccessToken(string $token, DateTimeImmutable $now): ?AgentConnection
    {
        if (! str_starts_with($token, self::ACCESS_PREFIX)) {
            return null;
        }

        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('agent_connections') . ' WHERE access_hash = :hash AND access_expires_at > :now',
            ['hash' => SecretToken::hash($token), 'now' => Timestamp::format($now)],
        )[0] ?? null;

        if ($row === null) {
            return null;
        }

        $connection = AgentConnection::fromRow($row);

        if ($connection->lastUsedAt === null || Timestamp::parse($connection->lastUsedAt)->getTimestamp() + self::TOUCH_INTERVAL <= $now->getTimestamp()) {
            $this->connection->execute(
                'UPDATE ' . $this->connection->table('agent_connections') . ' SET last_used_at = :now WHERE id = :id',
                ['now' => Timestamp::format($now), 'id' => $connection->id],
            );
        }

        return $connection;
    }

    /**
     * The connection `$id`, unless it has lapsed.
     */
    public function find(string $id, DateTimeImmutable $now): ?AgentConnection
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('agent_connections') . ' WHERE id = :id AND expires_at > :now',
            ['id' => $id, 'now' => Timestamp::format($now)],
        )[0] ?? null;

        return $row === null ? null : AgentConnection::fromRow($row);
    }

    /**
     * Replaces the tokens of the connection a refresh token belongs to,
     * for the client it was issued to. Null when the token is unknown,
     * the connection lapsed, or the token had been replaced before, in
     * which case the connection is ended.
     *
     * The replacement is one statement that only the request holding the
     * current token can win, so two requests with the same token never
     * both get tokens; the one that loses is a reuse like any other. That
     * statement also keeps the token it replaces as `previous_refresh_hash`,
     * so the loser finds it even before the winner adds it to the spent
     * tokens, where every older one stays (RFC 9700 §4.14.2).
     *
     * @return array{connection: AgentConnection, accessToken: string, refreshToken: string}|null
     */
    public function refresh(string $refreshToken, OAuthClient $client, DateTimeImmutable $now): ?array
    {
        $table = $this->connection->table('agent_connections');
        $hash = SecretToken::hash($refreshToken);
        [$access, $refresh] = [SecretToken::generate(self::ACCESS_PREFIX), SecretToken::generate(self::REFRESH_PREFIX)];
        $replaced = $this->connection->execute(
            "UPDATE {$table} SET access_hash = :access_hash, access_expires_at = :access_expires_at, refresh_hash = :refresh_hash,"
            . ' previous_refresh_hash = :hash, expires_at = :expires_at'
            . ' WHERE refresh_hash = :current AND client_key = :client AND expires_at > :now',
            [
                'access_hash' => SecretToken::hash($access),
                'access_expires_at' => Timestamp::format($now->modify(sprintf('+%d seconds', self::ACCESS_LIFETIME))),
                'refresh_hash' => SecretToken::hash($refresh),
                'hash' => $hash,
                'expires_at' => Timestamp::format($now->modify(sprintf('+%d seconds', self::IDLE_LIFETIME))),
                'current' => $hash,
                'client' => $client->key,
                'now' => Timestamp::format($now),
            ],
        );

        $spent = $this->connection->table('spent_refresh_tokens');

        if ($replaced !== 1) {
            // A token already replaced: whoever sends it should not have it.
            $this->connection->execute(
                "DELETE FROM {$table} WHERE previous_refresh_hash = :hash"
                . " OR id IN (SELECT connection_id FROM {$spent} WHERE refresh_hash = :hash)",
                ['hash' => $hash],
            );
            $this->forgetSpentOfEnded();

            return null;
        }

        $row = $this->connection->fetchAll("SELECT * FROM {$table} WHERE refresh_hash = :hash", ['hash' => SecretToken::hash($refresh)])[0] ?? null;

        if ($row === null) {
            return null;
        }

        $connection = AgentConnection::fromRow($row);
        $this->connection->execute(
            "INSERT INTO {$spent} (refresh_hash, connection_id) VALUES (:hash, :connection)",
            ['hash' => $hash, 'connection' => $connection->id],
        );

        return ['connection' => $connection, 'accessToken' => $access, 'refreshToken' => $refresh];
    }

    /**
     * How many connections work with each role, by role ID.
     *
     * @return array<string, int>
     */
    public function countByRole(DateTimeImmutable $now): array
    {
        $counts = [];

        foreach ($this->connection->fetchAll(
            'SELECT role, COUNT(*) AS connections FROM ' . $this->connection->table('agent_connections') . ' WHERE expires_at > :now GROUP BY role',
            ['now' => Timestamp::format($now)],
        ) as $row) {
            if (is_string($row['role'] ?? null) && is_numeric($row['connections'] ?? null)) {
                $counts[$row['role']] = (int) $row['connections'];
            }
        }

        return $counts;
    }

    /**
     * Connections that have not lapsed, newest first: one person's, or
     * everyone's.
     *
     * @return list<AgentConnection>
     */
    public function all(DateTimeImmutable $now, ?string $userId = null): array
    {
        return array_map(
            AgentConnection::fromRow(...),
            $this->connection->fetchAll(
                'SELECT * FROM ' . $this->connection->table('agent_connections') . ' WHERE expires_at > :now'
                . ($userId === null ? '' : ' AND user_id = :user_id') . ' ORDER BY id DESC',
                ['now' => Timestamp::format($now)] + ($userId === null ? [] : ['user_id' => $userId]),
            ),
        );
    }

    /**
     * Ends a connection: its tokens stop working at once.
     */
    public function revoke(string $id): bool
    {
        $revoked = $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('agent_connections') . ' WHERE id = :id',
            ['id' => $id],
        ) === 1;
        $this->forgetSpentOfEnded();

        return $revoked;
    }

    /**
     * Ends every connection a person made, and the codes waiting to become
     * one: whoever chooses their password again leaves no agent behind.
     */
    public function revokeFor(string $userId): void
    {
        foreach (['agent_connections', 'oauth_codes'] as $table) {
            $this->connection->execute('DELETE FROM ' . $this->connection->table($table) . ' WHERE user_id = :id', ['id' => $userId]);
        }

        $this->forgetSpentOfEnded();
    }

    /**
     * Drops the spent refresh tokens of connections that no longer exist,
     * however they ended (revoked, lapsed, or their person deleted): with
     * the connection gone, a reuse has nothing left to end.
     */
    private function forgetSpentOfEnded(): void
    {
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('spent_refresh_tokens')
            . ' WHERE connection_id NOT IN (SELECT id FROM ' . $this->connection->table('agent_connections') . ')',
        );
    }
}
