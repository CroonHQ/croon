<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * One job, with its state, progress, and report.
 */
final readonly class GetJob extends JobOperation
{
    public function name(): string
    {
        return 'jobs.get';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns one job with its state, progress, and report.',
            Shape::object([
                'id' => Shape::uuid('ID of the job.'),
            ]),
        );
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['job' => JobView::of($this->job($input), $context->actor->access)];
    }
}
