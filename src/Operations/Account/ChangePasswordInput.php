<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

/**
 * Validated input of `password.update`.
 */
final readonly class ChangePasswordInput
{
    public function __construct(
        public string $current,
        public string $password,
    ) {}
}
