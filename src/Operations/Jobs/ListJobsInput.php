<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

/**
 * Validated input of `jobs.list`.
 */
final readonly class ListJobsInput
{
    public function __construct(public ?string $modelId) {}
}
