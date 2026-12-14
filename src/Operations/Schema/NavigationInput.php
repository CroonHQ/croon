<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

/**
 * Input of `navigation.update`: the whole menu as decoded JSON, with IDs
 * given to new folders and links. It is read against the schema and the
 * roles when the change runs, under the schema lock.
 */
final readonly class NavigationInput
{
    /**
     * @param  array<mixed>  $data
     */
    public function __construct(public array $data) {}
}
