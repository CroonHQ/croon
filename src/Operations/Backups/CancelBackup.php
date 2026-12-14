<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Backups\BackupStore;
use Croon\Backups\Restore\BackupRestorer;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Stops a backup, a verification, or a restore that has not ended (`id`). A
 * backup being made, and a restore until it exchanges the installation for
 * the backup (`restoring`), change nothing but their own work files, which
 * are removed, so they can stop at any batch.
 */
final readonly class CancelBackup extends BackupOperation
{
    public function __construct(
        private JobRepository $jobs,
        private BackupStore $store,
        private BackupRestorer $restorer,
    ) {}

    public function name(): string
    {
        return 'backups.cancel';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Stops a backup, a verification, or a restore that has not ended and removes its work files. A restore that is already replacing the installation is refused (`restoring`).',
            Shape::object([
                'id' => Shape::uuid('ID of the backup, verification, or restore job.'),
            ]),
        );
    }

    public function parse(array $input): BackupJobInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new BackupJobInput((string) $id);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof BackupJobInput);
        $job = self::backupJob($this->jobs, $input->id, lock: true);

        if (! $job->state->isActive()) {
            throw new OperationConflict('finished');
        }

        if ($job->kind === BackupRestorer::KIND) {
            return ['job' => $this->jobs->save($this->restorer->cancel($job))->toArray()];
        }

        $cancelled = $this->jobs->save($job->withState(JobState::Cancelled));
        $this->store->removeWork();

        return ['job' => $cancelled->toArray()];
    }
}
