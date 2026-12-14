<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * The person a record write guard keeps a record to (see
 * `RecordWriteGuard`), named in the refusal so whoever is refused knows
 * whom to ask. Part of the extension contract (see https://croon.dev/docs/extensions).
 */
final readonly class RecordHolder
{
    public function __construct(
        public string $id,
        public string $name,
    ) {}
}
