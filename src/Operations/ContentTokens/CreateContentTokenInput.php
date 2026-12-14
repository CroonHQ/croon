<?php

declare(strict_types=1);

namespace Croon\Operations\ContentTokens;

/**
 * Validated input of `contentTokens.create`.
 */
final readonly class CreateContentTokenInput
{
    public function __construct(
        public string $name,
        public bool $preview,
    ) {}
}
