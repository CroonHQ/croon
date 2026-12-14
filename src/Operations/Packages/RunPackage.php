<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Backups\BackupBuilder;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\LogsItself;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationLog;
use Croon\Operations\Outcome;
use Croon\Operations\Shape;
use Croon\Packages\PackageBuilder;
use Croon\Packages\PackageImport;
use Croon\Packages\PackageStore;

/**
 * Runs one batch of an export, an inspection, or an import (`id`) and
 * returns the job, as `backups.run` does: clients call it again while the
 * job runs (`converting`, `checking`) and has no `error`, and closing the
 * panel pauses it. Batches are short, as a backup's are: on SQLite the
 * job's transaction holds the database's write lock. Only the batch that
 * ends the job is logged.
 */
final readonly class RunPackage extends PackageOperation implements LogsItself
{
    public function __construct(
        private JobRepository $jobs,
        private PackageBuilder $builder,
        private PackageImport $import,
        private PackageStore $store,
        private OperationLog $log,
    ) {}

    public function name(): string
    {
        return 'packages.run';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Runs one batch of an export, an inspection, or an import and returns the `job`. Call it again while the job runs and has no `error`.',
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
        $startedAt = hrtime(true);
        $job = self::packageJob($this->jobs, $this->store, $input->id, $context->actor, lock: true);

        if (! $job->state->runs()) {
            return ['job' => $job->toArray()];
        }

        $limits = new BatchLimits(seconds: BackupBuilder::BATCH_SECONDS);
        $ran = $this->jobs->save($job->kind === PackageBuilder::KIND ? $this->builder->run($job, $limits) : $this->import->run($job, $limits));
        $ended = $ran->state === JobState::Done || $ran->state === JobState::Failed;

        // An inspection that ends waits for its confirmation: the import it leads to is logged.
        if ($ended && ($ran->kind === PackageBuilder::KIND || $job->state === JobState::Converting || $ran->state === JobState::Failed)) {
            $outcome = $ran->state === JobState::Done ? Outcome::Succeeded : Outcome::Failed;
            $this->log->record($this->name(), $context->actor, $outcome, ['id' => $ran->id, 'kind' => $ran->kind], intdiv(hrtime(true) - $startedAt, 1_000_000), $context->now, $ran->error);
        }

        return ['job' => $ran->toArray()];
    }
}
