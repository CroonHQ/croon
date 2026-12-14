<?php

declare(strict_types=1);

namespace Croon\Operations\Log;

/**
 * Validated input of `operations.list`.
 */
final readonly class ListOperationsInput
{
    public function __construct(
        public int $limit,
        public ?string $before,
    ) {}
}
