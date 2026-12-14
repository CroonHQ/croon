<?php

declare(strict_types=1);

namespace Croon\Operations\Tokens;

use Croon\Auth\DestructiveCalls;

/**
 * Validated input of `tokens.create`.
 */
final readonly class CreateTokenInput
{
    public function __construct(
        public string $name,
        public string $role,
        public bool $readOnly,
        public DestructiveCalls $destructive,
    ) {}
}
