<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Update\ReleaseInstaller;

/**
 * Stops an update before it replaces the code (`id`), removing what it
 * downloaded and staged. Once confirmed it cannot stop: `swapping`.
 */
final readonly class CancelUpdate extends UpdateOperation
{
    public function __construct(
        private JobRepository $jobs,
        private ReleaseInstaller $installer,
    ) {}

    public function name(): string
    {
        return 'updates.cancel';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Stops an update before it replaces the code and removes what it downloaded. Refuses with `swapping` once confirmed and `finished` once ended.',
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
        $job = self::updateJob($this->jobs, $input->id, lock: true);

        if (! $job->state->isActive()) {
            throw new OperationConflict('finished');
        }

        if ($job->state === JobState::Converting) {
            throw new OperationConflict('swapping');
        }

        $cancelled = $this->jobs->save($job->withState(JobState::Cancelled));
        $this->installer->discard();

        return ['job' => $cancelled->toArray()];
    }
}
