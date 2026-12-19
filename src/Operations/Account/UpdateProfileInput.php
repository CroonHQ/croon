<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

/**
 * Validated input of `profile.update`.
 */
final readonly class UpdateProfileInput
{
    public function __construct(
        public string $name,
        public string $email,
        public ?string $currentPassword,
        public bool $passwordConfirmed = false,
    ) {}
}
