<?php

declare(strict_types=1);

namespace Croon\Operations\Users;

/**
 * Validated input of `users.delete`.
 */
final readonly class DeleteUserInput
{
    /**
     * @param  string|null  $transferTo  the active person who takes over the tokens and planned publications; null revokes the tokens
     */
    public function __construct(
        public string $id,
        public ?string $transferTo,
    ) {}
}
