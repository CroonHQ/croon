<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Packages\PackageStore;

/**
 * Stops an export, an inspection, or an import that has not ended (`id`)
 * and removes its work files. An export or an inspection changed nothing;
 * an import stopped halfway keeps what it wrote, by UUID, and importing
 * the package again writes the rest.
 */
final readonly class CancelPackage extends PackageOperation
{
    public function __construct(
        private JobRepository $jobs,
        private PackageStore $store,
    ) {}

    public function name(): string
    {
        return 'packages.cancel';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Stops an export, an inspection, or an import that has not ended and removes its work files. An import stopped halfway keeps what it wrote, and importing the package again writes the rest.',
            Shape::object([
                'id' => Shape::uuid('ID of the export, inspection, or import job.'),
            ]),
        );
    }

    public function parse(array $input): PackageJobInput
    {
        return self::jobId($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof PackageJobInput);
        $job = self::packageJob($this->jobs, $this->store, $input->id, $context->actor, lock: true);

        if (! $job->state->isActive()) {
            throw new OperationConflict('finished');
        }

        $cancelled = $this->jobs->save($job->withState(JobState::Cancelled));
        $this->store->removeWork($job->id);

        return ['job' => $cancelled->toArray()];
    }
}
