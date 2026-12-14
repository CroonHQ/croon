<?php

declare(strict_types=1);

namespace Croon\Operations\Tokens;

/**
 * Validated input of `tokens.revoke`.
 */
final readonly class RevokeTokenInput
{
    public function __construct(public string $id) {}
}
