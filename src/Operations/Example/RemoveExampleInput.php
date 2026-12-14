<?php

declare(strict_types=1);

namespace Croon\Operations\Example;

/**
 * Validated input of `example.remove`: the project's name as the person
 * typed it, or null when they typed none.
 */
final readonly class RemoveExampleInput
{
    public function __construct(public ?string $confirm) {}
}
