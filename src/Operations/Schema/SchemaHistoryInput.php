<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

/**
 * Validated input of `schema.history`.
 */
final readonly class SchemaHistoryInput
{
    public function __construct(
        public int $limit,
        public ?string $before,
    ) {}
}
