<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Cancels a job that has not started changing data (checking or checked).
 * A job that is converting is finished by running it: stopping halfway
 * would leave records in two shapes.
 */
final readonly class CancelJob extends JobOperation
{
    public function name(): string
    {
        return 'jobs.cancel';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Cancels a job that has not started changing data, that is checking or checked; refused with `converting` once it is converting, and with `finished` after it ended.',
            Shape::object([
                'id' => Shape::uuid('ID of the job.'),
            ]),
        );
    }

    public function execute(object $input, OperationContext $context): array
    {
        $job = $this->job($input, lock: true);

        if ($job->state === JobState::Converting) {
            throw new OperationConflict('converting');
        }

        if ($job->state !== JobState::Checking && $job->state !== JobState::Checked) {
            throw new OperationConflict('finished');
        }

        return ['job' => JobView::of($this->jobs->save($job->withState(JobState::Cancelled)), $context->actor->access)];
    }
}
