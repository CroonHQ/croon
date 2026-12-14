<?php

declare(strict_types=1);

namespace Croon\Operations\Seeders;

/**
 * Validated input of the operations that mark a record as initial data or
 * take the mark off: the record's ID.
 */
final readonly class SeederInput
{
    public function __construct(public string $recordId) {}
}
