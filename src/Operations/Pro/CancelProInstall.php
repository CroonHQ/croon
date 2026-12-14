<?php

declare(strict_types=1);

namespace Croon\Operations\Pro;

use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Operations\Updates\UpdateJobInput;
use Croon\Update\ProInstaller;

/**
 * Stops a Pro install (`id`) before it puts the new Pro in place,
 * removing what it downloaded and staged. Once its files are checked and
 * it is putting them in place, it cannot stop: `installing`.
 */
final readonly class CancelProInstall extends ProOperation
{
    public function __construct(
        private JobRepository $jobs,
        private ProInstaller $installer,
    ) {}

    public function name(): string
    {
        return 'pro.cancel';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Stops a Croon Pro install and removes what it downloaded. Refuses with `installing` while it puts Pro in place and `finished` once it ended.',
            Shape::object([
                'id' => Shape::uuid('ID of the install job, from `pro.install` or `pro.status`.'),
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
        $job = self::installJob($this->jobs, $input->id, lock: true);

        if (! $job->state->isActive()) {
            throw new OperationConflict('finished');
        }

        if (($job->data['stage'] ?? null) === 'install') {
            throw new OperationConflict('installing');
        }

        $cancelled = $this->jobs->save($job->withState(JobState::Cancelled));
        $this->installer->discard();

        return ['job' => $cancelled->toArray()];
    }
}
