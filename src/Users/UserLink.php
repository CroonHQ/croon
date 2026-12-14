<?php

declare(strict_types=1);

namespace Croon\Users;

/**
 * A live one-time link for a person: an invitation or a password reset.
 * Its secret exists only in the link itself.
 */
final readonly class UserLink
{
    public function __construct(
        public string $userId,
        public LinkPurpose $purpose,
        public string $expiresAt,
    ) {}

    /**
     * @return array{purpose: string, expiresAt: string}
     */
    public function toArray(): array
    {
        return ['purpose' => $this->purpose->value, 'expiresAt' => $this->expiresAt];
    }
}
