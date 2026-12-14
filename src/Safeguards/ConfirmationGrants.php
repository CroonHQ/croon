<?php

declare(strict_types=1);

namespace Croon\Safeguards;

use Croon\Database\Connection;
use Croon\Support\Timestamp;
use DateTimeImmutable;

/**
 * The "do not ask again" a person gave an agent: for a while, one token
 * runs one destructive operation without a confirmation per call, so
 * deleting fifty records is one yes and not fifty. One row per token and
 * operation, replaced when given again.
 */
final readonly class ConfirmationGrants
{
    public function __construct(private Connection $connection) {}

    public function active(string $tokenId, string $operation, DateTimeImmutable $now): bool
    {
        return $this->connection->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->connection->table('confirmation_grants')
            . ' WHERE token_id = :token_id AND operation = :operation AND expires_at > :now',
            ['token_id' => $tokenId, 'operation' => $operation, 'now' => Timestamp::format($now)],
        ) > 0;
    }

    public function give(string $tokenId, string $operation, DateTimeImmutable $expiresAt): void
    {
        $this->connection->transaction(function () use ($tokenId, $operation, $expiresAt): void {
            $this->connection->execute(
                'DELETE FROM ' . $this->connection->table('confirmation_grants') . ' WHERE token_id = :token_id AND operation = :operation',
                ['token_id' => $tokenId, 'operation' => $operation],
            );
            $this->connection->execute(
                'INSERT INTO ' . $this->connection->table('confirmation_grants') . ' (token_id, operation, expires_at) VALUES (:token_id, :operation, :expires_at)',
                ['token_id' => $tokenId, 'operation' => $operation, 'expires_at' => Timestamp::format($expiresAt)],
            );
        });
    }
}
