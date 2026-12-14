<?php

declare(strict_types=1);

namespace Croon\Operations\Jobs;

use Croon\Jobs\BatchLimits;
use Croon\Jobs\JobHandlers;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\LogsItself;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationLog;
use Croon\Operations\Outcome;
use Croon\Operations\Shape;

/**
 * Processes one batch of a job that is checking or converting, within the
 * limits of a shared host (`BatchLimits`), and returns the job. Clients call
 * it again while the state stays the same; a job in any other state comes
 * back unchanged. The job is locked first, so two clients running the same
 * job take turns, and the batch's time starts once it holds the lock. Only
 * the batch that ends a job (done or failed) is logged.
 */
final readonly class RunJob extends JobOperation implements LogsItself
{
    public function __construct(
        JobRepository $jobs,
        JobHandlers $handlers,
        private OperationLog $log,
    ) {
        parent::__construct($jobs, $handlers);
    }

    public function name(): string
    {
        return 'jobs.run';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Processes one batch of a job that is checking or converting and returns the job; call it again while the state stays the same. A job in any other state comes back unchanged.',
            Shape::object([
                'id' => Shape::uuid('ID of the job.'),
            ]),
        );
    }

    public function execute(object $input, OperationContext $context): array
    {
        $startedAt = hrtime(true);
        $job = $this->job($input, lock: true);

        if (! $job->state->runs()) {
            return ['job' => JobView::of($job, $context->actor->access)];
        }

        $ran = $this->jobs->save($this->handlers->for($job)->run($job, new BatchLimits()));

        if ($ran->state === JobState::Done || $ran->state === JobState::Failed) {
            $outcome = $ran->state === JobState::Done ? Outcome::Succeeded : Outcome::Failed;
            $this->log->record($this->name(), $context->actor, $outcome, ['id' => $ran->id], intdiv(hrtime(true) - $startedAt, 1_000_000), $context->now, $ran->error);
        }

        return ['job' => JobView::of($ran, $context->actor->access)];
    }
}
