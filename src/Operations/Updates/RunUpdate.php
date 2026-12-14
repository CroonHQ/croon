<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\Jobs\BatchLimits;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\LogsItself;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationLog;
use Croon\Operations\Outcome;
use Croon\Operations\Shape;
use Croon\Update\ReleaseInstaller;

/**
 * Runs one batch of an update (`id`) and returns the job, as
 * `backups.run` does: clients call it again while the job runs and has no
 * `error`. The batch that replaces the code takes one request on its own;
 * the next one runs in the new version. Only the batches that end the job
 * or replace the code are logged.
 */
final readonly class RunUpdate extends UpdateOperation implements LogsItself
{
    public function __construct(
        private JobRepository $jobs,
        private ReleaseInstaller $installer,
        private OperationLog $log,
    ) {}

    public function name(): string
    {
        return 'updates.run';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Runs one batch of an update and returns the job; call it again while the job runs and has no `error`.',
            Shape::object([
                'id' => Shape::uuid('ID of the update job, from `updates.start`, `updates.upload`, or `updates.status`.'),
            ]),
        );
    }

    public function parse(array $input): UpdateJobInput
    {
        return UpdateJobInput::parse($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateJobInput);
        $startedAt = hrtime(true);
        $job = self::updateJob($this->jobs, $input->id, lock: true);

        if (! $job->state->runs()) {
            return ['job' => $job->toArray()];
        }

        $swapping = ($job->data['stage'] ?? null) === 'swap';
        $ran = $this->jobs->save($this->installer->run($job, new BatchLimits()));
        $ended = in_array($ran->state, [JobState::Done, JobState::Failed], true);

        if ($ended || $swapping) {
            $outcome = $ran->state === JobState::Failed || $ran->error !== null ? Outcome::Failed : Outcome::Succeeded;
            $details = ['id' => $ran->id, 'version' => $ran->input['version'] ?? null, 'stage' => $ran->report['stage'] ?? null];
            $this->log->record($this->name(), $context->actor, $outcome, $details, intdiv(hrtime(true) - $startedAt, 1_000_000), $context->now, $ran->error);
        }

        return ['job' => $ran->toArray()];
    }
}
