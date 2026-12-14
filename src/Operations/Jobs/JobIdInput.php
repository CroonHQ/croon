<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

/**
 * Validated input of job operations that name one job; `options`, the rest
 * of the input of `jobs.confirm`, which the job's handler reads.
 */
final readonly class JobIdInput
{
    /**
     * @param  array<mixed>  $options
     */
    public function __construct(
        public string $id,
        public array $options = [],
    ) {}
}
