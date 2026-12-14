<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

/**
 * Validated input of `schema.apply`.
 */
final readonly class ApplySchemaInput
{
    public function __construct(public string $hash) {}
}
