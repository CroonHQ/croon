<?php

declare(strict_types=1);

namespace Croon\OAuth;

use Croon\Auth\ApiToken;
use Croon\Auth\DestructiveCalls;
use UnexpectedValueException;

/**
 * An agent a person connected by signing in: the client it runs in, who
 * connected it, the role it works with, and what it does with destructive
 * operations. It acts as an API token of that person does, so roles, the
 * operation log, and the confirmations of destructive calls treat both
 * alike.
 */
final readonly class AgentConnection
{
    public function __construct(
        public string $id,
        public string $clientName,
        public string $userId,
        public string $role,
        public DestructiveCalls $destructive,
        public string $createdAt,
        public ?string $lastUsedAt,
        public string $expiresAt,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Agent connection row has no "%s".', $column));

        return new self(
            id: $text('id'),
            clientName: $text('client_name'),
            userId: $text('user_id'),
            role: $text('role'),
            destructive: DestructiveCalls::tryFrom($text('destructive'))
                ?? throw new UnexpectedValueException('Agent connection row has an unknown "destructive".'),
            createdAt: $text('created_at'),
            lastUsedAt: is_string($row['last_used_at'] ?? null) ? $row['last_used_at'] : null,
            expiresAt: $text('expires_at'),
        );
    }

    /**
     * The token the connection acts as: with its role, never read only,
     * created by the person who connected it.
     */
    public function asToken(): ApiToken
    {
        return new ApiToken($this->id, $this->clientName, $this->role, false, $this->destructive, $this->userId, $this->createdAt, $this->lastUsedAt);
    }

    /**
     * @return array{id: string, client: string, userId: string, role: string, destructive: string, createdAt: string, lastUsedAt: string|null, expiresAt: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'client' => $this->clientName,
            'userId' => $this->userId,
            'role' => $this->role,
            'destructive' => $this->destructive->value,
            'createdAt' => $this->createdAt,
            'lastUsedAt' => $this->lastUsedAt,
            'expiresAt' => $this->expiresAt,
        ];
    }
}
